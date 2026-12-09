<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\AI\Mounts;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * The nodes one drive tool call changed
 *
 * @property DriveChangedNode[] $elements
 * @method DriveChangedNode[] getElements()
 * @method DriveChangedNode|null first()
 */
class DriveChangedNodes extends ObjectSet
{
    /** A set of the given nodes */
    public static function of(DriveChangedNode ...$driveChangedNodes): static
    {
        $changedNodes = new static();
        foreach ($driveChangedNodes as $driveChangedNode) {
            $changedNodes->add($driveChangedNode);
        }
        return $changedNodes;
    }
}
