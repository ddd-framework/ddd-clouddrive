<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Versions;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * @property DriveFileVersionState[] $elements
 * @method DriveFileVersionState[] getElements()
 * @method DriveFileVersionState|null first()
 */
class DriveFileVersionStates extends ObjectSet
{
    /** The state of a version by its id, null when the answer left it out */
    public function findByVersionId(int $driveFileVersionId): ?DriveFileVersionState
    {
        foreach ($this->getElements() as $driveFileVersionState) {
            if ((int)($driveFileVersionState->driveFileVersion->id ?? 0) === $driveFileVersionId) {
                return $driveFileVersionState;
            }
        }
        return null;
    }
}
