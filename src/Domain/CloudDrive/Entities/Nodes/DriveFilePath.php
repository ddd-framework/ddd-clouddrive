<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Nodes;

use DDD\Domain\Base\Entities\ValueObject;

/** A file path split into its folder path (`a/b`, `''` for the root) and the file name */
class DriveFilePath extends ValueObject
{
    public string $folderPath = '';

    public string $fileName = '';

    public static function create(string $folderPath, string $fileName): static
    {
        $driveFilePath = new static();
        $driveFilePath->folderPath = $folderPath;
        $driveFilePath->fileName = $fileName;
        return $driveFilePath;
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic($this->folderPath . '/' . $this->fileName);
    }
}
