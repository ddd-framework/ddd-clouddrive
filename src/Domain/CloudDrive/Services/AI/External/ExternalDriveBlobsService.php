<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\AI\External;

use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\Content\DriveContentGrant;
use DDD\Domain\CloudDrive\Entities\Contexts\DriveCallContext;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalUpload;
use DDD\Domain\CloudDrive\Entities\Renditions\DriveOfficeRendition;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpaces;
use DDD\Domain\CloudDrive\Entities\Uploads\DriveUploadRequest;
use DDD\Domain\CloudDrive\Entities\Uploads\DriveUploadReservation;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceBadRequestException;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceConflictException;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceNotFoundException;
use DDD\Domain\CloudDrive\Services\DriveCallContextsService;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceClient;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceResponse;
use DDD\Infrastructure\Base\DateTime\DateTime;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\NotFoundException;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;
use stdClass;

/**
 * The drive service's system API for EXTERNAL spaces (the K routes): the space by its key (K1),
 * its title (K4), the intake of bytes (K9 + F3/F4 + K11, K17 for a fresh upload token), a blob's facts (K10) and bytes
 * (K12), deliveries (K13), the PDF rendition (K14), the copy of a blob into another space (K15) and the purge of a
 * blob (K16, 409 `BLOB_IN_USE` while a version uses it).
 *
 * EXTERNAL spaces are SYSTEM-only: every call runs as `system:external-drive`, AFTER the host checked
 * the connection's reach ({@see ExternalDriveSpacesService::requireReachOfSpace()}); nothing here checks a right.
 * The only place the host talks to the service about connected drives — a test replaces this one service.
 */
class ExternalDriveBlobsService extends Service
{
    /** @var string The job of the SYSTEM context of every call */
    public const string SYSTEM_JOB = 'external-drive';

    /** @var string The `spaceKey` prefix of an EXTERNAL space: `external:<agentConnectionId>:<externalRootItemId>` */
    public const string SPACE_KEY_PREFIX = 'external:';

    public const string REASON_BLOB_IN_USE = 'BLOB_IN_USE';

    /** @var int The chunks the bytes of a blob are handed on in (K12, streamed) */
    public const int CHUNK_BYTES = 1048576;

    /** @var float How long an intake that needs the verdict waits for it in all, in seconds ({@see ingestBlobWaitingForVerdict()}) */
    public const float VERDICT_WAIT_SECONDS = 20.0;

    /** @var int Between two reads (K10) of a blob whose queued scan runs */
    public const int VERDICT_POLL_MICROSECONDS = 500000;

    /** @var int Between two ingests (K11) of a blob whose scan could not run yet (the scanner is starting, busy) */
    public const int SCAN_RETRY_MICROSECONDS = 2000000;

    public static function buildSpaceKey(int $agentConnectionId, string $externalRootItemId): string
    {
        return static::SPACE_KEY_PREFIX . $agentConnectionId . ':' . $externalRootItemId;
    }

    /**
     * K1: the EXTERNAL space of a key, created when missing (idempotent by key; the values apply to a new space only).
     */
    public function ensureSpace(string $spaceKey, string $title, int $quotaBytes, int $maxFileSizeBytes): DriveSpace
    {
        $response = $this->runAsSystem(
            $this->getDriveServiceClient()->requestJson(...),
            'PUT',
            '/system/spaces/keys/' . rawurlencode($spaceKey),
            [],
            [
                'spaceKind' => DriveSpace::EXTERNAL_SPACE_KIND,
                'audience' => DriveSpace::AUDIENCE_INTERNAL,
                'title' => mb_substr($title, 0, 255),
                'quotaBytes' => $quotaBytes,
                'maxFileSizeBytes' => $maxFileSizeBytes,
            ],
            DriveServiceClient::OPERATION_KEY_AUTO
        );
        return $this->requireSpaceOfResponse($response);
    }

    /** K5: the spaces of these ids (any kind; rights do not narrow a SYSTEM call) */
    public function findSpacesByIds(array $driveSpaceIds): DriveSpaces
    {
        $driveSpaceIds = array_values(array_unique(array_map('intval', $driveSpaceIds)));
        if ($driveSpaceIds === []) {
            return DriveSpaces::newInstance();
        }
        $response = $this->runAsSystem($this->getDriveServiceClient()->requestJson(...), 'POST', '/system/spaces/query', [], ['driveSpaceIds' => $driveSpaceIds]);
        $driveSpaces = DriveSpaces::newInstance();
        foreach (static::findElementsOfSet($response->get('driveSpaces')) as $spaceData) {
            $driveSpace = DriveServiceResponse::hydrateObject($spaceData, DriveSpace::class);
            $driveSpaces->add($driveSpace);
        }
        return $driveSpaces;
    }

