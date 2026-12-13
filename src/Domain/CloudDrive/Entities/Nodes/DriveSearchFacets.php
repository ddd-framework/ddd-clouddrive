<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Nodes;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * Hit counts of a search per type, place and period. Reserved: the service answers no facets yet (the field is null);
 * the shape is fixed so a screen can build on it.
 */
class DriveSearchFacets extends ValueObject
{
    /** @var DriveSearchFacetValues|null Hits per file family (`IMAGE`, `PDF`, …) */
    public ?DriveSearchFacetValues $families = null;

    /** @var DriveSearchFacetValues|null Hits per space (value = the space id) */
    public ?DriveSearchFacetValues $spaces = null;

    /** @var DriveSearchFacetValues|null Hits per month of the last change (value `Y-m`) */
    public ?DriveSearchFacetValues $periods = null;

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic((string)spl_object_id($this));
    }
}
