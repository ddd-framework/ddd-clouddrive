<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\External;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * @property DriveExternalConnectionListItem[] $elements
 * @method DriveExternalConnectionListItem[] getElements()
 * @method DriveExternalConnectionListItem|null getByUniqueKey(string $uniqueKey)
 */
class DriveExternalConnectionListItems extends ObjectSet
{
}
