<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\External;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * @property DriveExternalBulkItemResult[] $elements
 * @method DriveExternalBulkItemResult[] getElements()
 */
class DriveExternalBulkItemResults extends ObjectSet
{
    public function countOk(): int
    {
        return count(array_filter($this->getElements(), static fn(DriveExternalBulkItemResult $driveExternalBulkItemResult): bool => $driveExternalBulkItemResult->isOk));
    }
}
