<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Admin\CloudDrive\Dtos;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchFacets;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchPlaceCounts;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchUnreadableFiles;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchRecognizedFilters;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchScope;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItems;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodes;
use DDD\Presentation\Base\Dtos\RestResponseDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** Files and folders, and the cursor of the next page. */
class DriveNodesGetResponseDto extends RestResponseDto
{
    /** @var DriveNodes The files and folders */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public DriveNodes $driveNodes;

    /** @var DriveNodeListItems|null The same nodes as a file manager draws them (family, scan status, names, thumbnails) */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public ?DriveNodeListItems $items = null;

    /** @var string|null Pass it as `cursor` for the next page */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public ?string $nextCursor = null;

    /** @var int|null About how many entries the whole list has (from counters, for "about N"); null for a filtered list */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public ?int $approximateTotalCount = null;

    /** @var string[] The filters this list takes (set by the search) */
    public array $supportedSearchFilters = [];

    /** @var string|null The search's next page (the same value as `nextCursor`), pass as `continuation` */
    public ?string $nextContinuation = null;

    /** @var string[] The search's filters that were set but not applied (`inContent`: the service has no content search) */
    public array $unsupportedFilters = [];

    /** @var bool The search stopped before covering everything it should (always false for one space of ours) */
    public bool $isCut = false;

    /**
     * @var bool The service searched the files' content (`inContent=true` on a service with the content index): the
     *     items carry `passage`, `page` and `matchedBy`; false = names only, `inContent` is then in `unsupportedFilters`
     */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public bool $isContentSearchAvailable = false;

    /** @var bool The meaning (dense) part of the content search answered; false = words and names only */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public bool $isMeaningSearchAvailable = false;

    /**
     * @var bool The service skipped the meaning (dense) part of this content search (e.g. past its deadline for the
     *     query's embedding): the items were found by words and names only; false when it searched by meaning, did not
     *     search the content, or is older and does not send the flag
     */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public bool $meaningSkipped = false;

    /**
     * @var string|null Why the meaning part was skipped ({@see \DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchResult::MEANING_SKIPPED_REASON_DEADLINE},
     *     `EMBEDDER_UNAVAILABLE`); null when it was not skipped or the service does not send a reason
     */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public ?string $meaningSkippedReason = null;

    /**
     * @var bool The service applied its quality cut to this content search: weak hits are left out and counted in
     *     `belowCutCount`; false without content search and from services before 3.8.0
     */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public bool $isQualityCutApplied = false;

    /** @var int Hits below the quality cut (answered only with `includeBelowCut=true`, then marked `isBelowCut`); 0 without cut */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public int $belowCutCount = 0;

    /**
     * @var bool The search found only meaning hits whose similarities lie too close together (or too low) to tell a
     *     match from noise: none is shown above the cut, `belowCutCount` counts them ("nothing certain found, show N
     *     weak hits"); false otherwise and from services before the one that sends it
     */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public bool $isMeaningUncertain = false;

    /**
     * @var string[] What the service left out of this answer to stay fast or because a part did not answer: `MEANING`
     *     (no query vector in time: words and names only), `FURTHER_MATCHES`, `MEANING_SENTENCES`, `PLACE_COUNTS`,
     *     `FACETS` (past `search.enrichmentBudgetMilliseconds`). The ranking and the quality cut always run; empty
     *     for a complete answer and from services before the one that sends it
     */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public array $skippedStages = [];

    /**
     * @var string|null The stages of the search and their milliseconds in `Server-Timing` form (`translate;dur=2,
     *     service;dur=640, …, service-run;dur=600, service-content-embed;dur=1, …`): the host's stages, then the drive
     *     service's prefixed `service-`; for admin screens and measurements
     */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public ?string $searchTimings = null;

    /**
     * @var string|null How the hits are ordered when it is not by relevance: `MODIFIED` for a search without words
     *     (filters only: every match, newest change first); null for a ranked search and from older services
     */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public ?string $orderedBy = null;

    /**
     * @var float|null The best cosine similarity of the query's meaning among the search's candidates (above and
     *     below the cut); null without a meaning search and from services before 3.15.0
     */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public ?float $bestMeaningSimilarity = null;

