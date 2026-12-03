<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Spaces\Anchors;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * The spaces the clean-up of orphan spaces listed, by space id
 *
 * @property DriveOrphanSpaceDecision[] $elements
 * @method DriveOrphanSpaceDecision[] getElements()
 */
class DriveOrphanSpaceDecisions extends ObjectSet
{
    /** @return array<string, int> How many spaces had each action, by action (sorted by action) */
    public function countByAction(): array
    {
        $countsByAction = [];
        foreach ($this->getElements() as $driveOrphanSpaceDecision) {
            $countsByAction[$driveOrphanSpaceDecision->action] = ($countsByAction[$driveOrphanSpaceDecision->action] ?? 0) + 1;
        }
        ksort($countsByAction);
        return $countsByAction;
    }
}
