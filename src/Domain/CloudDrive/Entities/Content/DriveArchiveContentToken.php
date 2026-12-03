<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Content;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * What a ZIP download URL of the host grants, signed like {@see DriveContentToken}: one prepared archive of the drive
 * service, for the account that prepared it, until `expiresAt`. On every fetch the host asks the service for a fresh
 * delivery (E6) in the account's context as it is now (its own drive), or, for a connected drive's archive
 * (`isExternal`), after checking the account still reaches that drive.
 */
class DriveArchiveContentToken extends ValueObject
{
    public int $driveArchiveId = 0;

    /** @var int The space the archive holds files of */
    public int $driveSpaceId = 0;

    /** @var bool An archive of a connected drive (prepared by K18 as SYSTEM after the host's checks) */
    public bool $isExternal = false;

    public ?int $accountId = null;

    public string $audience = '';

    public ?int $onBehalfOfAccountId = null;

    /** @var int|null A staff member acting with the account's rights (impersonation) */
    public ?int $actingAccountId = null;

    public int $expiresAt = 0;

    public function isExpired(?int $now = null): bool
    {
        return $this->expiresAt < ($now ?? time());
    }

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic($this->driveArchiveId . '-' . $this->accountId . '-' . $this->expiresAt);
    }
}
