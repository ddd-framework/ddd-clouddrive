<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Nodes;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * One page of a node list of the drive service (C1 children, C3 search, C5 trash): the nodes, their list items (names
 * and thumbnail URLs filled by the client) and how to go on (`nextCursor`; a search also `nextContinuation`)
 */
class DriveNodeListPage extends ValueObject
{
    public DriveNodes $driveNodes;

    public DriveNodeListItems $items;

    public ?string $nextCursor = null;

    public ?int $approximateTotalCount = null;

    /** @var string|null A search's continuation (the same value as `nextCursor`) */
    public ?string $nextContinuation = null;

    /** @var string[] The filter names the space's search takes */
    public array $supportedSearchFilters = [];

    /** @var string[] The filters of the request the search did not apply */
    public array $unsupportedFilters = [];

    /** @var bool A search: the service searched the files' content for this request (`inContent=true`, content index) */
    public bool $isContentSearchAvailable = false;

    /** @var bool A content search: its meaning (dense) part answered; false = words and names only */
    public bool $isMeaningSearchAvailable = false;

    /**
     * @var bool A content search: the service skipped its meaning part for this request (`meaningSkipped`, e.g. past its
     *     deadline); the hits were found by words and names only. False from a service that does not send the flag
     */
    public bool $isMeaningSkipped = false;

    public function __construct()
    {
        $this->driveNodes = new DriveNodes();
        $this->items = new DriveNodeListItems();
        parent::__construct();
    }
}
