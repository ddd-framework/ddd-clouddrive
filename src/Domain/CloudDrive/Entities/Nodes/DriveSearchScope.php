<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Nodes;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * Where a search looked: one folder with its subfolders, one space, every readable space of ours, or one connected
 * (external) drive. Every search looks at names, words and meaning alike; the scope only says where.
 */
class DriveSearchScope extends ValueObject
{
    /** A folder and everything below it (`inFolderId`) */
    public const string KIND_FOLDER = 'FOLDER';

    /** One space of ours */
    public const string KIND_SPACE = 'SPACE';

    /** Every space of ours the caller reads (or those of `spaceIds`) */
    public const string KIND_ALL_SPACES = 'ALL_SPACES';

    /** One connected drive (its provider's search: names, and its content only where the provider searches it) */
    public const string KIND_CONNECTED_DRIVE = 'CONNECTED_DRIVE';

    /** @var string[] */
    public const array KINDS = [self::KIND_FOLDER, self::KIND_SPACE, self::KIND_ALL_SPACES, self::KIND_CONNECTED_DRIVE];

    /** @var string FOLDER, SPACE, ALL_SPACES or CONNECTED_DRIVE ({@see KINDS}) */
    public string $kind = self::KIND_SPACE;

    /** @var int|null The space searched (FOLDER, SPACE, CONNECTED_DRIVE); null across spaces */
    public ?int $driveSpaceId = null;

    /** @var int|null The folder searched (FOLDER) */
    public ?int $folderNodeId = null;

    /** @var bool The folder's subfolders are searched too (always true for FOLDER) */
    public bool $includesSubfolders = false;

    /** @var int|null How many spaces were searched (ALL_SPACES) */
    public ?int $spaceCount = null;

    public static function create(string $kind, ?int $driveSpaceId = null, ?int $folderNodeId = null, ?int $spaceCount = null): static
    {
        $driveSearchScope = new static();
        $driveSearchScope->kind = in_array($kind, self::KINDS, true) ? $kind : self::KIND_SPACE;
        $driveSearchScope->driveSpaceId = $driveSpaceId;
        $driveSearchScope->folderNodeId = $driveSearchScope->kind === self::KIND_FOLDER ? $folderNodeId : null;
        $driveSearchScope->includesSubfolders = $driveSearchScope->kind === self::KIND_FOLDER;
        $driveSearchScope->spaceCount = $spaceCount;
        return $driveSearchScope;
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic($this->kind . ':' . $this->driveSpaceId . ':' . $this->folderNodeId);
    }
}
