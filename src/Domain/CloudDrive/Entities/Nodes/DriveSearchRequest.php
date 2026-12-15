<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Nodes;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Infrastructure\Base\DateTime\Date;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DateTimeZone;

/**
 * What a person's search asks, in one shape for every place: a space of ours, all spaces of ours at once, and an
 * external drive. The kinds are the ones of the agent's `findFiles` (`AgentDriveFindRequest::KINDS` of ddd-agents);
 * each place applies what it can and names the filters it could not apply (`unsupportedFilters` of the answer),
 * never drops one silently.
 */
class DriveSearchRequest extends ValueObject
{
    /** The answer to a search without words and without a filter (400) */
    public const string WORDS_OR_FILTER_REQUIRED_MESSAGE = 'A search needs words or a filter: type a word, or choose a type, a time or a size.';

    public const string KIND_FILE = 'FILE';
    public const string KIND_FOLDER = 'FOLDER';
    public const string KIND_GOOGLE_DOC = 'GOOGLE_DOC';
    public const string KIND_GOOGLE_SHEET = 'GOOGLE_SHEET';
    public const string KIND_GOOGLE_SLIDES = 'GOOGLE_SLIDES';
    public const string KIND_PDF = 'PDF';
    public const string KIND_DOCUMENT = 'DOCUMENT';
    public const string KIND_SPREADSHEET = 'SPREADSHEET';
    public const string KIND_PRESENTATION = 'PRESENTATION';
    public const string KIND_IMAGE = 'IMAGE';
    public const string KIND_TEXT = 'TEXT';

    /** @var string[] Every kind a request may name (the values of `AgentDriveFindRequest::KINDS`) */
    public const array KINDS = [
        self::KIND_FILE, self::KIND_FOLDER, self::KIND_GOOGLE_DOC, self::KIND_GOOGLE_SHEET, self::KIND_GOOGLE_SLIDES,
        self::KIND_PDF, self::KIND_DOCUMENT, self::KIND_SPREADSHEET, self::KIND_PRESENTATION, self::KIND_IMAGE, self::KIND_TEXT,
    ];

    /**
     * @var array<string, string[]> A kind that stands for file families of our drive → those families. TEXT is every
     * file read as text: plain text and markdown (TEXT) and code and data files (CODE: JSON, XML, YAML, HTML, scripts),
     * the same as the agent's `findFiles` (`CloudDriveAgentDriveFileFinderService::FAMILIES_BY_KIND`).
     */
    public const array FAMILIES_BY_KIND = [
        self::KIND_PDF => [DriveFileFamily::FAMILY_PDF],
        self::KIND_DOCUMENT => [DriveFileFamily::FAMILY_DOCUMENT],
        self::KIND_SPREADSHEET => [DriveFileFamily::FAMILY_SPREADSHEET],
        self::KIND_PRESENTATION => [DriveFileFamily::FAMILY_PRESENTATION],
        self::KIND_IMAGE => [DriveFileFamily::FAMILY_IMAGE],
        self::KIND_TEXT => [DriveFileFamily::FAMILY_TEXT, DriveFileFamily::FAMILY_CODE],
    ];

    /**
     * The file families a kind stands for ({@see FAMILIES_BY_KIND}); none for FILE, FOLDER and a provider's native kind
     *
     * @return string[]
     */
    public static function findFamiliesOfKind(string $kind): array
    {
        return static::FAMILIES_BY_KIND[$kind] ?? [];
    }

    /** @var string[] The native kinds of a provider: no space of ours holds one */
    public const array PROVIDER_ONLY_KINDS = [self::KIND_GOOGLE_DOC, self::KIND_GOOGLE_SHEET, self::KIND_GOOGLE_SLIDES];

    public const string FILTER_KINDS = 'kinds';

    /** The families of our own files (`families`, or `family`: {@see DriveFileFamily::FAMILIES}); a connected drive applies the ones that are kinds */
    public const string FILTER_FAMILIES = 'families';
    public const string FILTER_CHANGED_SINCE = 'changedSince';
    public const string FILTER_CHANGED_UNTIL = 'changedUntil';
    public const string FILTER_MIN_SIZE_BYTES = 'minSizeBytes';
    public const string FILTER_MAX_SIZE_BYTES = 'maxSizeBytes';
    public const string FILTER_IN_CONTENT = 'inContent';

    /** @var string[] Every filter of the request */
    public const array FILTERS = [
        self::FILTER_KINDS, self::FILTER_CHANGED_SINCE, self::FILTER_CHANGED_UNTIL, self::FILTER_MIN_SIZE_BYTES,
        self::FILTER_MAX_SIZE_BYTES, self::FILTER_IN_CONTENT,
    ];

