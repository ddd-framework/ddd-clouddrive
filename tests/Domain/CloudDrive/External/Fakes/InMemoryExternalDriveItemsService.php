<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\External\Fakes;

use DDD\Domain\CloudDrive\Entities\External\DriveExternalItem;
use DDD\Domain\CloudDrive\Services\External\DriveExternalItemsService;

/** The mirror items by id, from the in-memory mirror of the test */
class InMemoryExternalDriveItemsService extends DriveExternalItemsService
{
    public function __construct(public InMemoryExternalDriveContentService $inMemoryExternalDriveContentService)
    {
    }

    public function find(int|string|null $entityId, bool $useEntityRegistrCache = true): ?DriveExternalItem
    {
        return $this->inMemoryExternalDriveContentService->itemsById[(int)$entityId] ?? null;
    }
}
