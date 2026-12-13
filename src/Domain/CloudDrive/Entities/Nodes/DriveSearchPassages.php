<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Nodes;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * Further matched places of one file, in file order
 *
 * @property DriveSearchPassage[] $elements
 * @method DriveSearchPassage[] getElements()
 * @method DriveSearchPassage|null getByUniqueKey(string $uniqueKey)
 */
class DriveSearchPassages extends ObjectSet
{
}
