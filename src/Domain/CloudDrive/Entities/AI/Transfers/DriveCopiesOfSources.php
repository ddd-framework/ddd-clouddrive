<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\AI\Transfers;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * The checked copies of one `copyFiles` batch, in the order of their sources
 *
 * @property DriveCopyOfSource[] $elements
 * @method DriveCopyOfSource[] getElements()
 */
class DriveCopiesOfSources extends ObjectSet
{
}