    /** K5 for one id; null when the service has no such space */
    public function findSpace(int $driveSpaceId): ?DriveSpace
    {
        foreach ($this->findSpacesByIds([$driveSpaceId])->getElements() as $driveSpace) {
            if ((int)$driveSpace->id === $driveSpaceId) {
                return $driveSpace;
            }
        }
        return null;
    }

    /** K4: the space's title (a root's new name) */
    public function updateSpaceTitle(int $driveSpaceId, string $title): DriveSpace
    {
        $response = $this->runAsSystem(
            $this->getDriveServiceClient()->requestJson(...),
            'POST',
            '/system/spaces/' . $driveSpaceId . '/limits',
            [],
            ['title' => mb_substr($title, 0, 255)],
            DriveServiceClient::OPERATION_KEY_AUTO
        );
        return $this->requireSpaceOfResponse($response);
    }

    /** K9: an upload into the EXTERNAL space (quota, largest file, type policy of the space checked by the service) */
    public function reserveUpload(int $driveSpaceId, DriveUploadRequest $driveUploadRequest): DriveExternalUpload
    {
        $response = $this->runAsSystem(
            $this->getDriveServiceClient()->requestJson(...),
            'POST',
            '/system/spaces/' . $driveSpaceId . '/blobs',
            [],
            static::buildUploadRequestBody($driveUploadRequest),
            DriveServiceClient::OPERATION_KEY_AUTO
        );
        return static::buildUploadOfResponse($response);
    }

    /**
     * K17: the reservation of an UPLOADING blob again, with a fresh upload token and the parts the store holds.
     *
     * @param int[]|null $partNumbers
     */
    public function reserveParts(int $driveBlobId, ?array $partNumbers = null): DriveExternalUpload
    {
        $response = $this->runAsSystem(
            $this->getDriveServiceClient()->requestJson(...),
            'POST',
            '/system/blobs/' . $driveBlobId . '/parts',
            [],
            ['partNumbers' => array_values(array_map('intval', $partNumbers ?? []))]
        );
        return static::buildUploadOfResponse($response);
    }

    /**
     * F3: the whole content of a single-part upload, streamed through the host with the upload token of a fresh K17
     *
     * @param string|resource|iterable<string> $content
     */
    public function sendUploadContent(int $driveBlobId, mixed $content, int $contentLength, ?DriveExternalUpload $driveExternalUpload = null): void
    {
        $driveExternalUpload ??= $this->reserveParts($driveBlobId);
        $this->getDriveServiceClient()->sendBytes('PUT', $driveExternalUpload->uploadUrl ?? '/drive-content/uploads/content', $content, (string)$driveExternalUpload->uploadToken, $contentLength);
    }

    /**
     * F4: one part of a multipart upload; answers the part's ETag
     *
     * @param string|resource|iterable<string> $content
     */
    public function sendUploadPart(int $driveBlobId, int $partNumber, mixed $content, int $contentLength, ?string $contentMd5 = null, ?DriveExternalUpload $driveExternalUpload = null): ?string
    {
        $driveExternalUpload ??= $this->reserveParts($driveBlobId);
        $prefix = rtrim($driveExternalUpload->partUploadUrlPrefix ?? '/drive-content/uploads/parts', '/');
        $headers = $contentMd5 !== null && $contentMd5 !== '' ? ['Content-MD5' => $contentMd5] : [];
        $response = $this->getDriveServiceClient()->sendBytes('PUT', $prefix . '/' . $partNumber, $content, (string)$driveExternalUpload->uploadToken, $contentLength, $headers);
        $etag = $response->get('etag');
        return is_string($etag) && $etag !== '' ? $etag : null;
    }

    /** K10: a blob's facts; null when the service has no such blob */
    public function findBlob(int $driveBlobId): ?DriveBlob
    {
        try {
            $response = $this->runAsSystem($this->getDriveServiceClient()->requestJson(...), 'GET', '/system/blobs/' . $driveBlobId);
        } catch (DriveServiceNotFoundException) {
            return null;
        }
        return $response->hydrate('driveBlob', DriveBlob::class);
    }

