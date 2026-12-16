<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents\Support;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItems;
use DDD\Domain\CloudDrive\Services\DriveSearchService;

/** The drive search service with a rerank that counts its calls and answers the items in reverse order (no model) */
class CountingRerankDriveSearchService extends DriveSearchService
{
    public int $rerankCount = 0;

    /** @var int[] The items of each rerank */
    public array $rerankedItemCounts = [];

    public function __construct()
    {
    }

    public function rerankContentHitsWhenDue(string $query, ?bool $inContent, bool $isContentSearchAvailable, DriveNodeListItems $driveNodeListItems): DriveNodeListItems
    {
        $this->rerankCount++;
        $this->rerankedItemCounts[] = $driveNodeListItems->count();
        $reversedItems = new DriveNodeListItems();
        foreach (array_reverse(array_values($driveNodeListItems->getElements())) as $driveNodeListItem) {
            $reversedItems->add($driveNodeListItem);
        }
        return $reversedItems;
    }
}
