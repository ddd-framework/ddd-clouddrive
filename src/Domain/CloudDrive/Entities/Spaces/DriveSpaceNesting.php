<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Spaces;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * Where a space nests inside its group of a space list (fields `parentGroupKey`, `parentLabel`, `roleKey`, `roleLabel`,
 * `sortRank` of {@see DriveSpaceListItem}), from its anchor
 * ({@see \DDD\Domain\CloudDrive\Entities\Spaces\Anchors\DriveSpaceAnchor::nestUnder()}); the role label translated
 */
class DriveSpaceNesting extends ValueObject
{
    /** @var string The entry the space nests under (e.g. `world:12`) */
    public string $parentGroupKey = '';

    /** @var string The name of that entry (a plain name) */
    public string $parentLabel = '';

    /** @var string A code of the space's role under the entry */
    public string $roleKey = '';

    /** @var string The name of the space under the entry, translated */
    public string $roleLabel = '';

    /** @var int The order of the space under its entry (lower first) */
    public int $sortRank = 0;

    public static function create(string $parentGroupKey, string $parentLabel, string $roleKey, string $roleLabel, int $sortRank): static
    {
        $driveSpaceNesting = new static();
        $driveSpaceNesting->parentGroupKey = $parentGroupKey;
        $driveSpaceNesting->parentLabel = $parentLabel;
        $driveSpaceNesting->roleKey = $roleKey;
        $driveSpaceNesting->roleLabel = $roleLabel;
        $driveSpaceNesting->sortRank = $sortRank;
        return $driveSpaceNesting;
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic($this->parentGroupKey . "\t" . $this->roleKey . "\t" . $this->sortRank);
    }
}
