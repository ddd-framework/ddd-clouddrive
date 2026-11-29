<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Content;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * What a content URL of an EXTERNAL item grants, signed like {@see DriveContentToken}
 * ({@see \DDD\Domain\CloudDrive\Services\DriveContentTokensService}): one materialised form of one mirror item at the
 * provider revision it was fetched at, for one purpose, for the account that asked, until `expiresAt`. On every fetch
 * the account's reach of the space through its connection, the item's place inside the released roots and its
 * revision are checked again; the token only says who asked for what.
 */
class DriveExternalContentToken extends ValueObject
{
    public int $driveExternalItemId = 0;

    /** @var string The provider revision the bytes were fetched at: a changed item is refused */
    public string $providerRevision = '';

    /** @var string The stored form (DriveExternalRendition::FORMAT_*) */
    public string $format = '';

    /** @var bool The PDF a worker made of the stored Office file (next to its blob) instead of the stored bytes */
    public bool $isOfficeRendition = false;

    /** @var string DOWNLOAD, INLINE or RENDITION of {@see DriveContentGrant} */
    public string $purpose = DriveContentGrant::PURPOSE_DOWNLOAD;

    /** @var int The account that asked: its reach is checked on every fetch */
    public int $accountId = 0;

    /** @var int Unix time after which the token is refused */
    public int $expiresAt = 0;

    public function isExpired(?int $now = null): bool
    {
        return $this->expiresAt < ($now ?? time());
    }

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic($this->driveExternalItemId . '-' . $this->providerRevision . '-' . $this->format . '-' . $this->purpose . '-' . $this->expiresAt);
    }
}
