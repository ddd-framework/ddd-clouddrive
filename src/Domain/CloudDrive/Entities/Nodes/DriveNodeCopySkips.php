<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Nodes;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * The nodes inside copied folders that were left out.
 *
 * @property DriveNodeCopySkip[] $elements
 * @method DriveNodeCopySkip[] getElements()
 */
class DriveNodeCopySkips extends ObjectSet
{
}
