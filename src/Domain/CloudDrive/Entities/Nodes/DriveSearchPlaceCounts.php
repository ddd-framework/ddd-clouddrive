<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Nodes;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * The hit counts of a search's places, narrowest first (the folder with its subfolders, the space, every space of
 * ours, connected drives)
 *
 * @property DriveSearchPlaceCount[] $elements
 * @method DriveSearchPlaceCount[] getElements()
 * @method DriveSearchPlaceCount|null getByUniqueKey(string $uniqueKey)
 */
class DriveSearchPlaceCounts extends ObjectSet
{
    /** The count of the first place of a kind ({@see DriveSearchScope::KINDS}); null when the set has none */
    public function findPlaceCountOfKind(string $kind): ?DriveSearchPlaceCount
    {
        foreach ($this->getElements() as $driveSearchPlaceCount) {
            if ($driveSearchPlaceCount->kind === $kind) {
                return $driveSearchPlaceCount;
            }
        }
        return null;
    }
}
