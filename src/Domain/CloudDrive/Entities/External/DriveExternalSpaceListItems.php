<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\External;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * @property DriveExternalSpaceListItem[] $elements
 * @method DriveExternalSpaceListItem[] getElements()
 * @method DriveExternalSpaceListItem|null getByUniqueKey(string $uniqueKey)
 */
class DriveExternalSpaceListItems extends ObjectSet
{
}