    /** @var string[] What a search of our own spaces applies: no content search (`inContent` true is named as not applied) */
    public const array OWN_SPACE_FILTERS = [
        self::FILTER_KINDS, self::FILTER_CHANGED_SINCE, self::FILTER_CHANGED_UNTIL, self::FILTER_MIN_SIZE_BYTES, self::FILTER_MAX_SIZE_BYTES,
    ];

    /** @var string Words of the name (an external drive also searches the content) */
    public string $query = '';

    /** @var string[] Of KINDS; empty = every kind */
    public array $kinds = [];

    /** @var string[] Of {@see DriveFileFamily::FAMILIES} (files only, CODE, VIDEO, ARCHIVE … too); empty = every family */
    public array $families = [];

    /** @var Date|null Changed on or after this day */
    public ?Date $changedSince = null;

    /** @var Date|null Changed on or before this day */
    public ?Date $changedUntil = null;

    /** @var int|null Files of at least this many bytes (folders drop out) */
    public ?int $minSizeBytes = null;

    /** @var int|null Files of at most this many bytes (folders drop out) */
    public ?int $maxSizeBytes = null;

    /** @var bool|null true = also in the content, false = the name only, null = the place's own way */
    public ?bool $inContent = null;

    /** @var string|null The place's own continuation of the previous page */
    public ?string $continuation = null;

    /** @var int|null Hits per page; null = the place's default */
    public ?int $limit = null;

    /**
     * @var int|null Milliseconds the caller still waits for the answer (`deadlineMilliseconds`, drive server 3.16.1:
     *     the ranking in full, passages while time is left, enrichments skipped past it; an older server ignores it);
     *     null = no deadline
     */
    public ?int $deadlineMilliseconds = null;

    /**
     * @var bool System nodes (`work/`, `.agent/`) of our spaces: true shows them, false (default) hides them; always
     *     sent, so a service from 0.5.0 never applies its own rule (shown where the caller manages); a service before
     *     0.5.0 never shows them
     */
    public bool $includeSystem = false;

    /**
     * @var bool A content search also answers the hits below its quality cut, after the others and marked `isBelowCut`
     *     (default false: they are only counted)
     */
    public bool $includeBelowCut = false;

    /**
     * @var bool Recognise filters in the query's text and apply them (type words such as "pdf" or "Bild", `*.xlsx`,
     *     time words such as "gestern" or "last week"): their words leave the searched text; the answer names them in
     *     `recognizedFilters`. Default false: the text is searched as typed
     */
    public bool $recognizeFilters = false;

    /**
     * @var string[] Recognised filters taken back (`filterName:value`, {@see DriveSearchRecognizedFilter::buildDeclineKey()}):
     *     their words are searched as text again
     */
    public array $declinedRecognizedFilters = [];

    /**
     * @var bool A query without any hit is searched once more with its spelling corrected by the names of the searched
     *     spaces; the answer names it (`correctedQuery`, `originalQueryHadNoHits`). Default false: only `didYouMean`
     */
    public bool $autoCorrect = false;

    /** @var bool Search exactly the typed query: no correction and no suggestion (wins over {@see $autoCorrect}) */
    public bool $literalQuery = false;

    /**
     * @var string[] Translations of a short query into the index languages (the host's language model makes them, the
     *     drive service has none): searched as words and names of a lower rank class (TRANSLATED_WORDS), at most 6
     */
    public array $translatedTerms = [];

    /** @var bool Answer the hit counts of the search's places too (`placeCounts`: folder, space, every space) */
    public bool $placeCounts = false;

    /**
     * @var bool Answer the facets of the hits too (`facets`: hits per type without the type filter, per recent period
     *     without the time filter, per space)
     */
    public bool $facets = false;

    /** @var string|null The IANA time zone of time words and of the period counts (`Europe/Berlin`); null = the service's */
    public ?string $timeZone = null;

    /**
     * @var string[] Only the files whose content the index cannot read, of these kinds ({@see DriveSearchUnreadableFiles::KINDS}):
     *     SCANNED_PDF, PICTURE_WITHOUT_DESCRIPTION; empty = every file
     */
    public array $unreadable = [];

    /**
     * The translated terms of a list separated by `|` (a term may hold a comma), trimmed, each once, at most 6 of at
     * most 60 characters
     *
     * @return string[]
     */
    public static function parseTranslatedTerms(?string $translatedTermsText): array
    {
        $translatedTerms = [];
        foreach (explode('|', (string)$translatedTermsText) as $translatedTerm) {
            $translatedTerm = trim((string)preg_replace('/\s+/u', ' ', $translatedTerm));
            if ($translatedTerm === '' || mb_strlen($translatedTerm) > 60 || in_array($translatedTerm, $translatedTerms, true)) {
                continue;
            }
            $translatedTerms[] = $translatedTerm;
            if (count($translatedTerms) >= 6) {
                break;
            }
        }
        return $translatedTerms;
    }

