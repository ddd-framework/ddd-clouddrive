<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Remote;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * Calls the client sends side by side, in their order
 *
 * @property DriveServiceCall[] $elements
 * @method DriveServiceCall[] getElements()
 */
class DriveServiceCalls extends ObjectSet
{
}
