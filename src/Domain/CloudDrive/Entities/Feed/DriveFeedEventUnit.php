<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Feed;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * One unit of a feed page the consumer handles in its own savepoint
 * ({@see \DDD\Domain\CloudDrive\Services\Feed\DriveFeedConsumerService::buildEventUnits()}): one SPACE_ERASED or
 * TRANSFER_PREPARED event, or a run of PURGED events; the positions of its first and last event in the page.
 */
class DriveFeedEventUnit extends ValueObject
{
    public int $firstIndex = 0;

    public int $lastIndex = 0;

    public static function create(int $firstIndex, int $lastIndex): static
    {
        $driveFeedEventUnit = new static();
        $driveFeedEventUnit->firstIndex = $firstIndex;
        $driveFeedEventUnit->lastIndex = $lastIndex;
        return $driveFeedEventUnit;
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic($this->firstIndex . '-' . $this->lastIndex);
    }
}
