<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\AI\Transfers;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;

/** A file of our drive as the source of a transfer into an external drive: its name and its released bytes */
class DriveTransferSource extends ValueObject
{
    public string $name = '';

    public ?DriveBlob $driveBlob = null;

    public static function of(string $name, DriveBlob $driveBlob): static
    {
        $driveTransferSource = new static();
        $driveTransferSource->name = $name;
        $driveTransferSource->driveBlob = $driveBlob;
        return $driveTransferSource;
    }
}
