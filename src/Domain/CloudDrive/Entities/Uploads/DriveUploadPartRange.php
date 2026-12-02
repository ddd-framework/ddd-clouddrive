<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Uploads;

use DDD\Domain\Base\Entities\ValueObject;

/** One part of an upload sent in parts: its number (from 1) and the byte range of the content it carries */
class DriveUploadPartRange extends ValueObject
{
    public int $partNumber = 1;

    /** @var int The first byte of the part in the content */
    public int $offset = 0;

    /** @var int The part's length in bytes */
    public int $length = 0;

    public static function create(int $partNumber, int $offset, int $length): static
    {
        $driveUploadPartRange = new static();
        $driveUploadPartRange->partNumber = $partNumber;
        $driveUploadPartRange->offset = $offset;
        $driveUploadPartRange->length = $length;
        return $driveUploadPartRange;
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic((string)$this->partNumber);
    }
}
