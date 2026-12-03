<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Archives;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * @property DriveArchiveSkippedItem[] $elements
 * @method DriveArchiveSkippedItem[] getElements()
 * @method DriveArchiveSkippedItem|null first()
 */
class DriveArchiveSkippedItems extends ObjectSet
{
}
