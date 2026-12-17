<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services;

use DDD\Domain\CloudDrive\Services\Search\DriveSearchQueryTranslationService;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItem;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItems;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchScope;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchFacets;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchPlaceCount;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchPlaceCounts;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchRecognizedFilters;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchUnreadableFiles;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListQuery;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchRequest;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchResult;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceCallsTrait;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceResponse;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodes;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;
use stdClass;
use Throwable;

/**
 * One search over the drive service's spaces the caller reads (C4): the service decides which spaces (at most 500,
 * `isCut` beyond) and answers the hits, files first, with an offset continuation; the client fills the people's names.
 * `inContent` true searches the files' content on a service with the content index (the result says so in
 * `isContentSearchAvailable`, each hit carries `passage`, `page`, `matchedBy`); a service without it answers
 * `inContent` as an unsupported filter. The service answers content hits in fused order (name and content hits);
 * the client reranks that page with ddd-ai's passage rerank when installed ({@see rerankContentHits()}, setting
 * `CloudDrive.settings.search.rerankContentHits`), within a deadline (setting
 * `CloudDrive.settings.search.rerankDeadlineMilliseconds`; past it the fused order stays). A service that skipped the
 * meaning part of a search says so (`meaningSkipped`, {@see DriveSearchResult::$isMeaningSkipped}). External spaces
 * (connected drives) are searched one by one through their connection, never here.
 */
class DriveSearchService extends Service
{
    /** A screen search taking this long logs its stages (translation, drive service, rank, host steps) */
    public const int SLOW_SCREEN_SEARCH_MILLISECONDS = 1000;

    use DriveServiceCallsTrait;

    /** @var int The most spaces one search covers; more readable spaces mark the answer as cut */
    public const int MAX_SPACES = 500;

    public const int DEFAULT_LIMIT = 50;

    public const int MAX_LIMIT = 200;

    /** @var string The setting that switches the rerank of content hits (default true) */
    public const string SETTING_RERANK_CONTENT_HITS = 'CloudDrive.settings.search.rerankContentHits';

    /**
     * @var string The setting that switches the rerank of content hits on the screen routes (the per-space and the
     *     cross-space search of the file manager; default false): the service answers its hits ranked by class with
     *     a quality cut, and a model call would cost the screen seconds. The agent's search keeps
     *     {@see SETTING_RERANK_CONTENT_HITS}
     */
    public const string SETTING_RERANK_SCREEN_CONTENT_HITS = 'CloudDrive.settings.search.rerankScreenContentHits';

    /** @var string The setting of the rerank's deadline in milliseconds (default {@see DEFAULT_RERANK_DEADLINE_MILLISECONDS}; 0 = none) */
    public const string SETTING_RERANK_DEADLINE_MILLISECONDS = 'CloudDrive.settings.search.rerankDeadlineMilliseconds';

    /** @var int The rerank's deadline when the setting is not given: past it the hits keep the service's (fused) order */
    public const int DEFAULT_RERANK_DEADLINE_MILLISECONDS = 3000;

    /** @var string The passage rerank of ddd-ai (optional package): used only when the class exists */
    public const string PASSAGE_RERANK_SERVICE_CLASS = 'DDD\\Domain\\AI\\Services\\Texts\\Rerank\\AIPassageRerankService';

    /** @var string The client's passage rerank with a deadline (registered only beside ddd-ai, {@see PASSAGE_RERANK_SERVICE_CLASS}) */
    public const string DEADLINE_PASSAGE_RERANK_SERVICE_CLASS = 'DDD\\Domain\\CloudDrive\\Services\\Search\\Rerank\\DriveSearchPassageRerankService';

    /** @var float {@see DriveNodeListItem::$rerankScore} of a hit the rerank kept */
    public const float RERANK_SCORE_KEPT = 1.0;

