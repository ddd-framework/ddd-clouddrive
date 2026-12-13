<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItem;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItems;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListQuery;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchRequest;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchResult;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceCallsTrait;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodes;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;
use Throwable;

/**
 * One search over the drive service's spaces the caller reads (C4): the service decides which spaces (at most 500,
 * `isCut` beyond) and answers the hits, files first, with an offset continuation; the client fills the people's names.
 * `inContent` true searches the files' content on a service with the content index (the result says so in
 * `isContentSearchAvailable`, each hit carries `passage`, `page`, `matchedBy`); a service without it answers
 * `inContent` as an unsupported filter. The service answers content hits in fused order (name and content hits);
 * the client reranks that page with ddd-ai's passage rerank when installed ({@see rerankContentHits()}, setting
 * `CloudDrive.settings.search.rerankContentHits`). External spaces (connected drives) are searched one by one
 * through their connection, never here.
 */
class DriveSearchService extends Service
{
    use DriveServiceCallsTrait;

    /** @var int The most spaces one search covers; more readable spaces mark the answer as cut */
    public const int MAX_SPACES = 500;

    public const int DEFAULT_LIMIT = 50;

    public const int MAX_LIMIT = 200;

    /** @var string The setting that switches the rerank of content hits (default true) */
    public const string SETTING_RERANK_CONTENT_HITS = 'CloudDrive.settings.search.rerankContentHits';

    /** @var string The passage rerank of ddd-ai (optional package): used only when the class exists */
    public const string PASSAGE_RERANK_SERVICE_CLASS = 'DDD\\Domain\\AI\\Services\\Texts\\Rerank\\AIPassageRerankService';

    /**
     * One page of hits in every readable space (or only in those of `$onlySpaceIds` the caller reads; an id the caller
     * does not read yields no hit), files first, each with its space
     *
     * @param int[] $onlySpaceIds
     * @throws BadRequestException no words and no filter, a bad continuation or size
     */
    public function searchReadableSpaces(DriveSearchRequest $driveSearchRequest, array $onlySpaceIds = []): DriveSearchResult
    {
        $driveSearchRequest->requireValidSizes();
        if (trim($driveSearchRequest->query) === '' && !$driveSearchRequest->hasFilters()) {
            throw new BadRequestException('A search needs words or a filter.');
        }
        static::parseContinuation($driveSearchRequest->continuation);
        $onlySpaceIds = array_values(array_unique(array_filter(array_map('intval', $onlySpaceIds))));
        $driveServiceResponse = $this->readFromService('GET', '/search', [
            'query' => $driveSearchRequest->query,
            'kinds' => $driveSearchRequest->kinds !== [] ? implode(',', $driveSearchRequest->kinds) : null,
            'changedSince' => $driveSearchRequest->changedSince?->format('Y-m-d'),
            'changedUntil' => $driveSearchRequest->changedUntil?->format('Y-m-d'),
            'minSizeBytes' => $driveSearchRequest->minSizeBytes,
            'maxSizeBytes' => $driveSearchRequest->maxSizeBytes,
            'inContent' => $driveSearchRequest->inContent,
            'continuation' => $driveSearchRequest->continuation,
            'limit' => max(1, min(static::MAX_LIMIT, $driveSearchRequest->limit ?? static::DEFAULT_LIMIT)),
            'spaceIds' => $onlySpaceIds !== [] ? implode(',', $onlySpaceIds) : null,
            'includeSystem' => $driveSearchRequest->includeSystem,
        ]);
        $driveSearchResult = new DriveSearchResult();
        $driveSearchResult->items = $driveServiceResponse->hydrate('items', DriveNodeListItems::class) ?? new DriveNodeListItems();
        $driveSearchResult->nextContinuation = $driveServiceResponse->get('nextContinuation');
        $driveSearchResult->supportedSearchFilters = array_values(array_map('strval', (array)($driveServiceResponse->get('supportedSearchFilters') ?? [])));
        $driveSearchResult->unsupportedFilters = array_values(array_map('strval', (array)($driveServiceResponse->get('unsupportedFilters') ?? [])));
        $driveSearchResult->isCut = (bool)$driveServiceResponse->get('isCut');
        $driveSearchResult->isContentSearchAvailable = (bool)$driveServiceResponse->get('isContentSearchAvailable');
        $driveSearchResult->isMeaningSearchAvailable = (bool)$driveServiceResponse->get('isMeaningSearchAvailable');
        $driveSearchResult->items = $this->rerankContentHitsWhenDue(
            $driveSearchRequest->query,
            $driveSearchRequest->inContent,
            $driveSearchResult->isContentSearchAvailable,
            $driveSearchResult->items
        );
        $this->getDriveActorNamesService()->fillNames([$driveSearchResult->items]);
        return $driveSearchResult;
    }

