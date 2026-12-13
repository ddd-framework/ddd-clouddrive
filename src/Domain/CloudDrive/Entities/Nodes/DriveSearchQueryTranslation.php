<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Nodes;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * The translations of a short search query into the index languages, made by the host's language model
 * ({@see \DDD\Domain\CloudDrive\Services\Search\DriveSearchQueryTranslationService}), or why there are none
 */
class DriveSearchQueryTranslation extends ValueObject
{
    /** @var string[] The translated terms ("eye" for "auge"), without the query itself */
    public array $terms = [];

    /** @var string|null Why the query was not translated although it should have been (`DriveSearchResult::QUERY_TRANSLATION_SKIPPED_*`) */
    public ?string $skippedReason = null;

    /** Whether the answer came from the cache (no model call) */
    public bool $isCached = false;

    /** Whether the model call runs after this response: the next search of the query is translated */
    public bool $isPending = false;

    /** Whether another request is making the model call (pending, not to be made again by this one) */
    public bool $isInFlightElsewhere = false;

    /**
     * Whether the model was not asked because the request did not say that the typing rested on the query (pending:
     * a request with `translateQuery=true` starts the call)
     */
    public bool $isAwaitingRestedQuery = false;

    /** @param string[] $terms */
    public static function create(array $terms, ?string $skippedReason = null, bool $isCached = false, bool $isPending = false, bool $isInFlightElsewhere = false, bool $isAwaitingRestedQuery = false): static
    {
        $driveSearchQueryTranslation = new static();
        $driveSearchQueryTranslation->terms = array_values(array_map('strval', $terms));
        $driveSearchQueryTranslation->skippedReason = $skippedReason;
        $driveSearchQueryTranslation->isCached = $isCached;
        $driveSearchQueryTranslation->isPending = $isPending;
        $driveSearchQueryTranslation->isInFlightElsewhere = $isInFlightElsewhere;
        $driveSearchQueryTranslation->isAwaitingRestedQuery = $isAwaitingRestedQuery;
        return $driveSearchQueryTranslation;
    }

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic((string)spl_object_id($this));
    }
}