    /** @var float {@see DriveNodeListItem::$rerankScore} of a hit the rerank judged and left out */
    public const float RERANK_SCORE_LEFT_OUT = 0.0;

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
            throw new BadRequestException(DriveSearchRequest::WORDS_OR_FILTER_REQUIRED_MESSAGE);
        }
        static::parseContinuation($driveSearchRequest->continuation);
        /** @var DriveSearchQueryTranslationService $driveSearchQueryTranslationService */
        $driveSearchQueryTranslationService = DDDService::instance()->getService(DriveSearchQueryTranslationService::class);
        $driveSearchQueryTranslation = $driveSearchQueryTranslationService->applyQueryTranslationToRequest($driveSearchRequest, false);
        $onlySpaceIds = array_values(array_unique(array_filter(array_map('intval', $onlySpaceIds))));
        $driveServiceResponse = $this->readFromService('GET', '/search', [
            'query' => $driveSearchRequest->query,
            'kinds' => $driveSearchRequest->kinds !== [] ? implode(',', $driveSearchRequest->kinds) : null,
            'families' => $driveSearchRequest->families !== [] ? implode(',', $driveSearchRequest->families) : null,
            'changedSince' => $driveSearchRequest->changedSince?->format('Y-m-d'),
            'changedUntil' => $driveSearchRequest->changedUntil?->format('Y-m-d'),
            'minSizeBytes' => $driveSearchRequest->minSizeBytes,
            'maxSizeBytes' => $driveSearchRequest->maxSizeBytes,
            'inContent' => $driveSearchRequest->inContent,
            'continuation' => $driveSearchRequest->continuation,
            'limit' => max(1, min(static::MAX_LIMIT, $driveSearchRequest->limit ?? static::DEFAULT_LIMIT)),
            'deadlineMilliseconds' => $driveSearchRequest->deadlineMilliseconds,
            'spaceIds' => $onlySpaceIds !== [] ? implode(',', $onlySpaceIds) : null,
            'includeSystem' => $driveSearchRequest->includeSystem,
            'includeBelowCut' => $driveSearchRequest->includeBelowCut ? true : null,
            'recognizeFilters' => $driveSearchRequest->recognizeFilters ? true : null,
            'declinedRecognizedFilters' => $driveSearchRequest->declinedRecognizedFilters !== [] ? implode(',', $driveSearchRequest->declinedRecognizedFilters) : null,
            'autoCorrect' => $driveSearchRequest->autoCorrect ? true : null,
            'literalQuery' => $driveSearchRequest->literalQuery ? true : null,
            'placeCounts' => $driveSearchRequest->placeCounts ? true : null,
            'facets' => $driveSearchRequest->facets ? true : null,
            'translatedTerms' => $driveSearchRequest->translatedTerms !== [] ? implode('|', $driveSearchRequest->translatedTerms) : null,
            'timeZone' => $driveSearchRequest->timeZone,
            'unreadable' => $driveSearchRequest->unreadable !== [] ? implode(',', $driveSearchRequest->unreadable) : null,
        ]);
        $driveSearchResult = new DriveSearchResult();
        $driveSearchResult->items = $driveServiceResponse->hydrate('items', DriveNodeListItems::class) ?? new DriveNodeListItems();
        $driveSearchResult->nextContinuation = $driveServiceResponse->get('nextContinuation');
        $driveSearchResult->supportedSearchFilters = array_values(array_map('strval', (array)($driveServiceResponse->get('supportedSearchFilters') ?? [])));
        $driveSearchResult->unsupportedFilters = array_values(array_map('strval', (array)($driveServiceResponse->get('unsupportedFilters') ?? [])));
        $driveSearchResult->isCut = (bool)$driveServiceResponse->get('isCut');
        $driveSearchResult->isContentSearchAvailable = (bool)$driveServiceResponse->get('isContentSearchAvailable');
        $driveSearchResult->isMeaningSearchAvailable = (bool)$driveServiceResponse->get('isMeaningSearchAvailable');
        $driveSearchResult->isMeaningSkipped = static::isMeaningSkippedInAnswer($driveServiceResponse);
        $meaningSkippedReason = $driveServiceResponse->get('meaningSkippedReason');
        $driveSearchResult->meaningSkippedReason = $driveSearchResult->isMeaningSkipped && is_string($meaningSkippedReason) && $meaningSkippedReason !== '' ? $meaningSkippedReason : null;
        $driveSearchResult->isQualityCutApplied = (bool)$driveServiceResponse->get('isQualityCutApplied');
        $driveSearchResult->belowCutCount = max(0, (int)$driveServiceResponse->get('belowCutCount'));
        $driveSearchResult->isMeaningUncertain = (bool)$driveServiceResponse->get('isMeaningUncertain');
        $driveSearchResult->skippedStages = array_values(array_filter(array_map('strval', (array)($driveServiceResponse->get('skippedStages') ?? [])), static fn (string $stage): bool => $stage !== ''));
        $driveSearchResult->searchTimings = static::findServiceSearchTimingsOfAnswer($driveServiceResponse);
        $orderedBy = $driveServiceResponse->get('orderedBy');
        $driveSearchResult->orderedBy = is_string($orderedBy) && $orderedBy !== '' ? $orderedBy : null;
        $meaningPendingFileCount = $driveServiceResponse->get('meaningPendingFileCount');
        $driveSearchResult->meaningPendingFileCount = is_numeric($meaningPendingFileCount) ? (int)$meaningPendingFileCount : null;
        $contentIndexPendingFileCount = $driveServiceResponse->get('contentIndexPendingFileCount');
        $driveSearchResult->contentIndexPendingFileCount = is_numeric($contentIndexPendingFileCount) ? (int)$contentIndexPendingFileCount : null;
        $contentWordsPendingFileCount = $driveServiceResponse->get('contentWordsPendingFileCount');
        $driveSearchResult->contentWordsPendingFileCount = is_numeric($contentWordsPendingFileCount) ? (int)$contentWordsPendingFileCount : null;
        $bestMeaningSimilarity = $driveServiceResponse->get('bestMeaningSimilarity');
        $driveSearchResult->bestMeaningSimilarity = is_numeric($bestMeaningSimilarity) ? (float)$bestMeaningSimilarity : null;
        $meaningSimilarityAtRank5 = $driveServiceResponse->get('meaningSimilarityAtRank5');
        $driveSearchResult->meaningSimilarityAtRank5 = is_numeric($meaningSimilarityAtRank5) ? (float)$meaningSimilarityAtRank5 : null;
        $driveSearchResult->queryTranslationSkippedReason = $driveSearchQueryTranslation->skippedReason;
        $driveSearchResult->queryTranslationPending = $driveSearchQueryTranslation->isPending;
        $driveSearchResult->scope = $driveServiceResponse->hydrate('scope', DriveSearchScope::class);
        $unreadableFileCount = $driveServiceResponse->get('unreadableFileCount');
        $driveSearchResult->unreadableFileCount = is_numeric($unreadableFileCount) ? max(0, (int)$unreadableFileCount) : null;
        $driveSearchResult->unreadableFiles = $driveServiceResponse->hydrate('unreadableFiles', DriveSearchUnreadableFiles::class);
        $driveSearchResult->facets = $driveServiceResponse->hydrate('facets', DriveSearchFacets::class);
        $driveSearchResult->recognizedFilters = $driveServiceResponse->hydrate('recognizedFilters', DriveSearchRecognizedFilters::class);
        $driveSearchResult->placeCounts = $driveServiceResponse->hydrate('placeCounts', DriveSearchPlaceCounts::class);
        $didYouMean = $driveServiceResponse->get('didYouMean');
        $driveSearchResult->didYouMean = is_string($didYouMean) && trim($didYouMean) !== '' ? $didYouMean : null;
        $correctedQuery = $driveServiceResponse->get('correctedQuery');
        $driveSearchResult->correctedQuery = is_string($correctedQuery) && trim($correctedQuery) !== '' ? $correctedQuery : null;
        $driveSearchResult->originalQueryHadNoHits = (bool)$driveServiceResponse->get('originalQueryHadNoHits');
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
     * The place count of a search answer asked with `placeCounts=true`: the count of `$placeKind`
     * ({@see DriveSearchScope::KINDS}; null: the narrowest place the answer counts). Null when the answer has none
     * (not asked for, an older service), the service skipped the counts (`skippedStages` `PLACE_COUNTS`: past its
     * enrichment budget or the request's deadline), or that place was not counted (count null)
     */
    public static function findPlaceCountOfAnswer(DriveServiceResponse $driveServiceResponse, ?string $placeKind): ?DriveSearchPlaceCount
    {
        $skippedStages = array_map('strval', (array)($driveServiceResponse->get('skippedStages') ?? []));
        if (in_array(DriveSearchResult::SKIPPED_STAGE_PLACE_COUNTS, $skippedStages, true)) {
            return null;
        }
        $driveSearchPlaceCounts = $driveServiceResponse->hydrate('placeCounts', DriveSearchPlaceCounts::class);
        if (!$driveSearchPlaceCounts instanceof DriveSearchPlaceCounts) {
            return null;
        }
        $driveSearchPlaceCount = $placeKind !== null
            ? $driveSearchPlaceCounts->findPlaceCountOfKind($placeKind)
            : ($driveSearchPlaceCounts->getElements()[array_key_first($driveSearchPlaceCounts->getElements()) ?? 0] ?? null);
        return $driveSearchPlaceCount instanceof DriveSearchPlaceCount && $driveSearchPlaceCount->count !== null ? $driveSearchPlaceCount : null;
    }

    /**
     * Whether a search answer says the service skipped the meaning part of its content search (`meaningSkipped`, also
     * read as `isMeaningSkipped`); false when the service does not send the flag
     */
    public static function isMeaningSkippedInAnswer(DriveServiceResponse $driveServiceResponse): bool
    {
        return (bool)($driveServiceResponse->get('meaningSkipped') ?? $driveServiceResponse->get('isMeaningSkipped') ?? false);
    }

    /**
     * The drive service's own stages of a search answer in `Server-Timing` form (`understand;dur=3, spaces;dur=4,
     * run;dur=900, …, total;dur=1650, content-names;dur=12, …, content-passages;dur=410, content-further;dur=220,
     * content-sentences;dur=0`): the answer's `searchTimings`, else its `Server-Timing` header (a service whose answer
     * does not declare the field); null from a service that answers neither
     */
    public static function findServiceSearchTimingsOfAnswer(DriveServiceResponse $driveServiceResponse): ?string
    {
        foreach ([$driveServiceResponse->get('searchTimings'), $driveServiceResponse->getHeader('Server-Timing')] as $serviceSearchTimings) {
            if (is_string($serviceSearchTimings) && trim($serviceSearchTimings) !== '') {
                return trim($serviceSearchTimings);
            }
        }
        return null;
    }

    /**
     * Whether the items of a search answer carry the breadcrumb of each hit (`folderNames`, drive service 3.10+): the
     * first item is asked, as the service sends the field on every item or on none; false without items
     */
    public static function isFolderNamesInAnswer(DriveServiceResponse $driveServiceResponse): bool
    {
        $items = $driveServiceResponse->get('items');
        $elements = $items instanceof stdClass ? ($items->elements ?? null) : $items;
        if (!is_array($elements) || $elements === []) {
            return false;
        }
        $firstItem = reset($elements);
        return $firstItem instanceof stdClass && property_exists($firstItem, 'folderNames') && is_array($firstItem->folderNames);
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
     * fused order after the ranked ones, so no hit is lost (the agent's `findFiles` leaves weak ones out by
     * {@see DriveNodeListItem::$rerankScore}, which this sets for every judged hit). Without the rerank (ddd-ai not
     * installed), past its deadline or when it failed the order stays and no score is set. A host overrides this to
     * rank differently.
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
        // the judged hits carry the verdict; a hit beyond the rerank's candidates was not judged and keeps null
        $judgedPassageCount = $this->findRerankJudgedPassageCount(count($driveNodeListItemElements));
        foreach ($driveNodeListItemElements as $fusedIndex => $driveNodeListItem) {
            $isKept = isset($rankByObjectId[spl_object_id($driveNodeListItem)]);
            $driveNodeListItem->rerankScore = $isKept ? static::RERANK_SCORE_KEPT : ($fusedIndex < $judgedPassageCount ? static::RERANK_SCORE_LEFT_OUT : null);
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

    /**
     * How many of the first passages the rerank judges: ddd-ai sends at most its `MAX_RERANK_CANDIDATES`; a rerank
     * without that constant judges all of them
     */
    protected function findRerankJudgedPassageCount(int $passageCount): int
    {
        $passageRerankService = $this->getPassageRerankService();
        $maxCandidatesConstant = $passageRerankService !== null ? get_class($passageRerankService) . '::MAX_RERANK_CANDIDATES' : null;
        if ($maxCandidatesConstant === null || !defined($maxCandidatesConstant)) {
            return $passageCount;
        }
        return min($passageCount, max(0, (int)constant($maxCandidatesConstant)));
    }

    /** The text of one hit for the rerank: its name, a newline and its passage; the name alone without passage */
    protected function buildRerankPassageText(DriveNodeListItem $driveNodeListItem): string
    {
        $passage = trim((string)($driveNodeListItem->passage ?? ''));
        return $passage !== '' ? $driveNodeListItem->name . "\n" . $passage : $driveNodeListItem->name;
    }

    /**
     * The indices of `$passageTexts` in reranked order (indices may be left out), from ddd-ai's
     * `AIPassageRerankService::rerankPassageIndices()` within the deadline {@see getRerankDeadlineMilliseconds()} (the
     * client's {@see DEADLINE_PASSAGE_RERANK_SERVICE_CLASS} gives the model call that timeout and tells a failed call
     * apart); null when the rerank is not available, failed or answered past the deadline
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
        $deadlineMilliseconds = $this->getRerankDeadlineMilliseconds();
        $startedAtNanoseconds = hrtime(true);
        $rankedPassageIndices = method_exists($passageRerankService, 'rerankPassageIndicesWithinDeadline')
            ? $passageRerankService->rerankPassageIndicesWithinDeadline($query, $passageTexts, $deadlineMilliseconds)
            : $passageRerankService->rerankPassageIndices($query, $passageTexts);
        $elapsedMilliseconds = (hrtime(true) - $startedAtNanoseconds) / 1_000_000;
        if (!is_array($rankedPassageIndices) || ($deadlineMilliseconds > 0 && $elapsedMilliseconds > $deadlineMilliseconds)) {
            return null;
        }
        return array_values($rankedPassageIndices);
    }

    /**
     * ddd-ai's passage rerank service from the container (the client's subclass with a deadline when registered); null
     * when ddd-ai (from 4.4) is not installed. Typed `object`: the client does not require ddd-ai.
     */
    protected function getPassageRerankService(): ?object
    {
        if (!class_exists(static::PASSAGE_RERANK_SERVICE_CLASS)) {
            return null;
        }
        if (static::PASSAGE_RERANK_SERVICE_CLASS === self::PASSAGE_RERANK_SERVICE_CLASS && class_exists(static::DEADLINE_PASSAGE_RERANK_SERVICE_CLASS)) {
            try {
                $deadlinePassageRerankService = DDDService::instance()->getService(static::DEADLINE_PASSAGE_RERANK_SERVICE_CLASS);
                if ($deadlinePassageRerankService !== null) {
                    return $deadlinePassageRerankService;
                }
            } catch (Throwable) {
                // not registered in this container: ddd-ai's own service, without the deadline's timeout
            }
        }
        return DDDService::instance()->getService(static::PASSAGE_RERANK_SERVICE_CLASS);
    }

    /** The setting {@see SETTING_RERANK_DEADLINE_MILLISECONDS} (unset = {@see DEFAULT_RERANK_DEADLINE_MILLISECONDS}, 0 = no deadline) */
    protected function getRerankDeadlineMilliseconds(): int
    {
        return max(0, (int)(Config::getSetting(static::SETTING_RERANK_DEADLINE_MILLISECONDS) ?? static::DEFAULT_RERANK_DEADLINE_MILLISECONDS));
    }

    /**
     * The screen's ranking of a content search page: reranked only when {@see SETTING_RERANK_SCREEN_CONTENT_HITS} is on
     * (default off: the service's rank classes and quality cut stand); otherwise the service's order. Never throws.
     */
    public function rankScreenContentHits(string $query, ?bool $inContent, bool $isContentSearchAvailable, DriveNodeListItems $driveNodeListItems): DriveNodeListItems
    {
        try {
            if (!(bool)(Config::getSetting(static::SETTING_RERANK_SCREEN_CONTENT_HITS) ?? false)) {
                return $driveNodeListItems;
            }
        } catch (Throwable) {
            return $driveNodeListItems;
        }
        return $this->rerankContentHitsWhenDue($query, $inContent, $isContentSearchAvailable, $driveNodeListItems);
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
