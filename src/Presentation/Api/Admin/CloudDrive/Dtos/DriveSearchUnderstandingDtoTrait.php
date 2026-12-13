<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Admin\CloudDrive\Dtos;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchRequest;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchUnreadableFiles;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/**
 * The parameters of a search request beyond its words and filters, shared by the space search and the search across
 * spaces: filters recognised in the words, spelling correction, the counts of the places and the facets, the time zone of time words
 * and period counts, and the list of the files the index cannot read. A service before the one that knows them ignores
 * them (the answer's fields stay null).
 */
trait DriveSearchUnderstandingDtoTrait
{
    /**
     * @var bool|null Recognise filters in the words and apply them (type words such as "pdf" or "Bild", `*.xlsx`, time
     *     words such as "gestern" or "last week"); the answer names them in `recognizedFilters`. Default false
     */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?bool $recognizeFilters = null;

    /** @var string|null Recognised filters taken back, comma-separated `filterName:value` (their words are searched as text again) */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?string $declinedRecognizedFilters = null;

    /**
     * @var bool|null A query without any hit is searched once more with its spelling corrected by the names of the
     *     searched spaces (`correctedQuery` in the answer). Default false: only `didYouMean`
     */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?bool $autoCorrect = null;

    /** @var bool|null Search exactly the typed query: no correction and no suggestion (wins over `autoCorrect`) */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?bool $literalQuery = null;

    /** @var bool|null Answer the hit counts of the places too (`placeCounts`: the folder with its subfolders, the space, every space) */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?bool $placeCounts = null;

    /**
     * @var bool|null Answer the facets of the hits too (`facets`: per type without the type filter, per recent period
     *     — TODAY, LAST_7_DAYS, LAST_30_DAYS, THIS_YEAR — without the time filter, per space)
     */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?bool $facets = null;

    /**
     * @var string|null Translations of the query into the index languages, separated by `|` (`eye|Auge`): searched as
     *     words of a lower rank (TRANSLATED_WORDS). The admin routes fill it from the host's language model
     *     (`search.queryTranslation`); a caller may send its own
     */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?string $translatedTerms = null;

    /**
     * @var bool|null The typing rested on this query: the host may ask its language model for the query's
     *     translations (after the answer). Without it a query whose translation is not known yet is answered with
     *     `queryTranslationPending` and nothing is sent to the model; a known translation applies either way. The
     *     screen sends it `queryTranslationRestMilliseconds` after a pending answer when the query is still the same.
     *     Read by the host only, never sent to the drive service
     */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?bool $translateQuery = null;

    /** @var string|null The IANA time zone of time words and of the period counts (`Europe/Berlin`); default the service's */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?string $timeZone = null;

    /**
     * @var string|null Only the files whose content the index cannot read, comma-separated: SCANNED_PDF,
     *     PICTURE_WITHOUT_DESCRIPTION (words are then optional)
     */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?string $unreadable = null;

    /**
     * Sets these parameters on a search request
     *
     * @throws BadRequestException an unknown time zone or unreadable kind
     */
    protected function applySearchUnderstandingTo(DriveSearchRequest $driveSearchRequest): void
    {
        $driveSearchRequest->recognizeFilters = $this->recognizeFilters ?? false;
        $driveSearchRequest->declinedRecognizedFilters = DriveSearchRequest::parseDeclinedRecognizedFilters($this->declinedRecognizedFilters);
        $driveSearchRequest->autoCorrect = $this->autoCorrect ?? false;
        $driveSearchRequest->literalQuery = $this->literalQuery ?? false;
        $driveSearchRequest->placeCounts = $this->placeCounts ?? false;
        $driveSearchRequest->facets = $this->facets ?? false;
        $driveSearchRequest->translatedTerms = DriveSearchRequest::parseTranslatedTerms($this->translatedTerms);
        $driveSearchRequest->timeZone = DriveSearchRequest::parseTimeZone($this->timeZone);
        $driveSearchRequest->unreadable = DriveSearchUnreadableFiles::parseKinds($this->unreadable);
    }
}
