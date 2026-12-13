<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Nodes;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * A filter the service recognised in the query's text ("pdf" → kinds=PDF, "*.xlsx" → kinds=SPREADSHEET, "letzte
 * Woche" → changed=2026-11-30..2026-12-06): its words are taken out of the searched text and applied as the filter. A
 * request that names it in `declinedRecognizedFilters` ({@see buildDeclineKey()}) searches those words as text again.
 */
class DriveSearchRecognizedFilter extends ValueObject
{
    /** A type word ("pdf", "Bild", "Tabelle", "presentation") */
    public const string RECOGNIZED_AS_TYPE_WORD = 'TYPE_WORD';

    /** A wildcard of an extension (`*.pdf`) */
    public const string RECOGNIZED_AS_WILDCARD = 'WILDCARD';

    /** A time word ("heute", "gestern", "last week") */
    public const string RECOGNIZED_AS_TIME_WORD = 'TIME_WORD';

    /**
     * The filter name of a recognised time: the value is a range of days `from..until` (`2026-11-30..2026-12-06`), both
     * ends inclusive; it stands for the request's `changedSince` and `changedUntil`
     */
    public const string FILTER_CHANGED = 'changed';

    /** @var string The request parameter it stands for: `kinds`, or {@see FILTER_CHANGED} (`changedSince` and `changedUntil`) */
    public string $filterName = '';

    /** @var string The value (`PDF`; for {@see FILTER_CHANGED} `2026-11-30..2026-12-06`) */
    public string $value = '';

    /** @var string The words of the query it was recognised in, as typed */
    public string $queryText = '';

    /** @var string|null How it was recognised: TYPE_WORD, WILDCARD or TIME_WORD; null from older services */
    public ?string $recognizedAs = null;

    public static function create(string $filterName, string $value, string $queryText, ?string $recognizedAs = null): static
    {
        $driveSearchRecognizedFilter = new static();
        $driveSearchRecognizedFilter->filterName = $filterName;
        $driveSearchRecognizedFilter->value = $value;
        $driveSearchRecognizedFilter->queryText = $queryText;
        $driveSearchRecognizedFilter->recognizedAs = $recognizedAs;
        return $driveSearchRecognizedFilter;
    }

    /** The value of `declinedRecognizedFilters` that takes this filter back: `filterName:value` */
    public function buildDeclineKey(): string
    {
        return $this->filterName . ':' . $this->value;
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic($this->filterName . ':' . $this->value);
    }
}
