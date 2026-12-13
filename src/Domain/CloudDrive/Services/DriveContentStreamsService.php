<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services;

use DDD\Domain\CloudDrive\Entities\Content\DriveContentGrant;
use DDD\Domain\CloudDrive\Entities\Content\DriveContentToken;
use DDD\Domain\CloudDrive\Entities\Content\DriveExternalContentToken;
use DDD\Domain\CloudDrive\Entities\Contexts\DriveCallContext;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceForbiddenException;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceNotFoundException;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveAdminService;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceBodyStream;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceClient;
use DDD\Domain\Common\Entities\Accounts\Account;
use DDD\Domain\Common\Services\AccountsService;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\Exception;
use DDD\Infrastructure\Exceptions\ForbiddenException;
use DDD\Infrastructure\Exceptions\InternalErrorException;
use DDD\Infrastructure\Exceptions\NotFoundException;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Services\AuthService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;
use DDD\Modules\CloudDrive\CloudDriveModule;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Serves the host's content URL (every download passes the host's backend). On EVERY request —
 * every range request included — it reads the host's own token, builds the token account's CURRENT call context and
 * asks the service for a fresh 60-second delivery (E3 `POST /deliveries`; an external item: the provider check of the
 * External services, then K13), so a right withdrawn since the URL was made refuses the next fetch. Then, by
 * `CloudDrive.settings.content.deliveryMode` ({@see self::createDeliveryResponse()}, the one place bytes come down):
 *
 * - `stream` (default): the host calls E4 itself with its credential, passes `Range`, `If-Range`, `If-None-Match`,
 *   `If-Modified-Since` and streams the answer (200 / 206 / 304 / 416 with the service's headers) in chunks;
 * - `x-accel`: an empty answer with `X-Accel-Redirect: <accelInternalPrefix>/deliveries?token=…`; the host's nginx
 *   proxies its internal location to the service and adds the credential.
 *
 * No 302 and no URL of the service ever reach the browser. Refusals: an invalid host token 403 `TOKEN_INVALID`, an
 * expired one 403 `TOKEN_EXPIRED`; the service's 403 / 404 come back as they are.
 */
class DriveContentStreamsService extends Service
{
    public const string DELIVERY_MODE_STREAM = 'stream';
    public const string DELIVERY_MODE_X_ACCEL = 'x-accel';
    public const array DELIVERY_MODES = [self::DELIVERY_MODE_STREAM, self::DELIVERY_MODE_X_ACCEL];

    public const string DEFAULT_ACCEL_INTERNAL_PREFIX = '/internal/drive';

    public const string REASON_TOKEN_INVALID = 'TOKEN_INVALID';
    public const string REASON_TOKEN_EXPIRED = 'TOKEN_EXPIRED';

    /** @var string The SYSTEM job of the delivery of an external item (K13) */
    public const string EXTERNAL_DELIVERY_JOB = 'external-content';

    /** @var string[] Request headers of the browser passed to E4 (stream mode; nginx passes them in x-accel mode) */
    public const array FORWARDED_REQUEST_HEADERS = ['Range', 'If-Range', 'If-None-Match', 'If-Modified-Since'];

    /** @var string[] Headers of E4's answer passed to the browser unchanged */
    public const array PASSED_RESPONSE_HEADERS = [
        'Content-Type', 'Content-Length', 'Content-Range', 'Content-Disposition', 'ETag', 'Last-Modified', 'Accept-Ranges',
        'Cache-Control', 'X-Content-Type-Options', 'Content-Security-Policy',
    ];

    /** @var array<string, mixed>|null `CloudDrive.settings.content` given by a test; null = the configuration */
    protected ?array $contentSettings = null;

    /**
     * The answer to one fetch of a host content URL (GET or HEAD)
     *
     * @throws ForbiddenException an invalid or expired link, revoked rights, a file no longer released
     * @throws NotFoundException
     * @throws BadRequestException
     * @throws InternalErrorException
     * @throws Exception the service's refusal
     */
    public function createContentStreamResponse(string $contentToken, Request $request): Response
    {
        $driveContentTokensService = $this->getDriveContentTokensService();
        $driveContentToken = $driveContentTokensService->readTokenIgnoringExpiry($contentToken);
        // the token of an external drive's item (its own payload) is the other kind this route serves
        $driveExternalContentToken = $driveContentToken === null ? $driveContentTokensService->readExternalTokenIgnoringExpiry($contentToken) : null;
        // the third kind: a ZIP download (DriveArchivesService)
        $driveArchiveContentToken = $driveContentToken === null && $driveExternalContentToken === null ? $driveContentTokensService->readArchiveTokenIgnoringExpiry($contentToken) : null;
        if ($driveContentToken === null && $driveExternalContentToken === null && $driveArchiveContentToken === null) {
            throw DriveServiceForbiddenException::fromServiceAnswer(403, 'The content link is invalid; open the file again.', self::REASON_TOKEN_INVALID);
        }
        if (($driveContentToken ?? $driveExternalContentToken ?? $driveArchiveContentToken)->isExpired()) {
            throw DriveServiceForbiddenException::fromServiceAnswer(403, 'The content link has expired; open the file again.', self::REASON_TOKEN_EXPIRED);
        }
        $deliveryUrl = match (true) {
            $driveContentToken !== null => $this->requestDeliveryOfToken($driveContentToken),
            $driveExternalContentToken !== null => $this->requestDeliveryOfExternalToken($driveExternalContentToken),
            default => $this->getDriveArchivesService()->requestDelivery($driveArchiveContentToken),
        };
        $callClass = match (true) {
            $driveContentToken !== null => static::findCallClassOfToken($driveContentToken),
            $driveExternalContentToken !== null => static::findCallClassOfExternalToken($driveExternalContentToken),
            // a ZIP download is no picture of a page
            default => null,
        };
        return $this->createDeliveryResponse($deliveryUrl, $request, $callClass);
    }

    /**
     * The call class of an external drive item's delivery: {@see DriveServiceClient::CALL_CLASS_PREVIEW} for a
     * thumbnail read (purpose THUMBNAIL), else null (the process's own class)
     */
    public static function findCallClassOfExternalToken(DriveExternalContentToken $driveExternalContentToken): ?string
    {
        return $driveExternalContentToken->purpose === DriveContentGrant::PURPOSE_THUMBNAIL ? DriveServiceClient::CALL_CLASS_PREVIEW : null;
    }

    /**
     * The call class a token's delivery is sent with (`X-Drive-Call-Class`): {@see DriveServiceClient::CALL_CLASS_PREVIEW}
     * for a preview (a derivative THUMBNAIL, TILE or PREVIEW, or a thumbnail read of the original); null = the process's
     * own class ({@see DriveServiceClient::findCallClass()})
     */
    public static function findCallClassOfToken(DriveContentToken $driveContentToken): ?string
    {
        return $driveContentToken->derivativeKind !== null || $driveContentToken->purpose === DriveContentGrant::PURPOSE_THUMBNAIL
            ? DriveServiceClient::CALL_CLASS_PREVIEW
            : null;
    }

    /**
     * THE download byte step: the service's delivery path (`/drive-content/deliveries?token=…`, 60 s) answered by the
     * mode of `CloudDrive.settings.content.deliveryMode`: streamed from E4 (`stream`) or handed to the host's nginx
     * (`x-accel`). Change the mode here and nowhere else.
     *
     * `$callClass` (`X-Drive-Call-Class`, e.g. {@see DriveServiceClient::CALL_CLASS_PREVIEW}) goes with E4 in stream mode;
     * in x-accel mode the answer carries it for the host's nginx to pass on, copied in the rewrite phase
     * (`set $drive_call_class $upstream_http_x_drive_call_class;` and `proxy_set_header X-Drive-Call-Class
     * $drive_call_class;` in its internal location; the one-line form `proxy_set_header X-Drive-Call-Class
     * $upstream_http_x_drive_call_class;` sends nothing, as inside `proxy_set_header` the variable already names the
     * new upstream). A drive service from 3.15.0 answers a preview's delivery as `/drive-content/deliveries/preview`:
     * the X-Accel-Redirect keeps the path after `/drive-content`, so its nginx takes the lane from the path and the
     * header is only the fallback.
     *
     * @throws Exception E4's refusal (stream mode)
     * @throws InternalErrorException an unknown mode or a delivery path outside `/drive-content`
     */
    public function createDeliveryResponse(string $deliveryUrl, Request $request, ?string $callClass = null): Response
    {
        $deliveryPath = (string)parse_url($deliveryUrl, PHP_URL_PATH);
        $deliveryQueryString = (string)parse_url($deliveryUrl, PHP_URL_QUERY);
        if (!str_starts_with($deliveryPath, DriveServiceClient::CONTENT_PREFIX . '/')) {
            throw new InternalErrorException('The drive service answered a delivery outside its byte routes.');
        }
        $deliveryMode = $this->getDeliveryMode();
        if ($deliveryMode === self::DELIVERY_MODE_X_ACCEL) {
            $accelPath = $this->getAccelInternalPrefix() . substr($deliveryPath, strlen(DriveServiceClient::CONTENT_PREFIX))
                . ($deliveryQueryString !== '' ? '?' . $deliveryQueryString : '');
            // the host sets no Cache-Control, Referrer-Policy or nosniff here — nginx keeps those of the
            // original answer, and the service sets them on its delivery
            // a binary type without charset: nginx copies this answer's Content-Type on the internal redirect and keeps
            // its charset while the service's answer replaces only the type (a kernel default `text/html;
            // charset=UTF-8` turned `image/png` into `image/png; charset=UTF-8`)
            $accelResponse = new Response('', 200, ['X-Accel-Redirect' => $accelPath, 'Content-Type' => self::ACCEL_CONTENT_TYPE]);
            $accelResponse->headers->remove('Cache-Control');
            if ($callClass !== null) {
                $accelResponse->headers->set(DriveServiceClient::HEADER_CALL_CLASS, $callClass);
            }
            return $accelResponse;
        }
        if ($deliveryMode !== self::DELIVERY_MODE_STREAM) {
            throw new InternalErrorException(sprintf('CloudDrive.settings.content.deliveryMode is one of %s.', implode(', ', self::DELIVERY_MODES)));
        }
        parse_str($deliveryQueryString, $deliveryQuery);
        $forwardedHeaders = [];
        foreach (self::FORWARDED_REQUEST_HEADERS as $headerName) {
            $headerValue = $request->headers->get($headerName);
            if ($headerValue !== null && $headerValue !== '') {
                $forwardedHeaders[$headerName] = $headerValue;
            }
        }
        // the reader's address for the access record (the service trusts the host as its proxy)
        $clientIp = $request->getClientIp();
        if ($clientIp !== null) {
            $forwardedHeaders['X-Forwarded-For'] = $clientIp;
        }
        if ($callClass !== null) {
            $forwardedHeaders[DriveServiceClient::HEADER_CALL_CLASS] = $callClass;
        }
        $isHead = $request->isMethod('HEAD');
        $driveServiceClient = $this->getDriveServiceClient();
        $serviceResponse = $driveServiceClient->openByteStream($isHead ? 'HEAD' : 'GET', $deliveryPath, $deliveryQuery, $forwardedHeaders);
        $statusCode = $serviceResponse->getStatusCode();
        $serviceHeaders = $serviceResponse->getHeaders(false);
        $hasBody = !$isHead && $statusCode !== 304;
        $httpClient = $driveServiceClient->getHttpClient();
        $response = new StreamedResponse(new DriveServiceBodyStream($serviceResponse, $httpClient, $hasBody), $statusCode);
        foreach (self::PASSED_RESPONSE_HEADERS as $headerName) {
            $headerValue = $serviceHeaders[strtolower($headerName)][0] ?? null;
            if ($headerValue !== null) {
                $response->headers->set($headerName, $headerValue);
            }
        }
        if (!str_contains((string)$response->headers->get('Cache-Control', ''), 'private')) {
            $response->headers->set('Cache-Control', 'private, no-store');
        }
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('X-Accel-Buffering', 'no');
        return $response;
    }

    /**
     * The bytes of a READY derivative (THUMBNAIL, TILE, PREVIEW: a WebP the service rendered once, without metadata) of
     * one version of a file, read through the backend: E3 (`POST /deliveries` with `derivative`, under the current
     * caller's context: its read right, the variant rule, the released blob) and the delivery, both as call class
     * `preview`. Null while the derivative is not READY (pending, failed, none for this file: the service answers 404
     * at E3 or at the delivery) and for a derivative over `$maxBytes`.
     *
     * @throws Exception the service's other refusals (403, unavailable)
     * @throws InternalErrorException a delivery outside the byte routes
     */
    public function readDerivativeContent(DriveNode $driveNode, int $driveFileVersionId, string $derivativeKind, int $maxBytes): ?string
    {
        if (!in_array($derivativeKind, DriveContentToken::DERIVATIVE_KINDS, true)) {
            return null;
        }
        $driveServiceClient = $this->getDriveServiceClient();
        $previewCallClassHeaders = [DriveServiceClient::HEADER_CALL_CLASS => DriveServiceClient::CALL_CLASS_PREVIEW];
        try {
            $driveServiceResponse = $driveServiceClient->requestJson(
                'POST',
                '/deliveries',
                [],
                [
                    'driveNodeId' => (int)$driveNode->id,
                    'versionId' => $driveFileVersionId,
                    'purpose' => DriveContentGrant::PURPOSE_THUMBNAIL,
                    'derivative' => $derivativeKind,
                ],
                null,
                null,
                $previewCallClassHeaders
            );
            $deliveryUrl = $this->requireDeliveryUrl($driveServiceResponse->get('url'));
            $deliveryPath = (string)parse_url($deliveryUrl, PHP_URL_PATH);
            if (!str_starts_with($deliveryPath, DriveServiceClient::CONTENT_PREFIX . '/')) {
                throw new InternalErrorException('The drive service answered a delivery outside its byte routes.');
            }
            parse_str((string)parse_url($deliveryUrl, PHP_URL_QUERY), $deliveryQuery);
            $serviceResponse = $driveServiceClient->openByteStream('GET', $deliveryPath, $deliveryQuery, $previewCallClassHeaders);
            if ($serviceResponse->getStatusCode() !== 200) {
                $serviceResponse->cancel();
                return null;
            }
            $derivativeBytes = '';
            foreach ($driveServiceClient->getHttpClient()->stream($serviceResponse) as $chunk) {
                $derivativeBytes .= $chunk->getContent();
                if (strlen($derivativeBytes) > $maxBytes) {
                    $serviceResponse->cancel();
                    return null;
                }
            }
            return $derivativeBytes !== '' ? $derivativeBytes : null;
        } catch (DriveServiceNotFoundException) {
            return null;
        }
    }

    /**
     * E3 under the token account's current context (its rights now, the token's audience, the operator behind an
     * agent): the service checks the read right, the variant rule and the released blob again
     *
     * @throws Exception
     */
    protected function requestDeliveryOfToken(DriveContentToken $driveContentToken): string
    {
        $deliveryRequest = [
            'driveNodeId' => $driveContentToken->driveNodeId,
            'versionId' => $driveContentToken->driveFileVersionId > 0 ? $driveContentToken->driveFileVersionId : null,
            'purpose' => $driveContentToken->purpose,
        ];
        if ($driveContentToken->derivativeKind !== null) {
            // a preview: the browser may keep it until the URL's window ends (the service answers private, max-age, immutable)
            $deliveryRequest['derivative'] = $driveContentToken->derivativeKind;
            $deliveryRequest['cacheUntil'] = $driveContentToken->expiresAt;
        }
        $callClass = static::findCallClassOfToken($driveContentToken);
        $driveServiceResponse = $this->getDriveServiceClient()->requestJson(
            'POST',
            '/deliveries',
            [],
            $deliveryRequest,
            null,
            $this->buildCallContextOfToken($driveContentToken),
            $callClass !== null ? [DriveServiceClient::HEADER_CALL_CLASS => $callClass] : []
        );
        return $this->requireDeliveryUrl($driveServiceResponse->get('url'));
    }

    /**
     * The USER context of the token's account as it is now (the host's provider, {@see DriveCallContextProvider}),
     * with the token's audience (never lifting a SHARED one of the provider), acting account and on-behalf account
     *
     * @throws ForbiddenException the account no longer exists
     */
    /** {@see buildCallContextOfToken()} for another kind of the host's tokens (a ZIP download's account and audience) */
    public function buildCallContextOfContentToken(DriveContentToken $driveContentToken): DriveCallContext
    {
        return $this->buildCallContextOfToken($driveContentToken);
    }

    protected function buildCallContextOfToken(DriveContentToken $driveContentToken): DriveCallContext
    {
        $account = $driveContentToken->accountId !== null ? $this->requireAccount($driveContentToken->accountId) : null;
        $driveCallContext = $this->getDriveCallContextsService()->getDriveCallContextProvider()->buildCallContext($account);
        $driveCallContext->mode = DriveCallContext::MODE_USER;
        // a SHARED audience the provider binds the account to (a partner login) is never lifted by the token
        if ($driveCallContext->audience !== DriveCallContext::AUDIENCE_SHARED) {
            $driveCallContext->audience = $driveContentToken->audience !== '' ? $driveContentToken->audience : DriveCallContext::AUDIENCE_INTERNAL;
        }
        if ($driveContentToken->actingAccountId !== null) {
            // a staff member impersonating the token's account: its rights, the staff member as the actor
            $driveCallContext->principalKey = DriveCallContext::principalKeyOfAccount($driveContentToken->actingAccountId);
        }
        $driveCallContext->onBehalfOfPrincipalKey = $driveContentToken->onBehalfOfAccountId !== null
            ? DriveCallContext::principalKeyOfAccount($driveContentToken->onBehalfOfAccountId) : null;
        return $driveCallContext;
    }

    /**
     * An external item: the account's reach through its connection, the item inside the released roots at the token's
     * revision and its released blob ({@see ExternalDriveAdminService::resolveContentDelivery()}, as the token's
     * account), then the delivery of that blob (K13, SYSTEM: the host checked it at the provider just now)
     *
     * @throws ForbiddenException
     * @throws NotFoundException
     * @throws InternalErrorException
     * @throws Exception
     */
    protected function requestDeliveryOfExternalToken(DriveExternalContentToken $driveExternalContentToken): string
    {
        if (!class_exists(CloudDriveModule::AGENT_CONNECTIONS_CLASS)) {
            throw new ForbiddenException('External drives are not available.');
        }
        $previousAccount = AuthService::instance()->getAccount();
        try {
            AuthService::instance()->setAccount($this->requireAccount($driveExternalContentToken->accountId));
            $driveContentDelivery = $this->getExternalDriveAdminService()->resolveContentDelivery($driveExternalContentToken);
        } finally {
            AuthService::instance()->setAccount($previousAccount);
        }
        $driveBlobId = $driveContentDelivery->driveBlobId ?? null;
        if (!is_int($driveBlobId) || $driveBlobId <= 0) {
            throw new InternalErrorException('The external item\'s delivery names no blob.');
        }
        $driveServiceResponse = $this->getDriveServiceClient()->requestJson('POST', '/system/blobs/' . $driveBlobId . '/deliveries', [], [
            'purpose' => $driveExternalContentToken->purpose,
            'fileName' => $driveContentDelivery->fileName,
            'contentType' => $driveContentDelivery->contentType,
            'isOfficeRendition' => $driveExternalContentToken->isOfficeRendition,
        ], null, DriveCallContext::forSystem(self::EXTERNAL_DELIVERY_JOB));
        return $this->requireDeliveryUrl($driveServiceResponse->get('url'));
    }

    /**
     * @throws InternalErrorException
     */
    protected function requireDeliveryUrl(mixed $deliveryUrl): string
    {
        if (!is_string($deliveryUrl) || $deliveryUrl === '') {
            throw new InternalErrorException('The drive service answered no delivery.');
        }
        return $deliveryUrl;
    }

    /**
     * The account of a token (rights off: the token is the authorisation to look it up)
     *
     * @throws ForbiddenException
     */
    protected function requireAccount(int $accountId): Account
    {
        /** @var AccountsService $accountsService */
        $accountsService = DDDService::instance()->getService(AccountsService::class);
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            $account = $accountsService->find($accountId, false);
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
        if (!$account instanceof Account) {
            throw new ForbiddenException('The account of this content link no longer exists.');
        }
        return $account;
    }

    /** @var string The type of the host's `x-accel` answer: no `text/` type, no charset (nginx would keep it) */
    public const string ACCEL_CONTENT_TYPE = 'application/octet-stream';

    /** `CloudDrive.settings.content.deliveryMode`: `stream` (default) or `x-accel` */
    public function getDeliveryMode(): string
    {
        $deliveryMode = strtolower(trim((string)($this->getContentSettings()['deliveryMode'] ?? self::DELIVERY_MODE_STREAM)));
        return $deliveryMode !== '' ? $deliveryMode : self::DELIVERY_MODE_STREAM;
    }

    /** `CloudDrive.settings.content.accelInternalPrefix` without a trailing slash (default `/internal/drive`) */
    public function getAccelInternalPrefix(): string
    {
        $accelInternalPrefix = trim((string)($this->getContentSettings()['accelInternalPrefix'] ?? ''));
        return $accelInternalPrefix !== '' ? rtrim($accelInternalPrefix, '/') : self::DEFAULT_ACCEL_INTERNAL_PREFIX;
    }

    /** @return array<string, mixed> */
    public function getContentSettings(): array
    {
        if ($this->contentSettings === null) {
            $contentSettings = Config::get('CloudDrive.settings.content');
            return is_array($contentSettings) ? $contentSettings : [];
        }
        return $this->contentSettings;
    }

    /** @param array<string, mixed>|null $contentSettings replaces `CloudDrive.settings.content` (tests); null = the configuration */
    public function setContentSettings(?array $contentSettings): void
    {
        $this->contentSettings = $contentSettings;
    }

    protected function getExternalDriveAdminService(): ExternalDriveAdminService
    {
        /** @var ExternalDriveAdminService $externalDriveAdminService */
        $externalDriveAdminService = DDDService::instance()->getService(ExternalDriveAdminService::class);
        return $externalDriveAdminService;
    }

    protected function getDriveArchivesService(): DriveArchivesService
    {
        /** @var DriveArchivesService $driveArchivesService */
        $driveArchivesService = DDDService::instance()->getService(DriveArchivesService::class);
        return $driveArchivesService;
    }

    protected function getDriveContentTokensService(): DriveContentTokensService
    {
        /** @var DriveContentTokensService $driveContentTokensService */
        $driveContentTokensService = DDDService::instance()->getService(DriveContentTokensService::class);
        return $driveContentTokensService;
    }

    protected function getDriveCallContextsService(): DriveCallContextsService
    {
        /** @var DriveCallContextsService $driveCallContextsService */
        $driveCallContextsService = DDDService::instance()->getService(DriveCallContextsService::class);
        return $driveCallContextsService;
    }

    protected function getDriveServiceClient(): DriveServiceClient
    {
        /** @var DriveServiceClient $driveServiceClient */
        $driveServiceClient = DDDService::instance()->getService(DriveServiceClient::class);
        return $driveServiceClient;
    }
}
