<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Nodes;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * The creators of a space or folder: by name for a filter's choice list (unnamed last)
 *
 * @property DriveUploader[] $elements
 * @method DriveUploader[] getElements()
 * @method DriveUploader|null getByUniqueKey(string $uniqueKey)
 */
class DriveUploaders extends ObjectSet
{
}
