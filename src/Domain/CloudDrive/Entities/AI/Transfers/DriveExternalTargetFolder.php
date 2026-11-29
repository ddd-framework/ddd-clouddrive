<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\AI\Transfers;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalItem;

/** The deepest folder of a transfer's target path that exists in the mirror, and the rest of the path the step creates */
class DriveExternalTargetFolder extends ValueObject
{
    public ?DriveExternalItem $folderItem = null;

    /** @var string The part of the target path below {@see $folderItem} that does not exist yet ('' = none) */
    public string $missingFolderPath = '';

    public static function of(DriveExternalItem $folderItem, string $missingFolderPath): static
    {
        $driveExternalTargetFolder = new static();
        $driveExternalTargetFolder->folderItem = $folderItem;
        $driveExternalTargetFolder->missingFolderPath = $missingFolderPath;
        return $driveExternalTargetFolder;
    }
}
