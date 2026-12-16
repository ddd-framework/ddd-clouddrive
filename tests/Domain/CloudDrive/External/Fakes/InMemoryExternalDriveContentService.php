<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\External\Fakes;

use DDD\Domain\AI\Entities\Connections\Adapters\AgentConnectionDriveItem;
use DDD\Domain\Base\Entities\Entity;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalItem;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalItems;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalRendition;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveContentService;
use DDD\Infrastructure\Base\DateTime\DateTime;

/**
 * The external drive's mirror and renditions in memory: only the row access is replaced, every rule (the gate, the
 * roots, the names, the intake) is the real service's.
 */
class InMemoryExternalDriveContentService extends ExternalDriveContentService
{
    /** @var DriveExternalItem[] by id */
    public array $itemsById = [];

    /** @var DriveExternalRendition[] by id */
    public array $renditionsById = [];

    protected int $nextItemId = 1000;

    protected int $nextRenditionId = 9000;

    /** @var callable[] the calls registered to run after the response */
    public array $callbacksAfterResponse = [];

    /** @var array<string, mixed> the cache of the marks of deferred fetches; null: no cache takes a mark */
    public ?array $cachedValuesByKey = [];

    /** What kernel.terminate does: runs the calls registered after the response */
    public function terminate(): void
    {
        $callbacksAfterResponse = $this->callbacksAfterResponse;
        $this->callbacksAfterResponse = [];
        foreach ($callbacksAfterResponse as $callbackAfterResponse) {
            $callbackAfterResponse();
        }
    }

    protected function runAfterResponse(callable $callback): void
    {
        $this->callbacksAfterResponse[] = $callback;
    }

    protected function readCachedValue(string $cacheKey): mixed
    {
        return $this->cachedValuesByKey[$cacheKey] ?? null;
    }

    protected function storeCachedValue(string $cacheKey, mixed $value, int $ttlSeconds): bool
    {
        if ($this->cachedValuesByKey === null) {
            return false;
        }
        $this->cachedValuesByKey[$cacheKey] = $value;
        return true;
    }

    protected function deleteCachedValue(string $cacheKey): void
    {
        if ($this->cachedValuesByKey !== null) {
            unset($this->cachedValuesByKey[$cacheKey]);
        }
    }

    /** The mirror row of a provider item in a space (a test asks for the ids the routes answer) */
    public function requireMirrorItem(DriveSpace $driveSpace, string $providerItemId): DriveExternalItem
    {
        $driveExternalItem = $this->findItemByProviderId($driveSpace, $providerItemId);
        if ($driveExternalItem === null) {
            throw new \RuntimeException(sprintf('No mirror row of %s in space %d.', $providerItemId, (int)$driveSpace->id));
        }
        return $driveExternalItem;
    }

    public function findChildren(DriveSpace $driveSpace, string $parentProviderItemId): DriveExternalItems
    {
        return $this->findItemsWhere($driveSpace, static fn (DriveExternalItem $driveExternalItem): bool => ($driveExternalItem->parentProviderItemId ?? null) === $parentProviderItemId, 'filesystemName');
    }

    public function findAllItems(DriveSpace $driveSpace, int $maximumItems): DriveExternalItems
    {
        return $this->findItemsWhere($driveSpace, static fn (DriveExternalItem $driveExternalItem): bool => ($driveExternalItem->parentProviderItemId ?? null) !== null, 'path', $maximumItems);
    }

    public function findKnownFolders(DriveSpace $driveSpace, int $maximumItems): DriveExternalItems
    {
        return $this->findItemsWhere($driveSpace, static fn (DriveExternalItem $driveExternalItem): bool => $driveExternalItem->kind === AgentConnectionDriveItem::KIND_FOLDER, 'path', $maximumItems);
    }

    public function isBlobHeldByRendition(int $driveBlobId): bool
    {
        foreach ($this->renditionsById as $driveExternalRendition) {
            if ((int)$driveExternalRendition->driveBlobId === $driveBlobId) {
                return true;
            }
        }
        return false;
    }

