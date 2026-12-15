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
    /** The query's embedding did not come within the service's meaning deadline */
    public const string MEANING_SKIPPED_REASON_DEADLINE = 'DEADLINE';

    /** The service's query embedder did not answer */
    public const string MEANING_SKIPPED_REASON_EMBEDDER_UNAVAILABLE = 'EMBEDDER_UNAVAILABLE';

    /** The service's content index did not answer: the hits are by name only ({@see SKIPPED_STAGE_CONTENT}) */
    public const string MEANING_SKIPPED_REASON_INDEX_UNAVAILABLE = 'INDEX_UNAVAILABLE';

    /** The host's language model did not translate the query within its deadline */
    public const string QUERY_TRANSLATION_SKIPPED_DEADLINE = 'DEADLINE';

    /** The host's language model failed to translate the query */
    public const string QUERY_TRANSLATION_SKIPPED_FAILED = 'FAILED';

    public DriveNodeListItems $items;

    /** @var string|null Pass as `continuation` for the next page; null at the end */
    public ?string $nextContinuation = null;

    /** @var string[] The filters this search applies ({@see DriveSearchRequest::OWN_SPACE_FILTERS}) */
    public array $supportedSearchFilters = [];

    /** @var string[] The filters of the request that were set but not applied (`inContent`: no content search on this service) */
    public array $unsupportedFilters = [];

    /** @var bool Not every readable space was searched: the caller reads more spaces than one search takes */
    public bool $isCut = false;

    /**
     * @var bool The service searched the files' content for this request (`inContent=true` on a service with the
     *     content index); false otherwise, and `inContent` is then named in {@see $unsupportedFilters}
     */
    public bool $isContentSearchAvailable = false;

    /**
     * @var bool The meaning (dense) part of the content search answered; false = words and names only (e.g. the
     *     embedder was down) or no content search
     */
    public bool $isMeaningSearchAvailable = false;

    /**
     * @var bool The service skipped the meaning (dense) part of this content search, e.g. past its own deadline for the
     *     query's embedding (`meaningSkipped` of a drive service that sends it): the hits were found by words and names
     *     only; false when it searched by meaning, did not search the content, or does not send the flag
     */
    public bool $isMeaningSkipped = false;

    /**
     * @var string|null Why the service skipped the meaning part (`meaningSkippedReason`: {@see MEANING_SKIPPED_REASON_DEADLINE},
     *     {@see MEANING_SKIPPED_REASON_EMBEDDER_UNAVAILABLE}, or another value of a newer service); null when it was not
     *     skipped or the service does not send a reason
     */
    public ?string $meaningSkippedReason = null;

    /**
     * @var bool The service applied its quality cut to this content search: weak hits (a few of many query words, a
     *     meaning far behind the best) are left out and counted in {@see $belowCutCount}
     */
    public bool $isQualityCutApplied = false;

    /**
     * @var int Hits of this search below the quality cut (left out unless `includeBelowCut=true`; then answered after
     *     the others with `isBelowCut`); 0 without cut
     */
    public int $belowCutCount = 0;

    /**
     * @var bool The search found only meaning hits whose similarities lie too close together (or too low) to tell a
     *     match from noise: none is shown above the cut, `belowCutCount` counts them ("nothing certain found, show N
     *     weak hits"); false otherwise and from services before the one that sends it
     */
    public bool $isMeaningUncertain = false;

    /** Values of {@see $skippedStages} */
    public const string SKIPPED_STAGE_MEANING = 'MEANING';

    public const string SKIPPED_STAGE_FURTHER_MATCHES = 'FURTHER_MATCHES';

    public const string SKIPPED_STAGE_MEANING_SENTENCES = 'MEANING_SENTENCES';

    public const string SKIPPED_STAGE_PLACE_COUNTS = 'PLACE_COUNTS';

    public const string SKIPPED_STAGE_FACETS = 'FACETS';

    /** The content search did not answer (its index failed or timed out): names only */
    public const string SKIPPED_STAGE_CONTENT = 'CONTENT';

    /** Some hits come without their passage: the service read their texts too late (`passageOmittedReason` BUDGET; server 3.16.1) */
    public const string SKIPPED_STAGE_PASSAGES = 'PASSAGES';

    /**
     * @var string[] What the service left out of this answer to stay fast or because a part did not answer: `MEANING`
     *     (no query vector in time: words and names only), `FURTHER_MATCHES`, `MEANING_SENTENCES`, `PLACE_COUNTS`,
     *     `FACETS` (past `search.enrichmentBudgetMilliseconds`). The ranking and the quality cut always run; empty
     *     for a complete answer and from services before the one that sends it
     */
    public array $skippedStages = [];

    /**
     * @var string|null The stages of the search and their milliseconds in `Server-Timing` form (`translate;dur=2,
     *     service;dur=640, …, service-run;dur=600, service-content-embed;dur=1, …`): the host's stages, then the drive
     *     service's prefixed `service-`; for admin screens and measurements
     */
    public ?string $searchTimings = null;

    /** Value of {@see $orderedBy}: newest change first */
    public const string ORDERED_BY_MODIFIED = 'MODIFIED';

    /**
     * @var string|null How the hits are ordered when it is not by relevance: `MODIFIED` for a search without words
     *     (filters only: every match, newest change first); null for a ranked search and from older services
     */
    public ?string $orderedBy = null;

    /**
     * @var float|null The best cosine similarity of the query's meaning among the search's candidates (above and
     *     below the cut); null without a meaning search and from services before 3.15.0
     */
    public ?float $bestMeaningSimilarity = null;

    /**
     * @var int|null How many hits of this page wait for part of their meaning vectors (passages indexed by words, their
     *     meaning vectors owed by a backlog): they may rank lower by meaning than they will; null from services
     *     before 3.15.2 and without a meaning search
     */
    public ?int $meaningPendingFileCount = null;

    /**
     * @var int|null Files of the searched places whose index work is still owed (words or meaning: a fresh upload, a
     *     backlog), so a file not found yet is explained; null from services before 3.15.3
     */
    public ?int $contentIndexPendingFileCount = null;

    /**
     * @var int|null Of {@see $contentIndexPendingFileCount}, the files whose words are not in the index yet (not found
     *     by their words); null from services before 3.15.3
     */
    public ?int $contentWordsPendingFileCount = null;

    /**
     * @var float|null The fifth best such similarity (the last one when fewer): how far the best stands apart from
     *     the rest; null without a meaning search and from services before 3.15.0
     */
    public ?float $meaningSimilarityAtRank5 = null;

    /**
     * @var string|null Why the query was searched without translations although the host translates short queries:
     *     FAILED (the language model gave no answer; kept a short while), DEADLINE (from releases before the pending
     *     translation); null when it was translated, is pending, not short or the host does not translate
     */
    public ?string $queryTranslationSkippedReason = null;

    /**
     * @var bool The query's translation is being made (another request asks the model): the next search of the query
     *     is translated; false otherwise
     */
    public bool $queryTranslationPending = false;


    /**
     * @var string|null A spelling suggestion ("did you mean"): the query with a word of a name in the searched spaces in
     *     place of a typed word that found nothing; null when the query found hits, no close word exists, or the request
     *     asked for the literal query
     */
    public ?string $didYouMean = null;

    /**
     * @var string|null The query this answer searched instead of the typed one: the typed query found no hit, the
     *     request allowed the correction (`autoCorrect=true`) and {@see $didYouMean} found hits. The screen says "Showing
     *     results for …" and offers the typed query (`literalQuery=true`); null when the typed query was searched
     */
    public ?string $correctedQuery = null;

    /** @var bool The typed query found no hit (true with {@see $correctedQuery}, and when only {@see $didYouMean} is offered) */
    public bool $originalQueryHadNoHits = false;

    /** @var DriveSearchScope|null Where the search looked (folder with subfolders, space, all spaces, connected drive) */
    public ?DriveSearchScope $scope = null;

    /**
     * @var DriveSearchFacets|null Hits per type (`families`), space, month (`periods`) and fixed period (`recentPeriods`)
     *     of the whole search; null without a content search and from older services
     */
    public ?DriveSearchFacets $facets = null;

    /**
     * @var DriveSearchRecognizedFilters|null Filters recognised in the query's text (type words, `*.pdf`, time words)
     *     and applied (the request's `recognizeFilters=true`); null when none was recognised or the request did not ask
     */
    public ?DriveSearchRecognizedFilters $recognizedFilters = null;

    /**
     * @var DriveSearchPlaceCounts|null The hit counts of the search's places (the request's `placeCounts=true`): the
     *     folder with its subfolders, the space, every space of ours; connected drives null (their providers are asked
     *     one by one); null when not asked for and from older services
     */
    public ?DriveSearchPlaceCounts $placeCounts = null;

    /**
     * @var int|null Files in the scope whose content the index cannot read yet: pictures without description, tags or
     *     machine caption, scanned PDFs without text that OCR did not read (services with OCR and captions; a PDF stored before
     *     counts once the text backfill read it); null when unknown (older services, no previews table)
     */
    public ?int $unreadableFileCount = null;

    /**
     * @var DriveSearchUnreadableFiles|null {@see $unreadableFileCount} split into scanned PDFs and pictures without
     *     description; null when unknown. The request filter `unreadable` lists them
     */
    public ?DriveSearchUnreadableFiles $unreadableFiles = null;

    public function __construct()
    {
        $this->items = new DriveNodeListItems();
        parent::__construct();
    }
}
