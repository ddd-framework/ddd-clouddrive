<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Remote;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * The drive calls of a process (or of a part of it) by route, keyed by route template
 *
 * @property DriveRouteCallCount[] $elements
 * @method DriveRouteCallCount[] getElements()
 * @method DriveRouteCallCount|null getByUniqueKey(string $uniqueKey)
 */
class DriveRouteCallCounts extends ObjectSet
{
    /** The count of a route; null when the route was not called */
    public function findByRouteTemplate(string $routeTemplate): ?DriveRouteCallCount
    {
        return $this->getByUniqueKey(DriveRouteCallCount::uniqueKeyStatic($routeTemplate));
    }

    /** The attempts sent over every route */
    public function countSent(): int
    {
        return array_sum(array_map(static fn(DriveRouteCallCount $driveRouteCallCount): int => $driveRouteCallCount->sentCount, $this->getElements()));
    }

    /** The reads the read memo answered over every route */
    public function countMemoHits(): int
    {
        return array_sum(array_map(static fn(DriveRouteCallCount $driveRouteCallCount): int => $driveRouteCallCount->memoHitCount, $this->getElements()));
    }
}