    /**
     * The hits of one search page in reranked order when it is due: the request asked for `inContent`, the service
     * searched the content (`$isContentSearchAvailable`), the page has at least 2 hits, words were given and the
     * setting {@see SETTING_RERANK_CONTENT_HITS} is on. Otherwise, and on any failure, the hits stay in the service's
     * (fused) order. Never throws.
     */
    public function rerankContentHitsWhenDue(string $query, ?bool $inContent, bool $isContentSearchAvailable, DriveNodeListItems $driveNodeListItems): DriveNodeListItems
    {
        if ($inContent !== true || !$isContentSearchAvailable || $driveNodeListItems->count() < 2 || trim($query) === '') {
            return $driveNodeListItems;
        }
        try {
            if (!$this->isContentHitRerankEnabled()) {
                return $driveNodeListItems;
            }
            return $this->rerankContentHits($query, $driveNodeListItems);
        } catch (Throwable) {
            return $driveNodeListItems;
        }
    }

    /**
     * The whole page of content hits in the order of the passage rerank: each hit as its name, a newline and its
     * passage (the name alone without passage, {@see buildRerankPassageText()}). Hits the rerank leaves out keep their
     * fused order after the ranked ones, so no hit is lost. Without the rerank (ddd-ai not installed) the order stays.
     * A host overrides this to rank differently.
     */
    protected function rerankContentHits(string $query, DriveNodeListItems $driveNodeListItems): DriveNodeListItems
    {
        $driveNodeListItemElements = array_values($driveNodeListItems->getElements());
        $passageTexts = array_map(fn(DriveNodeListItem $driveNodeListItem): string => $this->buildRerankPassageText($driveNodeListItem), $driveNodeListItemElements);
        $rankedPassageIndices = $this->findRerankedPassageIndices($query, $passageTexts);
        if ($rankedPassageIndices === null) {
            return $driveNodeListItems;
        }
        $rankByObjectId = [];
        foreach ($rankedPassageIndices as $rankedPassageIndex) {
            if (!is_int($rankedPassageIndex) || !isset($driveNodeListItemElements[$rankedPassageIndex])) {
                continue;
            }
            $objectId = spl_object_id($driveNodeListItemElements[$rankedPassageIndex]);
            $rankByObjectId[$objectId] ??= count($rankByObjectId);
        }
        // the hits the rerank left out follow in their fused order
        $rankCount = count($driveNodeListItemElements);
        foreach ($driveNodeListItemElements as $fusedIndex => $driveNodeListItem) {
            $rankByObjectId[spl_object_id($driveNodeListItem)] ??= $rankCount + $fusedIndex;
        }
        $driveNodeListItems->sort(static fn(DriveNodeListItem $driveNodeListItem, DriveNodeListItem $otherDriveNodeListItem): int
            => $rankByObjectId[spl_object_id($driveNodeListItem)] <=> $rankByObjectId[spl_object_id($otherDriveNodeListItem)]);
        return $driveNodeListItems;
    }

    /** The text of one hit for the rerank: its name, a newline and its passage; the name alone without passage */
    protected function buildRerankPassageText(DriveNodeListItem $driveNodeListItem): string
    {
        $passage = trim((string)($driveNodeListItem->passage ?? ''));
        return $passage !== '' ? $driveNodeListItem->name . "\n" . $passage : $driveNodeListItem->name;
    }

