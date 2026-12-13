<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Captions;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * The pictures of a caption run, by node id
 *
 * @property DriveCaptionRunEntry[] $elements
 * @method DriveCaptionRunEntry[] getElements()
 */
class DriveCaptionRunEntries extends ObjectSet
{
    /** @return array<string, int> How many pictures had each outcome, by outcome (sorted) */
    public function countByOutcome(): array
    {
        $countsByOutcome = [];
        foreach ($this->getElements() as $driveCaptionRunEntry) {
            $countsByOutcome[$driveCaptionRunEntry->outcome] = ($countsByOutcome[$driveCaptionRunEntry->outcome] ?? 0) + 1;
        }
        ksort($countsByOutcome);
        return $countsByOutcome;
    }

    /** The cost of the run's model calls in USD (calls without a known cost count 0) */
    public function sumCostInUSD(): float
    {
        $costInUSD = 0.0;
        foreach ($this->getElements() as $driveCaptionRunEntry) {
            $costInUSD += $driveCaptionRunEntry->costInUSD ?? 0.0;
        }
        return $costInUSD;
    }
}
