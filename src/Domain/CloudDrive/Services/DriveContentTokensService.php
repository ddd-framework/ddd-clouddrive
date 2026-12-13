<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services;

use DDD\Domain\CloudDrive\Entities\Content\DriveContentGrant;
use DDD\Domain\CloudDrive\Entities\Content\DriveArchiveContentToken;
use DDD\Domain\CloudDrive\Entities\Content\DriveContentToken;
use DDD\Domain\CloudDrive\Entities\Content\DriveExternalContentToken;
use DDD\Infrastructure\Base\DateTime\DateTime;
use DDD\Infrastructure\Exceptions\InternalErrorException;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Libs\JWTPayload;
use DDD\Infrastructure\Services\Service;

/**
 * The host's own content tokens: the token in the host's content URL (`<contentUrlPrefix>/<jwt>`), a purpose token of
 * Core's {@see JWTPayload} — HS256 with a key derived per purpose from the host's `APP_SECURITY_JWT_SIGNING_KEY`, one purpose per kind
 * ({@see self::PURPOSE_CONTENT}, {@see self::PURPOSE_EXTERNAL}, {@see self::PURPOSE_ARCHIVE}), so a token of one kind
 * never reads as another and never as a login token. The key is the host's alone: never the drive service's token
 * secret. A token names a node, a version (0 = the current released one), a purpose, the account and audience that
 * asked and an expiry; it needs no `Authorization` header, so it works in `<img>`, `<video>` and a download link. On
 * every fetch the host builds the token account's current context and asks the service for a fresh delivery
 * ({@see DriveContentStreamsService}); the token itself grants nothing the account cannot read any more.
 */
class DriveContentTokensService extends Service
{
    /** @var string JWT purpose of a node's content URL ({@see DriveContentToken}) */
    public const string PURPOSE_CONTENT = 'clouddrive.content';

    /** @var string JWT purpose of an external item's content URL ({@see DriveExternalContentToken}) */
    public const string PURPOSE_EXTERNAL = 'clouddrive.external';

    /** @var string JWT purpose of a ZIP download URL ({@see DriveArchiveContentToken}) */
    public const string PURPOSE_ARCHIVE = 'clouddrive.archive';

    /** @var int A longer token is refused unread (a content JWT is about 300 to 500 characters) */
    public const int MAX_TOKEN_LENGTH = 2048;

    public const int DEFAULT_TOKEN_LIFETIME_SECONDS = 600;

    public const string DEFAULT_CONTENT_URL_PREFIX = '/api/public/drive/content';

    /** @var bool Whether {@see self::setSecret()} replaced the base key of this process */
    protected bool $isSecretSet = false;

    /** @var string|null `APP_SECURITY_JWT_SIGNING_KEY` of the environment before {@see self::setSecret()} */
    protected ?string $hashKeyBeforeSetSecret = null;

    /**
     * @throws InternalErrorException without an `APP_SECURITY_JWT_SIGNING_KEY` of at least 16 characters
     */
    public function createToken(DriveContentToken $driveContentToken): string
    {
        $claims = [
            'n' => $driveContentToken->driveNodeId,
            'v' => $driveContentToken->driveFileVersionId,
            'p' => $driveContentToken->purpose,
            'a' => $driveContentToken->accountId,
            'u' => $driveContentToken->audience,
            'o' => $driveContentToken->onBehalfOfAccountId,
            'g' => $driveContentToken->actingAccountId,
        ];
        if ($driveContentToken->derivativeKind !== null) {
            // a preview of the file (only then: a content token stays as before)
            $claims['d'] = $driveContentToken->derivativeKind;
        }
        return $this->signPayload(self::PURPOSE_CONTENT, $driveContentToken->expiresAt, $claims);
    }

    /**
     * The token of a content URL with a valid signature, expired or not (the caller tells an expired link apart from
     * a forged one); null for a forged, altered or malformed one
     */
    public function readTokenIgnoringExpiry(string $token): ?DriveContentToken
    {
        $decodedPayload = $this->verifyAndDecode(self::PURPOSE_CONTENT, $token);
        if ($decodedPayload === null || !is_int($decodedPayload['n'] ?? null) || !is_int($decodedPayload['v'] ?? null) || !is_int($decodedPayload['e'] ?? null)
            || !in_array($decodedPayload['p'] ?? null, DriveContentGrant::PEOPLE_PURPOSES, true)
            || (isset($decodedPayload['d']) && !in_array($decodedPayload['d'], DriveContentToken::DERIVATIVE_KINDS, true))
        ) {
            return null;
        }
        $driveContentToken = new DriveContentToken();
        $driveContentToken->derivativeKind = $decodedPayload['d'] ?? null;
        $driveContentToken->driveNodeId = $decodedPayload['n'];
        $driveContentToken->driveFileVersionId = $decodedPayload['v'];
        $driveContentToken->purpose = $decodedPayload['p'];
        $driveContentToken->accountId = is_int($decodedPayload['a'] ?? null) ? $decodedPayload['a'] : null;
        $driveContentToken->audience = is_string($decodedPayload['u'] ?? null) ? $decodedPayload['u'] : '';
        $driveContentToken->onBehalfOfAccountId = is_int($decodedPayload['o'] ?? null) ? $decodedPayload['o'] : null;
        $driveContentToken->actingAccountId = is_int($decodedPayload['g'] ?? null) ? $decodedPayload['g'] : null;
        $driveContentToken->expiresAt = $decodedPayload['e'];
        return $driveContentToken;
    }

