<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Nodes;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * How many hits one place of a search holds (the counter of its tab), without its hits: the folder with its
 * subfolders, the space, every space of ours, or one connected drive. The places use the kinds of
 * {@see DriveSearchScope}. A count is the hits above the quality cut a search in that place answers.
 */
class DriveSearchPlaceCount extends ValueObject
{
    /** @var string FOLDER, SPACE, ALL_SPACES or CONNECTED_DRIVE ({@see DriveSearchScope::KINDS}) */
    public string $kind = DriveSearchScope::KIND_SPACE;

    /** @var int|null The space (FOLDER, SPACE, CONNECTED_DRIVE); null across spaces */
    public ?int $driveSpaceId = null;

    /** @var int|null The folder (FOLDER) */
    public ?int $folderNodeId = null;

    /**
     * @var int|null The hits above the quality cut in this place; null when the service cannot tell cheaply (a
     *     connected drive: its provider is asked by the host, one search per drive)
     */
    public ?int $count = null;

    /**
     * @var bool The count reached the most candidates one search ranks (the place holds at least this many hits; a
     *     screen shows "N+")
     */
    public bool $isAtLeast = false;

    public static function create(string $kind, ?int $driveSpaceId, ?int $folderNodeId, ?int $count, bool $isAtLeast = false): static
    {
        $driveSearchPlaceCount = new static();
        $driveSearchPlaceCount->kind = in_array($kind, DriveSearchScope::KINDS, true) ? $kind : DriveSearchScope::KIND_SPACE;
        $driveSearchPlaceCount->driveSpaceId = $driveSpaceId;
        $driveSearchPlaceCount->folderNodeId = $driveSearchPlaceCount->kind === DriveSearchScope::KIND_FOLDER ? $folderNodeId : null;
        $driveSearchPlaceCount->count = $count !== null ? max(0, $count) : null;
        $driveSearchPlaceCount->isAtLeast = $count !== null && $isAtLeast;
        return $driveSearchPlaceCount;
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic($this->kind . ':' . $this->driveSpaceId . ':' . $this->folderNodeId);
    }
}