    public function findRendition(DriveExternalItem $driveExternalItem, string $format): ?DriveExternalRendition
    {
        foreach ($this->renditionsById as $driveExternalRendition) {
            if ((int)$driveExternalRendition->driveExternalItemId === (int)$driveExternalItem->id
                && (string)$driveExternalRendition->providerRevision === (string)$driveExternalItem->providerRevision
                && $driveExternalRendition->format === $format
            ) {
                return $driveExternalRendition;
            }
        }
        return null;
    }

    public function findItemByProviderId(DriveSpace $driveSpace, string $providerItemId): ?DriveExternalItem
    {
        foreach ($this->itemsById as $driveExternalItem) {
            if ((int)$driveExternalItem->driveSpaceId === (int)$driveSpace->id && (string)$driveExternalItem->providerItemId === $providerItemId) {
                return $driveExternalItem;
            }
        }
        return null;
    }

    protected function storeSyncTime(DriveExternalItem $folderItem, ?DateTime $syncedAt): void
    {
        $folderItem->syncedAt = $syncedAt;
    }

    protected function findItemWithoutRights(int $driveExternalItemId): ?DriveExternalItem
    {
        return $this->itemsById[$driveExternalItemId] ?? null;
    }

    protected function storeWithoutRights(Entity $entity): Entity
    {
        if ($entity instanceof DriveExternalItem) {
            $entity->id ??= $this->nextItemId++;
            $this->itemsById[(int)$entity->id] = $entity;
        }
        if ($entity instanceof DriveExternalRendition) {
            $entity->id ??= $this->nextRenditionId++;
            $this->renditionsById[(int)$entity->id] = $entity;
        }
        return $entity;
    }

    protected function deleteWithoutRights(Entity $entity): void
    {
        if ($entity instanceof DriveExternalItem) {
            foreach ($this->renditionsById as $renditionId => $driveExternalRendition) {
                if ((int)$driveExternalRendition->driveExternalItemId === (int)$entity->id) {
                    unset($this->renditionsById[$renditionId]);
                }
            }
            unset($this->itemsById[(int)$entity->id]);
        }
        if ($entity instanceof DriveExternalRendition) {
            unset($this->renditionsById[(int)$entity->id]);
        }
    }

    /** @param callable(DriveExternalItem): bool $condition */
    protected function findItemsWhere(DriveSpace $driveSpace, callable $condition, string $orderProperty, int $maximumItems = PHP_INT_MAX): DriveExternalItems
    {
        $matchingItems = [];
        foreach ($this->itemsById as $driveExternalItem) {
            if ((int)$driveExternalItem->driveSpaceId === (int)$driveSpace->id && $condition($driveExternalItem)) {
                $matchingItems[] = $driveExternalItem;
            }
        }
        usort($matchingItems, static fn (DriveExternalItem $item, DriveExternalItem $otherItem): int => strcmp((string)$item->$orderProperty, (string)$otherItem->$orderProperty));
        $driveExternalItems = DriveExternalItems::newInstance();
        foreach (array_slice($matchingItems, 0, $maximumItems) as $driveExternalItem) {
            $driveExternalItems->add($driveExternalItem);
        }
        return $driveExternalItems;
    }

    protected function deleteRenditionsOfItem(DriveExternalItem $driveExternalItem): void
    {
        foreach ($this->renditionsById as $renditionId => $driveExternalRendition) {
            if ((int)$driveExternalRendition->driveExternalItemId !== (int)$driveExternalItem->id) {
                continue;
            }
            unset($this->renditionsById[$renditionId]);
            $driveBlobId = (int)$driveExternalRendition->driveBlobId;
            if ($driveBlobId > 0 && !$this->isBlobHeldByRendition($driveBlobId)) {
                $this->getExternalDriveBlobsService()->purgeBlob($driveBlobId);
            }
        }
    }
}
