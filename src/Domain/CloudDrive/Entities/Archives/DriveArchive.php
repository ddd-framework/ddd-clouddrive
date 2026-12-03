<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Archives;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Infrastructure\Base\DateTime\DateTime;

/**
 * A prepared ZIP download (E5 of the service, K18 for a connected drive): what it holds, what it leaves out and the
 * host's download URL. The URL carries the host's signed token (like a file's content URL); every fetch asks the
 * service for a fresh delivery and streams the ZIP from the store through the host (`stream` / `x-accel`).
 */
class DriveArchive extends ValueObject
{
    public int $driveArchiveId = 0;

    /** @var string The ZIP's name (`….zip`) */
    public string $fileName = '';

    public int $fileCount = 0;

    public int $folderCount = 0;

    /** @var int The bytes of every file together (the ZIP is slightly larger) */
    public int $totalBytes = 0;

    /** @var DateTime|null The archive is delivered until then (`archives.lifetimeSeconds` of the service, 15 minutes) */
    public ?DateTime $expiresAt = null;

    /** @var DriveArchiveSkippedItems Selected files the ZIP leaves out; listed in a text file inside it too */
    public DriveArchiveSkippedItems $skippedItems;

    /** @var string|null The host's download URL (no session needed, valid until `expiresAt`) */
    public ?string $downloadUrl = null;

    public function __construct()
    {
        $this->skippedItems = new DriveArchiveSkippedItems();
        parent::__construct();
    }
}
