<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services;

use DDD\Domain\CloudDrive\Entities\Content\DriveContentGrant;
use DDD\Domain\CloudDrive\Entities\Content\DriveArchiveContentToken;
use DDD\Domain\CloudDrive\Entities\Content\DriveContentToken;
use DDD\Domain\CloudDrive\Entities\Content\DriveExternalContentToken;
use DDD\Infrastructure\Exceptions\InternalErrorException;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Services\Service;

/**
 * The host's own content tokens: the token in the host's content URL
 * (`<contentUrlPrefix>/<payload>.<signature>`, both base64url, the signature an HMAC-SHA256 over the payload with a key
 * derived from the host's secret `CLOUDDRIVE_CONTENT_TOKEN_SECRET`). The secret is the host's alone: never the drive
 * service's token secret and never `APP_SECRET` (no fallback; a missing secret refuses every token). A token names a
 * node, a version (0 = the current released one), a purpose, the account and audience that asked and an expiry; it
 * needs no `Authorization` header, so it works in `<img>`, `<video>` and a download link. On every fetch the host
 * builds the token account's current context and asks the service for a fresh delivery
 * ({@see DriveContentStreamsService}); the token itself grants nothing the account cannot read any more.
 */
class DriveContentTokensService extends Service
{
    public const string SECRET_ENV_NAME = 'CLOUDDRIVE_CONTENT_TOKEN_SECRET';

    /** Context of the key derivation: a token of this module is never valid for anything else signed with the secret */
    public const string KEY_CONTEXT = 'ddd-clouddrive-content-token-v1';

    public const int MAX_TOKEN_LENGTH = 1024;

    public const int MIN_SECRET_LENGTH = 16;

    /** @var int Default lifetime of a host content URL (`CloudDrive.settings.transfer.tokenLifetimeSeconds`) */
    public const int DEFAULT_TOKEN_LIFETIME_SECONDS = 600;

    public const string DEFAULT_CONTENT_URL_PREFIX = '/api/public/drive/content';

    /** @var string|null The secret given by a test or a second host ({@see self::setSecret()}); null = the environment */
    protected ?string $secret = null;

    public function createToken(DriveContentToken $driveContentToken): string
    {
        return $this->signPayload([
            'n' => $driveContentToken->driveNodeId,
            'v' => $driveContentToken->driveFileVersionId,
            'p' => $driveContentToken->purpose,
            'a' => $driveContentToken->accountId,
            'u' => $driveContentToken->audience,
            'o' => $driveContentToken->onBehalfOfAccountId,
            'g' => $driveContentToken->actingAccountId,
            'e' => $driveContentToken->expiresAt,
        ]);
    }