    /**
     * The indices of `$passageTexts` in reranked order (indices may be left out), from ddd-ai's
     * `AIPassageRerankService::rerankPassageIndices()`; null when the rerank is not available
     *
     * @param string[] $passageTexts
     * @return int[]|null
     */
    protected function findRerankedPassageIndices(string $query, array $passageTexts): ?array
    {
        $passageRerankService = $this->getPassageRerankService();
        if ($passageRerankService === null || !method_exists($passageRerankService, 'rerankPassageIndices')) {
            return null;
        }
        $rankedPassageIndices = $passageRerankService->rerankPassageIndices($query, $passageTexts);
        return is_array($rankedPassageIndices) ? array_values($rankedPassageIndices) : null;
    }

    /**
     * ddd-ai's passage rerank service from the container; null when ddd-ai (from 4.4) is not installed. Typed `object`:
     * the client does not require ddd-ai.
     */
    protected function getPassageRerankService(): ?object
    {
        if (!class_exists(static::PASSAGE_RERANK_SERVICE_CLASS)) {
            return null;
        }
        return DDDService::instance()->getService(static::PASSAGE_RERANK_SERVICE_CLASS);
    }

    /** The setting {@see SETTING_RERANK_CONTENT_HITS} (unset = on) */
    protected function isContentHitRerankEnabled(): bool
    {
        return (bool)(Config::getSetting(static::SETTING_RERANK_CONTENT_HITS) ?? true);
    }

    /**
     * The nodes of a search answer in the order of its (reranked) items: nodes without item keep their order after
     * them. For the per-space answer that carries both lists.
     */
    public function orderNodesLikeItems(DriveNodes $driveNodes, DriveNodeListItems $driveNodeListItems): void
    {
        $positionByNodeId = [];
        foreach (array_values($driveNodeListItems->getElements()) as $position => $driveNodeListItem) {
            $positionByNodeId[$driveNodeListItem->id] ??= $position;
        }
        $driveNodeElements = array_values($driveNodes->getElements());
        $rankByObjectId = [];
        foreach ($driveNodeElements as $originalIndex => $driveNode) {
            $rankByObjectId[spl_object_id($driveNode)] = $positionByNodeId[(int)($driveNode->id ?? 0)] ?? count($driveNodeElements) + $originalIndex;
        }
        $driveNodes->sort(static fn(object $driveNode, object $otherDriveNode): int
            => $rankByObjectId[spl_object_id($driveNode)] <=> $rankByObjectId[spl_object_id($otherDriveNode)]);
    }

    /**
     * The filters of the request that a search of the service's spaces does not apply: `inContent` true (no content
     * search). The same rule as an older service's (one without the content index), for answers the client builds
     * itself.
     *
     * @return string[]
     */
    public function findUnsupportedFilters(DriveSearchRequest $driveSearchRequest): array
    {
        return $driveSearchRequest->inContent === true ? [DriveSearchRequest::FILTER_IN_CONTENT] : [];
    }

    /** The list query of a request: the whole space, the words of the name, kinds, change window, size range */
    public function buildListQuery(DriveSearchRequest $driveSearchRequest): DriveNodeListQuery
    {
        $driveNodeListQuery = new DriveNodeListQuery();
        $driveNodeListQuery->isRecursive = true;
        $driveNodeListQuery->nameQuery = trim($driveSearchRequest->query) !== '' ? $driveSearchRequest->query : null;
        $driveNodeListQuery->kinds = $driveSearchRequest->kinds;
        $driveNodeListQuery->modifiedFrom = $driveSearchRequest->changedSince;
        $driveNodeListQuery->modifiedTo = $driveSearchRequest->changedUntil;
        $driveNodeListQuery->minSizeBytes = $driveSearchRequest->minSizeBytes;
        $driveNodeListQuery->maxSizeBytes = $driveSearchRequest->maxSizeBytes;
        return $driveNodeListQuery;
    }

    /**
     * The offset of a continuation (empty = the first page)
     *
     * @throws BadRequestException
     */
    public static function parseContinuation(?string $continuation): int
    {
        if ($continuation === null || $continuation === '') {
            return 0;
        }
        if (!ctype_digit($continuation)) {
            throw new BadRequestException('continuation is the nextContinuation of the previous page.');
        }
        return (int)$continuation;
    }
}
