<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\AI\Transfers;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * The files of one batch copy into an external drive, in the order planned.
 *
 * @property DriveExternalCopyPart[] $elements
 * @method DriveExternalCopyPart[] getElements()
 */
class DriveExternalCopyParts extends ObjectSet
{
    /** The parts as the step's `copyPartsJson` */
    public function buildStepPartsJson(): string
    {
        return (string)json_encode(array_map(static fn (DriveExternalCopyPart $driveExternalCopyPart): array => $driveExternalCopyPart->toStepPart(), array_values($this->getElements())));
    }
}
