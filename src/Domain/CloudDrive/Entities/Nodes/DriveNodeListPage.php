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

    /**
     * @var int A content search: the weaker hits below the service's quality cut, left out of the page and counted
     *     (`belowCutCount`); 0 without cut and from a service that does not send it
     */
    public int $belowCutCount = 0;

    /**
     * @var string|null What the search covered (`scope.kind`: {@see DriveSearchScope::KINDS}, FOLDER, SPACE, ALL_SPACES,
     *     CONNECTED_DRIVE); null from a service that does not send it
     */
    public ?string $scopeKind = null;

    /**
     * @var int|null A search asked with `placeCounts=true`: the hits above the cut of the searched place over every page
     *     (the answer's place count of {@see $scopeKind}: the folder, the space, or every searched space); null when not
     *     asked for, skipped by the service (`skippedStages` `PLACE_COUNTS`), not counted, or from an older service.
     *     A page split from a search across spaces carries the joint count on its first page, 0 on the others
     *     ({@see \DDD\Domain\CloudDrive\Services\AI\MountSearches\Grouped\CloudDriveAgentDriveGroupedMountSearchLoaderService::splitCrossSpaceAnswerIntoPages()})
     */
    public ?int $totalHitCount = null;

    /** @var bool {@see $totalHitCount} is a lower bound: the service's counting run reached its candidate limit */
    public bool $isTotalHitCountAtLeast = false;

    /**
     * @var bool A search: the service sent the breadcrumb of each hit (`folderNames` on the items, drive service 3.10+),
     *     so an empty list means a hit at the root; false from an older service and outside a search
     *     ({@see DriveNodeListItem::findPathInSpaceOfSearchHit()})
     */
    public bool $hasFolderNames = false;

    /**
     * @var string|null The host's own stages of the page for the agent's `findFiles`, `stage;dur=<ms>` joined by `, `
     *     (`search`, `rerank`, `prefetch`, `jointRerank` on the first page of a group reranked together, `retry` on the
     *     first page searched again after a refusal before work; the finder adds `plan`, `nodeReads` (the paths the
     *     answer's breadcrumbs did not give), `files` to its place's stages) and the drive service's own stages of
     *     the search prefixed `service-` ({@see addServiceSearchTimings()}: `service-run`, `service-content-passages`,
     *     `service-total`, …; none from a service that answers no stages); null when none were measured
     */
    public ?string $searchTimings = null;

    /** Prefix of the drive service's own stages in {@see $searchTimings} */
    public const string SERVICE_SEARCH_TIMING_PREFIX = 'service-';

    /** Adds a stage of `$milliseconds` to {@see $searchTimings} */
    public function addSearchTiming(string $stageName, int $milliseconds): void
    {
        $searchTiming = $stageName . ';dur=' . max(0, $milliseconds);
        $this->searchTimings = $this->searchTimings !== null && $this->searchTimings !== '' ? $this->searchTimings . ', ' . $searchTiming : $searchTiming;
    }

    /**
     * Adds the drive service's own stages of the search (its `searchTimings` or `Server-Timing` value,
     * {@see \DDD\Domain\CloudDrive\Services\DriveSearchService::findServiceSearchTimingsOfAnswer()}) to
     * {@see $searchTimings}, each prefixed {@see SERVICE_SEARCH_TIMING_PREFIX}; null or empty adds nothing (a service
     * before the stages)
     */
    public function addServiceSearchTimings(?string $serviceSearchTimings): void
    {
        foreach (array_filter(array_map('trim', explode(',', (string)$serviceSearchTimings))) as $serviceSearchTiming) {
            $searchTiming = static::SERVICE_SEARCH_TIMING_PREFIX . $serviceSearchTiming;
            $this->searchTimings = $this->searchTimings !== null && $this->searchTimings !== '' ? $this->searchTimings . ', ' . $searchTiming : $searchTiming;
        }
    }

    public function __construct()
    {
        $this->driveNodes = new DriveNodes();
        $this->items = new DriveNodeListItems();
        parent::__construct();
    }
}
