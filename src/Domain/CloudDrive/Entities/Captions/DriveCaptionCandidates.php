<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Captions;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * Pictures offered for a caption, by node id
 *
 * @property DriveCaptionCandidate[] $elements
 * @method DriveCaptionCandidate[] getElements()
 */
class DriveCaptionCandidates extends ObjectSet
{
}
