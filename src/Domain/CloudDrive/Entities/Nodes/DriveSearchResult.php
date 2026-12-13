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

    /** @var string|null Reserved for a spelling suggestion ("did you mean"); always null in this release */
    public ?string $didYouMean = null;

    /** @var DriveSearchScope|null Where the search looked (folder with subfolders, space, all spaces, connected drive) */
    public ?DriveSearchScope $scope = null;

    /** @var DriveSearchFacets|null Reserved: hits per type, place and period; null in this release */
    public ?DriveSearchFacets $facets = null;

    /** @var DriveSearchRecognizedFilters|null Reserved: filters recognised in the query's text; null in this release */
    public ?DriveSearchRecognizedFilters $recognizedFilters = null;

    /**
     * @var int|null Files in the scope whose content the index cannot read yet: pictures without description, tags or
     *     machine caption, scanned PDFs without text that OCR did not read (services with OCR and captions; a PDF stored before
     *     counts once the text backfill read it); null when unknown (older services, no previews table)
     */
    public ?int $unreadableFileCount = null;

    public function __construct()
    {
        $this->items = new DriveNodeListItems();
        parent::__construct();
    }
}