    /** The token of a valid, unexpired content URL; null for a forged, altered, malformed or expired one */
    public function readToken(string $token, ?int $now = null): ?DriveContentToken
    {
        $driveContentToken = $this->readTokenIgnoringExpiry($token);
        return $driveContentToken === null || $driveContentToken->isExpired($now) ? null : $driveContentToken;
    }

    /**
     * The token of an EXTERNAL item's content ({@see DriveExternalContentToken}): its own JWT purpose `clouddrive.external` and payload
     * keys (`x` the mirror item, `r` the provider revision, `f` the stored form, `c` the converted PDF), so
     * {@see readToken()} never reads it as a node's token and {@see readExternalToken()} never reads a node's.
     */
    public function createExternalToken(DriveExternalContentToken $driveExternalContentToken): string
    {
        return $this->signPayload(self::PURPOSE_EXTERNAL, $driveExternalContentToken->expiresAt, [
            'x' => $driveExternalContentToken->driveExternalItemId,
            'r' => $driveExternalContentToken->providerRevision,
            'f' => $driveExternalContentToken->format,
            'c' => $driveExternalContentToken->isOfficeRendition,
            'p' => $driveExternalContentToken->purpose,
            'a' => $driveExternalContentToken->accountId,
        ]);
    }

    /** The token of an external item's content URL with a valid signature, expired or not; null for anything else */
    public function readExternalTokenIgnoringExpiry(string $token): ?DriveExternalContentToken
    {
        $decodedPayload = $this->verifyAndDecode(self::PURPOSE_EXTERNAL, $token);
        if ($decodedPayload === null || !is_int($decodedPayload['x'] ?? null) || !is_string($decodedPayload['r'] ?? null) || !is_string($decodedPayload['f'] ?? null)
            || !is_int($decodedPayload['a'] ?? null) || !is_int($decodedPayload['e'] ?? null)
            || !in_array($decodedPayload['p'] ?? null, DriveContentGrant::PEOPLE_PURPOSES, true)
        ) {
            return null;
        }
        $driveExternalContentToken = new DriveExternalContentToken();
        $driveExternalContentToken->driveExternalItemId = $decodedPayload['x'];
        $driveExternalContentToken->providerRevision = $decodedPayload['r'];
        $driveExternalContentToken->format = $decodedPayload['f'];
        $driveExternalContentToken->isOfficeRendition = ($decodedPayload['c'] ?? false) === true;
        $driveExternalContentToken->purpose = $decodedPayload['p'];
        $driveExternalContentToken->accountId = $decodedPayload['a'];
        $driveExternalContentToken->expiresAt = $decodedPayload['e'];
        return $driveExternalContentToken;
    }

    /** The token of a valid, unexpired content URL of an external item; null for anything else (a node's token included) */
    public function readExternalToken(string $token, ?int $now = null): ?DriveExternalContentToken
    {
        $driveExternalContentToken = $this->readExternalTokenIgnoringExpiry($token);
        return $driveExternalContentToken === null || $driveExternalContentToken->isExpired($now) ? null : $driveExternalContentToken;
    }

    /**
     * The token of a ZIP download URL ({@see DriveArchiveContentToken}): its own JWT purpose `clouddrive.archive`
     * (payload key `z`: the archive), so neither {@see readToken()} nor {@see readExternalToken()} reads it.
     */
    public function createArchiveToken(DriveArchiveContentToken $driveArchiveContentToken): string
    {
        return $this->signPayload(self::PURPOSE_ARCHIVE, $driveArchiveContentToken->expiresAt, [
            'z' => $driveArchiveContentToken->driveArchiveId,
            's' => $driveArchiveContentToken->driveSpaceId,
            'k' => $driveArchiveContentToken->isExternal,
            'a' => $driveArchiveContentToken->accountId,
            'u' => $driveArchiveContentToken->audience,
            'o' => $driveArchiveContentToken->onBehalfOfAccountId,
            'g' => $driveArchiveContentToken->actingAccountId,
        ]);
    }

