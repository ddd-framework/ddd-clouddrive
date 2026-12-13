<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Nodes;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * The filters recognised in a query's text
 *
 * @property DriveSearchRecognizedFilter[] $elements
 * @method DriveSearchRecognizedFilter[] getElements()
 * @method DriveSearchRecognizedFilter|null getByUniqueKey(string $uniqueKey)
 */
class DriveSearchRecognizedFilters extends ObjectSet
{
}
