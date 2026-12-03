<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Spaces\Anchors;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * The title changes of a refresh or backfill of stored space titles, by space id
 *
 * @property DriveSpaceTitleChange[] $elements
 * @method DriveSpaceTitleChange[] getElements()
 */
class DriveSpaceTitleChanges extends ObjectSet
{
    /** @return int[] The ids of the spaces, in the set's order */
    public function getDriveSpaceIds(): array
    {
        $driveSpaceIds = [];
        foreach ($this->getElements() as $driveSpaceTitleChange) {
            $driveSpaceIds[] = $driveSpaceTitleChange->driveSpaceId;
        }
        return $driveSpaceIds;
    }

    /** @return array<string, int> How many spaces had each outcome, by outcome (sorted by outcome) */
    public function countByOutcome(): array
    {
        $countsByOutcome = [];
        foreach ($this->getElements() as $driveSpaceTitleChange) {
            $countsByOutcome[$driveSpaceTitleChange->outcome] = ($countsByOutcome[$driveSpaceTitleChange->outcome] ?? 0) + 1;
        }
        ksort($countsByOutcome);
        return $countsByOutcome;
    }
}
