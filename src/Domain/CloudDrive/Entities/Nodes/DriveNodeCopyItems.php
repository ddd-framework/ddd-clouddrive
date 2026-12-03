<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Nodes;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * One result per node a copy was asked for.
 *
 * @property DriveNodeCopyItem[] $elements
 * @method DriveNodeCopyItem[] getElements()
 */
class DriveNodeCopyItems extends ObjectSet
{
}