    /**
     * K11: completes the upload, then the space's type policy and the malware scan inside the call. Answers the blob
     * that holds the content now: a RELEASED blob of equal content released before wins (another id).
     */
    public function ingestBlob(int $driveBlobId, ?string $fileName, ?int $scanWaitSeconds = null): DriveBlob
    {
        $response = $this->runAsSystem(
            $this->getDriveServiceClient()->requestJson(...),
            'POST',
            '/system/blobs/' . $driveBlobId . '/ingest',
            [],
            ['fileName' => $fileName, 'scanWaitSeconds' => $scanWaitSeconds],
            DriveServiceClient::OPERATION_KEY_AUTO
        );
        $driveBlob = $response->hydrate('driveBlob', DriveBlob::class);
        if (!$driveBlob instanceof DriveBlob) {
            throw new NotFoundException(sprintf('The drive service answered no blob for %d.', $driveBlobId));
        }
        return $driveBlob;
    }

    /**
     * K11 with `isScanned` false: completes the upload, then the space's type policy WITHOUT the malware scan; the
     * service releases the blob without a scan record (never reused for another write, a copy of it is scanned in its
     * target). For bytes a person views only: a connected drive's file its provider scanned
     * ({@see ExternalDriveContentService::findOrStartViewMaterialization()}). A service that does not know the field
     * scans as always.
     */
    public function ingestBlobWithoutMalwareScan(int $driveBlobId, ?string $fileName, ?int $scanWaitSeconds = null): DriveBlob
    {
        $response = $this->runAsSystem(
            $this->getDriveServiceClient()->requestJson(...),
            'POST',
            '/system/blobs/' . $driveBlobId . '/ingest',
            [],
            ['fileName' => $fileName, 'scanWaitSeconds' => $scanWaitSeconds, 'isScanned' => false],
            DriveServiceClient::OPERATION_KEY_AUTO
        );
        $driveBlob = $response->hydrate('driveBlob', DriveBlob::class);
        if (!$driveBlob instanceof DriveBlob) {
            throw new NotFoundException(sprintf('The drive service answered no blob for %d.', $driveBlobId));
        }
        return $driveBlob;
    }

    /**
     * K11 for a caller that needs the verdict before it goes on (an upload or copy into a connected drive): the ingest
     * asks the service to wait (a multi-tenant service waits at most 10 s per call, none answers at once), then
     * {@see waitForVerdictOfBlob()} for the rest of `$waitSeconds` (default {@see VERDICT_WAIT_SECONDS}). Answers the
     * blob as it is then: RELEASED (or an equal released blob of the space), a refusal state, or still PENDING.
     */
    public function ingestBlobWaitingForVerdict(int $driveBlobId, ?string $fileName, ?float $waitSeconds = null): DriveBlob
    {
        $waitEndsAt = microtime(true) + ($waitSeconds ?? static::VERDICT_WAIT_SECONDS);
        $driveBlob = $this->ingestBlob($driveBlobId, $fileName, static::findScanWaitSecondsUntil($waitEndsAt));
        return $this->waitForVerdictUntil($driveBlob, $fileName, $waitEndsAt);
    }

    /**
     * Waits up to `$waitSeconds` (default {@see VERDICT_WAIT_SECONDS}) for the verdict of a blob whose scan is queued
     * or could not run: a PENDING blob is read again (K10, no second scan is queued) every
     * {@see VERDICT_POLL_MICROSECONDS}, a SCAN_FAILED one is ingested again every {@see SCAN_RETRY_MICROSECONDS}.
     * Answers the blob as it is then; any other state at once.
     */
    public function waitForVerdictOfBlob(DriveBlob $driveBlob, ?string $fileName, ?float $waitSeconds = null): DriveBlob
    {
        return $this->waitForVerdictUntil($driveBlob, $fileName, microtime(true) + ($waitSeconds ?? static::VERDICT_WAIT_SECONDS));
    }

    protected function waitForVerdictUntil(DriveBlob $driveBlob, ?string $fileName, float $waitEndsAt): DriveBlob
    {
        while (true) {
            $remainingMicroseconds = (int)(($waitEndsAt - microtime(true)) * 1000000);
            if ($driveBlob->state === DriveBlob::STATE_PENDING && $remainingMicroseconds > static::VERDICT_POLL_MICROSECONDS) {
                $this->pauseWhileVerdictIsAwaited(static::VERDICT_POLL_MICROSECONDS);
                $readBlob = $this->findBlob((int)$driveBlob->id);
                if ($readBlob === null) {
                    return $driveBlob;
                }
                $driveBlob = $readBlob;
                continue;
            }
            if ($driveBlob->state === DriveBlob::STATE_SCAN_FAILED && $remainingMicroseconds > static::SCAN_RETRY_MICROSECONDS) {
                $this->pauseWhileVerdictIsAwaited(static::SCAN_RETRY_MICROSECONDS);
                $driveBlob = $this->ingestBlob((int)$driveBlob->id, $fileName, static::findScanWaitSecondsUntil($waitEndsAt));
                continue;
            }
            return $driveBlob;
        }
    }