    /**
     * The decline keys of a comma list (`kinds:PDF,changed:2026-11-30..2026-12-06`), each once, at most 20; a key
     * without `:` is dropped
     *
     * @return string[]
     */
    public static function parseDeclinedRecognizedFilters(?string $declinedText): array
    {
        $declineKeys = [];
        foreach (explode(',', (string)$declinedText) as $declineKey) {
            $declineKey = trim($declineKey);
            if ($declineKey === '' || !str_contains($declineKey, ':') || mb_strlen($declineKey) > 120) {
                continue;
            }
            $declineKeys[] = $declineKey;
        }
        return array_slice(array_values(array_unique($declineKeys)), 0, 20);
    }

    /**
     * A time zone name, null for none
     *
     * @throws BadRequestException an unknown time zone
     */
    public static function parseTimeZone(?string $timeZoneText): ?string
    {
        $timeZoneText = trim((string)$timeZoneText);
        if ($timeZoneText === '') {
            return null;
        }
        if (!in_array($timeZoneText, DateTimeZone::listIdentifiers(), true) && $timeZoneText !== 'UTC') {
            throw new BadRequestException('timeZone is an IANA time zone name such as Europe/Berlin or UTC.');
        }
        return $timeZoneText;
    }

    /** @return string[] The filters that carry a value, by their names in FILTERS */
    public function getGivenFilterNames(): array
    {
        $values = [
            self::FILTER_KINDS => $this->kinds === [] ? null : $this->kinds,
            self::FILTER_FAMILIES => $this->families === [] ? null : $this->families,
            self::FILTER_CHANGED_SINCE => $this->changedSince,
            self::FILTER_CHANGED_UNTIL => $this->changedUntil,
            self::FILTER_MIN_SIZE_BYTES => $this->minSizeBytes,
            self::FILTER_MAX_SIZE_BYTES => $this->maxSizeBytes,
            self::FILTER_IN_CONTENT => $this->inContent,
        ];
        $givenFilterNames = [];
        foreach ($values as $filterName => $value) {
            if ($value !== null) {
                $givenFilterNames[] = $filterName;
            }
        }
        return $givenFilterNames;
    }

    /** True when a filter narrows the hits (`inContent` only widens or narrows the words, it filters nothing alone) */
    public function hasFilters(): bool
    {
        return array_diff($this->getGivenFilterNames(), [self::FILTER_IN_CONTENT]) !== [] || $this->unreadable !== [];
    }

    /** True when every kind asked for is a provider's native kind: no space of ours holds a hit */
    public function asksOnlyProviderKinds(): bool
    {
        return $this->kinds !== [] && array_diff($this->kinds, self::PROVIDER_ONLY_KINDS) === [];
    }

    /**
     * The kinds of a comma list, upper case, each once.
     *
     * @return string[]
     * @throws BadRequestException an unknown kind
     */
    public static function parseKinds(?string $kindsText): array
    {
        $kinds = [];
        foreach (explode(',', (string)$kindsText) as $kind) {
            $kind = strtoupper(trim($kind));
            if ($kind === '') {
                continue;
            }
            if (!in_array($kind, self::KINDS, true)) {
                throw new BadRequestException(sprintf('Unknown kind "%s"; one of %s.', $kind, implode(', ', self::KINDS)));
            }
            $kinds[] = $kind;
        }
        return array_values(array_unique($kinds));
    }

    /**
     * The families of one or more comma lists (`family` and `families` together), upper case, each once.
     *
     * @return string[]
     * @throws BadRequestException an unknown family
     */
    public static function parseFamilies(?string ...$familiesTexts): array
    {
        $families = [];
        foreach ($familiesTexts as $familiesText) {
            foreach (explode(',', (string)$familiesText) as $family) {
                $family = strtoupper(trim($family));
                if ($family === '') {
                    continue;
                }
                if (!in_array($family, DriveFileFamily::FAMILIES, true)) {
                    throw new BadRequestException(sprintf('Unknown family "%s"; one of %s.', $family, implode(', ', DriveFileFamily::FAMILIES)));
                }
                $families[] = $family;
            }
        }
        return array_values(array_unique($families));
    }

    /**
     * A day as `Y-m-d`, null for none.
     *
     * @throws BadRequestException
     */
    public static function parseDay(?string $dayText, string $parameterName): ?Date
    {
        if ($dayText === null || trim($dayText) === '') {
            return null;
        }
        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($dayText)) === 1 ? Date::fromString(trim($dayText)) : false;
        if (!$date instanceof Date) {
            throw new BadRequestException(sprintf('%s is a day as Y-m-d.', $parameterName));
        }
        return $date;
    }

    /**
     * @throws BadRequestException a negative size
     */
    public function requireValidSizes(): void
    {
        if (($this->minSizeBytes ?? 0) < 0 || ($this->maxSizeBytes ?? 0) < 0) {
            throw new BadRequestException('A size is zero or more bytes.');
        }
    }
}
