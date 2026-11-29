<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Nodes;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * One page of a search of our own spaces ({@see \DDD\Domain\CloudDrive\Services\DriveSearchService}): the hits as a
 * file manager draws them (each with its space), how to go on, what the search applies and which set filters it did
 * not apply.
 */
class DriveSearchResult extends ValueObject
{
    public DriveNodeListItems $items;

    /** @var string|null Pass as `continuation` for the next page; null at the end */
    public ?string $nextContinuation = null;

    /** @var string[] The filters this search applies ({@see DriveSearchRequest::OWN_SPACE_FILTERS}) */
    public array $supportedSearchFilters = [];

    /** @var string[] The filters of the request that were set but not applied (`inContent`: no content search here) */
    public array $unsupportedFilters = [];

    /** @var bool Not every readable space was searched: the caller reads more spaces than one search takes */
    public bool $isCut = false;

    public function __construct()
    {
        $this->items = new DriveNodeListItems();
        parent::__construct();
    }
}