    /** The `scanWaitSeconds` of a K11 call that may wait until `$waitEndsAt` (the service caps it) */
    protected static function findScanWaitSecondsUntil(float $waitEndsAt): int
    {
        return max(0, (int)floor($waitEndsAt - microtime(true)));
    }

    protected function pauseWhileVerdictIsAwaited(int $microseconds): void
    {
        usleep($microseconds);
    }

    /**
     * The intake of bytes the host holds (a provider's download): K9, then F3 unless the service knows the content
     * already, then K11. Answers the blob that holds the content (RELEASED, or the intake's refusal state).
     */
    public function storeThroughIntake(int $driveSpaceId, string $content, ?string $contentType, string $fileName, ?int $scanWaitSeconds = null): DriveBlob
    {
        $driveExternalUpload = $this->reserveAndSendContent($driveSpaceId, $content, $contentType, $fileName);
        return $this->ingestBlob($driveExternalUpload->getDriveBlobId(), $fileName, $scanWaitSeconds);
    }

    /**
     * {@see storeThroughIntake()} for a caller that needs the verdict: K11 waits for it up to `$waitSeconds` (default
     * {@see VERDICT_WAIT_SECONDS}, {@see ingestBlobWaitingForVerdict()})
     */
    public function storeThroughIntakeWaitingForVerdict(int $driveSpaceId, string $content, ?string $contentType, string $fileName, ?float $waitSeconds = null): DriveBlob
    {
        $driveExternalUpload = $this->reserveAndSendContent($driveSpaceId, $content, $contentType, $fileName);
        return $this->ingestBlobWaitingForVerdict($driveExternalUpload->getDriveBlobId(), $fileName, $waitSeconds);
    }

    /**
     * {@see storeThroughIntake()} without the malware scan ({@see ingestBlobWithoutMalwareScan()}): the type policy
     * still applies. Content the service knows already answers its released blob (scanned or not).
     */
    public function storeThroughIntakeWithoutMalwareScan(int $driveSpaceId, string $content, ?string $contentType, string $fileName, ?int $scanWaitSeconds = null): DriveBlob
    {
        $driveExternalUpload = $this->reserveAndSendContent($driveSpaceId, $content, $contentType, $fileName);
        return $this->ingestBlobWithoutMalwareScan($driveExternalUpload->getDriveBlobId(), $fileName, $scanWaitSeconds);
    }

    /** K9, then F3 unless the service knows the content already: the reservation the ingest (K11) completes */
    protected function reserveAndSendContent(int $driveSpaceId, string $content, ?string $contentType, string $fileName): DriveExternalUpload
    {
        $driveUploadRequest = DriveUploadRequest::newInstance();
        $driveUploadRequest->sizeBytes = strlen($content);
        $driveUploadRequest->contentType = $contentType !== null && $contentType !== '' ? $contentType : null;
        $driveUploadRequest->sha256 = hash('sha256', $content);
        $driveUploadRequest->fileName = $fileName;
        $driveExternalUpload = $this->reserveUpload($driveSpaceId, $driveUploadRequest);
        if (!$driveExternalUpload->reservation->isContentKnown) {
            $this->sendUploadContent($driveExternalUpload->getDriveBlobId(), $content, strlen($content), $driveExternalUpload);
        }
        return $driveExternalUpload;
    }

    /** K12: the bytes of a RELEASED blob; a content larger than `$maxBytes` is refused (CONTENT_TOO_LARGE), never cut */
    public function readBlobContent(int $driveBlobId, ?int $maxBytes = null): string
    {
        $response = $this->runAsSystem($this->getDriveServiceClient()->requestBytes(...), 'GET', '/system/blobs/' . $driveBlobId . '/content', [], null, [], $maxBytes);
        return (string)$response->bytes;
    }