    /**
     * @var int|null How many hits of this page wait for part of their meaning vectors (passages indexed by words, their
     *     meaning vectors owed by a backlog): they may rank lower by meaning than they will; null from services
     *     before 3.15.2 and without a meaning search
     */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public ?int $meaningPendingFileCount = null;

    /**
     * @var int|null Files of the searched places whose index work is still owed (words or meaning: a fresh upload, a
     *     backlog), so a file not found yet is explained; null from services before 3.15.3
     */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public ?int $contentIndexPendingFileCount = null;

    /**
     * @var int|null Of {@see $contentIndexPendingFileCount}, the files whose words are not in the index yet (not found
     *     by their words); null from services before 3.15.3
     */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public ?int $contentWordsPendingFileCount = null;

    /**
     * @var float|null The fifth best such similarity (the last one when fewer): how far the best stands apart from
     *     the rest; null without a meaning search and from services before 3.15.0
     */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public ?float $meaningSimilarityAtRank5 = null;

    /**
     * @var string|null Why the query was searched without translations although the host translates short queries:
     *     FAILED (the language model gave no answer; kept a short while), DEADLINE (from releases before the pending
     *     translation); null when it was translated, is pending, not short or the host does not translate
     */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public ?string $queryTranslationSkippedReason = null;


    /**
     * @var bool The query's translation is still owed: made after this answer (a request with `translateQuery=true`),
     *     or waiting for a request that says the typing rested on the query (`queryTranslationRestMilliseconds` set).
     *     The screen searches once more and gets the translated hits; false otherwise
     */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public bool $queryTranslationPending = false;

    /**
     * @var int|null Set when the model was not asked because the request did not send `translateQuery=true`: the
     *     screen asks once more after this many milliseconds with `translateQuery=true` when the query is still the
     *     same (setting `search.queryTranslation.restMilliseconds`); null otherwise
     */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public ?int $queryTranslationRestMilliseconds = null;


    /**
     * @var string|null A spelling suggestion ("did you mean"): the query with a word of a name in the searched spaces in
     *     place of a typed word that found nothing; null when the query found hits or with `literalQuery=true`
     */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public ?string $didYouMean = null;

    /**
     * @var string|null The query searched instead of the typed one (it found nothing; `autoCorrect=true`); the screen
     *     offers the typed query with `literalQuery=true`. Null when the typed query was searched
     */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public ?string $correctedQuery = null;

    /** @var bool The typed query found no hit (with `correctedQuery`, or when only `didYouMean` is offered) */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public bool $originalQueryHadNoHits = false;

    /** @var DriveSearchScope|null Where the search looked: FOLDER (with subfolders), SPACE, ALL_SPACES or CONNECTED_DRIVE */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public ?DriveSearchScope $scope = null;

    /**
     * @var DriveSearchFacets|null Hits of the whole search per type (`families`, ignoring the type filter), space, month
     *     (`periods`) and fixed period (`recentPeriods`: TODAY, LAST_7_DAYS, LAST_30_DAYS, THIS_YEAR, ignoring the time
     *     filter); null without a content search
     */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public ?DriveSearchFacets $facets = null;

    /**
     * @var DriveSearchRecognizedFilters|null Filters recognised in the words and applied (`recognizeFilters=true`); null
     *     when none was recognised
     */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public ?DriveSearchRecognizedFilters $recognizedFilters = null;

    /**
     * @var DriveSearchPlaceCounts|null Hit counts of the places (`placeCounts=true`): the folder with its subfolders, the
     *     space, every space of ours (connected drives: count null)
     */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public ?DriveSearchPlaceCounts $placeCounts = null;

    /**
     * @var int|null Files in the scope whose content the index cannot read yet (pictures without description, tags or
     *     machine caption; scanned PDFs without text that OCR did not read); null when unknown (services without OCR and captions)
     */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public ?int $unreadableFileCount = null;

    /** @var DriveSearchUnreadableFiles|null `unreadableFileCount` split into scanned PDFs and pictures (listed with `unreadable=…`) */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public ?DriveSearchUnreadableFiles $unreadableFiles = null;
}
