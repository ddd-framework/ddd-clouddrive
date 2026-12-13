<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Nodes;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * The values of one search facet, most hits first
 *
 * @property DriveSearchFacetValue[] $elements
 * @method DriveSearchFacetValue[] getElements()
 * @method DriveSearchFacetValue|null getByUniqueKey(string $uniqueKey)
 */
class DriveSearchFacetValues extends ObjectSet
{
}
