<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\External;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * A file of a connected drive's ZIP with the folder path it takes inside the ZIP ('' = the ZIP's root)
 * ({@see \DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveAdminService::prepareArchive()})
 */
class DriveExternalArchiveFile extends ValueObject
{
    public DriveExternalItem $driveExternalItem;

    /** @var string The folder path inside the ZIP, '' = its root */
    public string $folderPath = '';

    public static function create(DriveExternalItem $driveExternalItem, string $folderPath): static
    {
        $driveExternalArchiveFile = new static();
        $driveExternalArchiveFile->driveExternalItem = $driveExternalItem;
        $driveExternalArchiveFile->folderPath = $folderPath;
        return $driveExternalArchiveFile;
    }

    /** A file selected twice (on its own and inside a selected folder) is fetched twice, as before: no content key */
    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic((string)spl_object_id($this));
    }
}