    /**
     * The token of a content URL with a valid signature, expired or not (the caller tells an expired link apart from
     * a forged one); null for a forged, altered or malformed one
     */
    public function readTokenIgnoringExpiry(string $token): ?DriveContentToken
    {
        $decodedPayload = $this->verifyAndDecode($token);
        if ($decodedPayload === null || !is_int($decodedPayload['n'] ?? null) || !is_int($decodedPayload['v'] ?? null) || !is_int($decodedPayload['e'] ?? null)
            || !in_array($decodedPayload['p'] ?? null, DriveContentGrant::PEOPLE_PURPOSES, true)
        ) {
            return null;
        }
        $driveContentToken = new DriveContentToken();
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
     * The token of an EXTERNAL item's content ({@see DriveExternalContentToken}): the same signature, its own payload
     * keys (`x` the mirror item, `r` the provider revision, `f` the stored form, `c` the converted PDF), so
     * {@see readToken()} never reads it as a node's token and {@see readExternalToken()} never reads a node's.
     */
    public function createExternalToken(DriveExternalContentToken $driveExternalContentToken): string
    {
        return $this->signPayload([
            'x' => $driveExternalContentToken->driveExternalItemId,
            'r' => $driveExternalContentToken->providerRevision,
            'f' => $driveExternalContentToken->format,
            'c' => $driveExternalContentToken->isOfficeRendition,
            'p' => $driveExternalContentToken->purpose,
            'a' => $driveExternalContentToken->accountId,
            'e' => $driveExternalContentToken->expiresAt,
        ]);
    }

    /** The token of an external item's content URL with a valid signature, expired or not; null for anything else */
    public function readExternalTokenIgnoringExpiry(string $token): ?DriveExternalContentToken
    {
        $decodedPayload = $this->verifyAndDecode($token);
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
     * The token of a ZIP download URL ({@see DriveArchiveContentToken}): the same signature, its own payload key `z`
     * (the archive), so neither {@see readToken()} nor {@see readExternalToken()} reads it.
     */
    public function createArchiveToken(DriveArchiveContentToken $driveArchiveContentToken): string
    {
        return $this->signPayload([
            'z' => $driveArchiveContentToken->driveArchiveId,
            's' => $driveArchiveContentToken->driveSpaceId,
            'k' => $driveArchiveContentToken->isExternal,
            'a' => $driveArchiveContentToken->accountId,
            'u' => $driveArchiveContentToken->audience,
            'o' => $driveArchiveContentToken->onBehalfOfAccountId,
            'g' => $driveArchiveContentToken->actingAccountId,
            'e' => $driveArchiveContentToken->expiresAt,
        ]);
    }

    /** The token of a ZIP download URL with a valid signature, expired or not; null for anything else */
    public function readArchiveTokenIgnoringExpiry(string $token): ?DriveArchiveContentToken
    {
        $decodedPayload = $this->verifyAndDecode($token);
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

    /** A test or a second host sets its secret here; null = `CLOUDDRIVE_CONTENT_TOKEN_SECRET` of the environment */
    public function setSecret(?string $secret): void
    {
        $this->secret = $secret;
    }

    /** @param array<string, mixed> $payload */
    protected function signPayload(array $payload): string
    {
        $encodedPayload = static::encodeBase64Url((string)json_encode($payload, JSON_THROW_ON_ERROR));
        return $encodedPayload . '.' . static::encodeBase64Url(hash_hmac('sha256', $encodedPayload, $this->getSigningKey(), true));
    }

    /** @return array<string, mixed>|null the payload of a token with a valid signature */
    protected function verifyAndDecode(string $token): ?array
    {
        if ($token === '' || strlen($token) > self::MAX_TOKEN_LENGTH || substr_count($token, '.') !== 1) {
            return null;
        }
        [$encodedPayload, $signature] = explode('.', $token);
        $expectedSignature = static::encodeBase64Url(hash_hmac('sha256', $encodedPayload, $this->getSigningKey(), true));
        if (!hash_equals($expectedSignature, $signature)) {
            return null;
        }
        $decodedPayload = json_decode((string)static::decodeBase64Url($encodedPayload), true);
        return is_array($decodedPayload) ? $decodedPayload : null;
    }

    /**
     * @throws InternalErrorException without the host's secret (no fallback to `APP_SECRET`)
     */
    protected function getSigningKey(): string
    {
        $secret = $this->secret ?? (string)(Config::getEnv(self::SECRET_ENV_NAME) ?: '');
        if (strlen($secret) < self::MIN_SECRET_LENGTH) {
            throw new InternalErrorException(sprintf('The cloud drive signs its content URLs with %s: set it (at least %d characters; it is the host\'s own secret, never APP_SECRET).', self::SECRET_ENV_NAME, self::MIN_SECRET_LENGTH));
        }
        return hash_hmac('sha256', self::KEY_CONTEXT, $secret, true);
    }

    protected static function encodeBase64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    protected static function decodeBase64Url(string $encoded): string|false
    {
        return base64_decode(strtr($encoded, '-_', '+/'), true);
    }
}
