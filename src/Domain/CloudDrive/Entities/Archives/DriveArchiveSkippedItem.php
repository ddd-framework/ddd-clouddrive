<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Archives;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * A selected file a ZIP download leaves out: its path inside the ZIP (or `#<id>` when it was not found), the reason
 * code (`PENDING`, `BLOCKED`, `INFECTED`, `FAILED`, `NO_CONTENT`, `NOT_FOUND`, `LINK`; a connected drive also
 * `EXPORT_FAILED`, `NOT_ALLOWED`) and its sentence. The ZIP lists them in a text file at its root.
 */
class DriveArchiveSkippedItem extends ValueObject
{
    public const string REASON_EXPORT_FAILED = 'EXPORT_FAILED';
    public const string REASON_NOT_ALLOWED = 'NOT_ALLOWED';
    public const string REASON_LIMIT = 'LIMIT';

    public string $path = '';

    public string $reasonCode = '';

    public string $reason = '';

    public static function create(string $path, string $reasonCode, string $reason): static
    {
        $driveArchiveSkippedItem = new static();
        $driveArchiveSkippedItem->path = $path;
        $driveArchiveSkippedItem->reasonCode = $reasonCode;
        $driveArchiveSkippedItem->reason = $reason;
        return $driveArchiveSkippedItem;
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic($this->path . "\t" . $this->reasonCode);
    }
}