    /**
     * K12 streamed: the bytes of a RELEASED blob in chunks of {@see CHUNK_BYTES} (a provider upload of a big file)
     *
     * @return iterable<string>
     */
    public function streamBlobContent(int $driveBlobId): iterable
    {
        $driveServiceClient = $this->getDriveServiceClient();
        $driveCallContext = DriveCallContext::forSystem(static::SYSTEM_JOB);
        $response = $driveServiceClient->openByteStream('GET', '/system/blobs/' . $driveBlobId . '/content', [], [], $driveCallContext, true);
        if ($response->getStatusCode() !== 200) {
            throw new NotFoundException(sprintf('The content of blob %d is not readable (%d).', $driveBlobId, $response->getStatusCode()));
        }
        $buffer = '';
        foreach ($driveServiceClient->getHttpClient()->stream($response) as $chunk) {
            $buffer .= $chunk->getContent();
            while (strlen($buffer) >= static::CHUNK_BYTES) {
                yield substr($buffer, 0, static::CHUNK_BYTES);
                $buffer = substr($buffer, static::CHUNK_BYTES);
            }
        }
        if ($buffer !== '') {
            yield $buffer;
        }
    }

    /**
     * K13: the service's delivery path of a RELEASED blob (60 s token bound to this host) for the purpose, under the
     * name and type the host gives: a grant whose `url` is the service's path (never shown to a browser)
     */
    public function createDelivery(int $driveBlobId, string $fileName, ?string $contentType, string $purpose, bool $isOfficeRendition = false): DriveContentGrant
    {
        $response = $this->runAsSystem(
            $this->getDriveServiceClient()->requestJson(...),
            'POST',
            '/system/blobs/' . $driveBlobId . '/deliveries',
            [],
            ['purpose' => $purpose, 'fileName' => mb_substr($fileName, 0, 255), 'contentType' => $contentType, 'isOfficeRendition' => $isOfficeRendition]
        );
        $expiresAt = $response->get('expiresAt');
        $driveContentGrant = new DriveContentGrant();
        $driveContentGrant->purpose = $purpose;
        $driveContentGrant->url = (string)$response->get('url');
        $driveContentGrant->expiresAt = is_string($expiresAt) && $expiresAt !== '' ? DateTime::fromString($expiresAt) : null;
        $driveContentGrant->fileName = $fileName;
        $driveContentGrant->contentType = $contentType;
        return $driveContentGrant;
    }

    /**
     * K14: where the PDF rendition of an Office blob stands (READY carries the delivery path in `grant.url`, which is
     * the service's and never reaches a browser)
     */
    public function requestRendition(int $driveBlobId, string $fileName): DriveOfficeRendition
    {
        $response = $this->runAsSystem(
            $this->getDriveServiceClient()->requestJson(...),
            'POST',
            '/system/blobs/' . $driveBlobId . '/rendition',
            [],
            ['fileName' => mb_substr($fileName, 0, 255)]
        );
        $grant = $response->hydrate('grant', DriveContentGrant::class);
        $reason = $response->get('reason');
        return DriveOfficeRendition::create((string)($response->get('state') ?? DriveOfficeRendition::STATE_PENDING), is_string($reason) ? $reason : null, $grant);
    }

    /**
     * K15: a RELEASED blob of an EXTERNAL space copied into another space inside the store (quota reserved there).
     * The copy is PENDING (or an equal RELEASED blob of the target): an own space finishes it by F5 under the
     * caller's context, an EXTERNAL target by K11.
     */
    public function copyBlobIntoSpace(int $sourceDriveBlobId, int $targetDriveSpaceId): DriveExternalUpload
    {
        $response = $this->runAsSystem(
            $this->getDriveServiceClient()->requestJson(...),
            'POST',
            '/system/blobs/' . $sourceDriveBlobId . '/copies',
            [],
            ['targetDriveSpaceId' => $targetDriveSpaceId],
            DriveServiceClient::OPERATION_KEY_AUTO
        );
        return static::buildUploadOfResponse($response);
    }

    /**
     * K16: purges a blob nothing references any more. False when a version still uses it (409 `BLOB_IN_USE`: the
     * blob stays, which is what the caller wanted to protect) or the service has no such blob.
     */
    public function purgeBlob(int $driveBlobId): bool
    {
        try {
            $this->runAsSystem($this->getDriveServiceClient()->requestJson(...), 'DELETE', '/system/blobs/' . $driveBlobId, [], null, DriveServiceClient::OPERATION_KEY_AUTO);
        } catch (DriveServiceConflictException $conflict) {
            if ($conflict->reasonCode === static::REASON_BLOB_IN_USE) {
                return false;
            }
            throw $conflict;
        } catch (DriveServiceNotFoundException) {
            return false;
        }
        return true;
    }

