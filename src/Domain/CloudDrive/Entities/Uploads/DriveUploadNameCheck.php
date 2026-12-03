<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Uploads;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItem;

/**
 * What an upload under one name would meet in its folder, asked before any byte is sent
 * ({@see \DDD\Domain\CloudDrive\Services\DriveUploadNameChecksService}): free, or taken by a file or folder. A taken
 * name carries the name "keep both" gives the upload (the service's free name, `Notes (2).md`) and whether the upload
 * may become the existing file's next version.
 */
class DriveUploadNameCheck extends ValueObject
{
    /** @var string The name the upload asked for */
    public string $name = '';

    /** @var bool A live file or folder of this name is in the folder */
    public bool $isTaken = false;

    /** @var string The name an upload that keeps both takes (the asked name while it is free) */
    public string $keepBothName = '';

    /** @var bool The entry of this name is a folder (an upload never becomes a version of a folder) */
    public bool $isFolder = false;

    /**
     * @var bool The caller may write the upload as the existing file's next version: a file (no folder, no system
     * file, not held by a move to another space) in a space the caller writes
     */
    public bool $canAddVersion = false;

    /** @var string|null Why the upload cannot become a new version of the existing entry (in English, for the log) */
    public ?string $versionRefusalReason = null;

    /** @var int|null The existing file's newest version: the base a new version is written on (compare and swap) */
    public ?int $existingLatestVersionId = null;

    /** @var DriveNodeListItem|null The existing entry as a file list shows it */
    public ?DriveNodeListItem $existingItem = null;

    public static function createFree(string $name): static
    {
        $driveUploadNameCheck = new static();
        $driveUploadNameCheck->name = $name;
        $driveUploadNameCheck->keepBothName = $name;
        return $driveUploadNameCheck;
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic($this->name);
    }
}
