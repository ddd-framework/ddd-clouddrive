<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Nodes;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * Hit counts of a search per type, place and period: the hits above the quality cut of the whole search (not only of
 * its page). The type counts ignore the request's type filter and the period counts its time filter, so a screen can
 * offer every other choice with its count.
 */
class DriveSearchFacets extends ValueObject
{
    /** Changed today (the request's `timeZone`) */
    public const string PERIOD_TODAY = 'TODAY';

    /** Changed in the last 7 days, today included */
    public const string PERIOD_LAST_7_DAYS = 'LAST_7_DAYS';

    /** Changed in the last 30 days, today included */
    public const string PERIOD_LAST_30_DAYS = 'LAST_30_DAYS';

    /** Changed this calendar year */
    public const string PERIOD_THIS_YEAR = 'THIS_YEAR';

    /** @var string[] The fixed periods of {@see $recentPeriods}, narrowest first (each holds the narrower ones) */
    public const array RECENT_PERIODS = [self::PERIOD_TODAY, self::PERIOD_LAST_7_DAYS, self::PERIOD_LAST_30_DAYS, self::PERIOD_THIS_YEAR];

    /** @var DriveSearchFacetValues|null Hits per file family (`IMAGE`, `PDF`, …) */
    public ?DriveSearchFacetValues $families = null;

    /** @var DriveSearchFacetValues|null Hits per space (value = the space id) */
    public ?DriveSearchFacetValues $spaces = null;

    /** @var DriveSearchFacetValues|null Hits per month of the last change (value `Y-m`), newest first */
    public ?DriveSearchFacetValues $periods = null;

    /**
     * @var DriveSearchFacetValues|null Hits per fixed period of the last change ({@see RECENT_PERIODS}: TODAY,
     *     LAST_7_DAYS, LAST_30_DAYS, THIS_YEAR; overlapping: a hit of today counts in all four), in the request's time zone
     */
    public ?DriveSearchFacetValues $recentPeriods = null;

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic((string)spl_object_id($this));
    }
}
