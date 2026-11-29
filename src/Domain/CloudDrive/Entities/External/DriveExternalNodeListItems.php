<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\External;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * @property DriveExternalNodeListItem[] $elements
 * @method DriveExternalNodeListItem[] getElements()
 * @method DriveExternalNodeListItem|null getByUniqueKey(string $uniqueKey)
 */
class DriveExternalNodeListItems extends ObjectSet
{
}