    /**
     * @template T
     * @param callable(mixed ...): T $callback
     * @return T
     */
    protected function runAsSystem(callable $callback, mixed ...$arguments): mixed
    {
        // an explicit SYSTEM context: it wins over an outer runWithContext (an operator's context, a test), which
        // runAsSystem() would not; the host checked the reach before it calls here
        return $this->getDriveCallContextsService()->runWithContext(DriveCallContext::forSystem(static::SYSTEM_JOB), $callback, ...$arguments);
    }

    /** @return array<string, mixed> */
    public static function buildUploadRequestBody(DriveUploadRequest $driveUploadRequest): array
    {
        return [
            'sizeBytes' => $driveUploadRequest->sizeBytes,
            'contentType' => $driveUploadRequest->contentType,
            'contentMd5' => $driveUploadRequest->contentMd5,
            'sha256' => $driveUploadRequest->sha256,
            'fileName' => $driveUploadRequest->fileName,
            'idempotencyKey' => $driveUploadRequest->idempotencyKey,
        ];
    }

    /**
     * The reservation of a K9 / K15 / K17 answer with the byte targets the host keeps
     *
     * @throws BadRequestException
     */
    public static function buildUploadOfResponse(DriveServiceResponse $response): DriveExternalUpload
    {
        $reservationData = $response->get('reservation');
        if (!$reservationData instanceof stdClass) {
            throw DriveServiceBadRequestException::fromServiceAnswer($response->statusCode, 'The drive service answered no reservation.', null);
        }
        $driveExternalUpload = new DriveExternalUpload();
        $driveExternalUpload->reservation = DriveServiceResponse::hydrateObject($reservationData, DriveUploadReservation::class);
        $driveExternalUpload->uploadUrl = isset($reservationData->uploadUrl) && is_string($reservationData->uploadUrl) ? $reservationData->uploadUrl : null;
        $driveExternalUpload->partUploadUrlPrefix = isset($reservationData->partUploadUrlPrefix) && is_string($reservationData->partUploadUrlPrefix) ? $reservationData->partUploadUrlPrefix : null;
        $driveExternalUpload->uploadToken = isset($reservationData->uploadToken) && is_string($reservationData->uploadToken) ? $reservationData->uploadToken : null;
        $driveExternalUpload->uploadUrlExpiresAt = isset($reservationData->uploadUrlExpiresAt) && is_string($reservationData->uploadUrlExpiresAt) ? DateTime::fromString($reservationData->uploadUrlExpiresAt) : null;
        // the reservation carries them too: the host's upload routes strip them before a browser sees the answer
        $driveExternalUpload->reservation->uploadUrl = $driveExternalUpload->uploadUrl;
        $driveExternalUpload->reservation->partUploadUrlPrefix = $driveExternalUpload->partUploadUrlPrefix;
        $driveExternalUpload->reservation->uploadToken = $driveExternalUpload->uploadToken;
        $driveExternalUpload->reservation->uploadUrlExpiresAt = $driveExternalUpload->uploadUrlExpiresAt;
        return $driveExternalUpload;
    }

    /**
     * The elements of a set as the service serialises it (`{"elements": [...]}` or a plain list)
     *
     * @return stdClass[]
     */
    public static function findElementsOfSet(mixed $setData): array
    {
        $elements = $setData instanceof stdClass ? ($setData->elements ?? []) : (is_array($setData) ? $setData : []);
        return DriveServiceClient::findObjectElements(is_array($elements) ? $elements : (array)$elements);
    }

    protected function requireSpaceOfResponse(DriveServiceResponse $response): DriveSpace
    {
        $driveSpace = $response->hydrate('driveSpace', DriveSpace::class);
        if (!$driveSpace instanceof DriveSpace) {
            throw new NotFoundException('The drive service answered no space.');
        }
        return $driveSpace;
    }

    protected function getDriveServiceClient(): DriveServiceClient
    {
        /** @var DriveServiceClient $driveServiceClient */
        $driveServiceClient = DDDService::instance()->getService(DriveServiceClient::class);
        return $driveServiceClient;
    }

    protected function getDriveCallContextsService(): DriveCallContextsService
    {
        /** @var DriveCallContextsService $driveCallContextsService */
        $driveCallContextsService = DDDService::instance()->getService(DriveCallContextsService::class);
        return $driveCallContextsService;
    }
}
