<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\External;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * The files of a connected drive's ZIP in the order walked
 *
 * @property DriveExternalArchiveFile[] $elements
 * @method DriveExternalArchiveFile[] getElements()
 */
class DriveExternalArchiveFiles extends ObjectSet
{
    public function addFile(DriveExternalItem $driveExternalItem, string $folderPath): void
    {
        $driveExternalArchiveFile = DriveExternalArchiveFile::create($driveExternalItem, $folderPath);
        $this->add($driveExternalArchiveFile);
    }
}