    /** The token of a ZIP download URL with a valid signature, expired or not; null for anything else */
    public function readArchiveTokenIgnoringExpiry(string $token): ?DriveArchiveContentToken
    {
        $decodedPayload = $this->verifyAndDecode(self::PURPOSE_ARCHIVE, $token);
        if ($decodedPayload === null || !is_int($decodedPayload['z'] ?? null) || !is_int($decodedPayload['s'] ?? null) || !is_int($decodedPayload['e'] ?? null)) {
            return null;
        }
        $driveArchiveContentToken = new DriveArchiveContentToken();
        $driveArchiveContentToken->driveArchiveId = $decodedPayload['z'];
        $driveArchiveContentToken->driveSpaceId = $decodedPayload['s'];
        $driveArchiveContentToken->isExternal = ($decodedPayload['k'] ?? false) === true;
        $driveArchiveContentToken->accountId = is_int($decodedPayload['a'] ?? null) ? $decodedPayload['a'] : null;
        $driveArchiveContentToken->audience = is_string($decodedPayload['u'] ?? null) ? $decodedPayload['u'] : '';
        $driveArchiveContentToken->onBehalfOfAccountId = is_int($decodedPayload['o'] ?? null) ? $decodedPayload['o'] : null;
        $driveArchiveContentToken->actingAccountId = is_int($decodedPayload['g'] ?? null) ? $decodedPayload['g'] : null;
        $driveArchiveContentToken->expiresAt = $decodedPayload['e'];
        return $driveArchiveContentToken;
    }

    /** The host URL of a token below the host's mount of the content route (`CloudDrive.settings.transfer.contentUrlPrefix`) */
    public function buildContentUrl(string $token): string
    {
        return $this->getContentUrlPrefix() . '/' . $token;
    }

    /** `CloudDrive.settings.transfer.contentUrlPrefix` without a trailing slash (default `/api/public/drive/content`) */
    public function getContentUrlPrefix(): string
    {
        $contentUrlPrefix = trim((string)(Config::get('CloudDrive.settings.transfer.contentUrlPrefix') ?? ''));
        return $contentUrlPrefix !== '' ? rtrim($contentUrlPrefix, '/') : self::DEFAULT_CONTENT_URL_PREFIX;
    }

    /** `CloudDrive.settings.transfer.tokenLifetimeSeconds` (default 600, at least 60) */
    public function getTokenLifetimeSeconds(): int
    {
        $tokenLifetimeSeconds = Config::get('CloudDrive.settings.transfer.tokenLifetimeSeconds');
        return max(60, is_numeric($tokenLifetimeSeconds) ? (int)$tokenLifetimeSeconds : self::DEFAULT_TOKEN_LIFETIME_SECONDS);
    }

    /**
     * Test hook: replaces the base key of THIS PROCESS (`APP_SECURITY_JWT_SIGNING_KEY` in `$_ENV`, which signs every JWT of the
     * process, login tokens included); null puts the key of the environment back.
     *
     * @deprecated since 0.14.0: content tokens derive their key from `APP_SECURITY_JWT_SIGNING_KEY` ({@see JWTPayload}); set that in
     *     the environment. Kept for tests.
     */
    public function setSecret(?string $secret): void
    {
        if ($secret === null) {
            if ($this->isSecretSet) {
                if ($this->hashKeyBeforeSetSecret === null) {
                    unset($_ENV[JWTPayload::ENV_HASH_KEY]);
                } else {
                    $_ENV[JWTPayload::ENV_HASH_KEY] = $this->hashKeyBeforeSetSecret;
                }
                $this->isSecretSet = false;
                $this->hashKeyBeforeSetSecret = null;
            }
            return;
        }
        if (!$this->isSecretSet) {
            $hashKeyBefore = $_ENV[JWTPayload::ENV_HASH_KEY] ?? null;
            $this->hashKeyBeforeSetSecret = $hashKeyBefore === null ? null : (string)$hashKeyBefore;
            $this->isSecretSet = true;
        }
        $_ENV[JWTPayload::ENV_HASH_KEY] = $secret;
    }

    /**
     * @param string $purpose One of the PURPOSE_* constants
     * @param int $expiresAt Unix seconds
     * @param array<string, int|string|bool|null> $claims The token's own short claims
     * @throws InternalErrorException without an `APP_SECURITY_JWT_SIGNING_KEY` of at least 16 characters
     */
    protected function signPayload(string $purpose, int $expiresAt, array $claims): string
    {
        return JWTPayload::createJWTFromParameters($claims, expiresAt: DateTime::fromTimestamp($expiresAt), purpose: $purpose);
    }

    /**
     * @return array<string, mixed>|null the claims of a token of $purpose with a valid signature, expired or not, with
     *     the expiry under `e`; null for anything else
     * @throws InternalErrorException without an `APP_SECURITY_JWT_SIGNING_KEY` of at least 16 characters
     */
    protected function verifyAndDecode(string $purpose, string $token): ?array
    {
        if ($token === '' || strlen($token) > self::MAX_TOKEN_LENGTH) {
            return null;
        }
        $parameters = JWTPayload::getParametersFromJWTIgnoringExpiry($token, $purpose);
        if ($parameters === false) {
            return null;
        }
        $parameters['e'] = $parameters['expiresAt'];
        unset($parameters['expiresAt']);
        return $parameters;
    }
}
