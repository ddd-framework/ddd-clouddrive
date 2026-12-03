<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Archives;

use DDD\Domain\Base\Entities\ValueObject;

/** One released blob of a space and its path inside a ZIP (K18; a connected drive's file the host materialised) */
class DriveArchiveBlobEntry extends ValueObject
{
    public int $driveBlobId = 0;

    public string $path = '';

    public static function create(int $driveBlobId, string $path): static
    {
        $driveArchiveBlobEntry = new static();
        $driveArchiveBlobEntry->driveBlobId = $driveBlobId;
        $driveArchiveBlobEntry->path = $path;
        return $driveArchiveBlobEntry;
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic($this->driveBlobId . "\t" . $this->path);
    }
}
