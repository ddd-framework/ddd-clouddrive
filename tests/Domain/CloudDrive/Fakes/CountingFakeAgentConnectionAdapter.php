<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\Fakes;

use DDD\Domain\AI\Entities\Connections\Adapters\AgentConnectionDriveDownload;
use DDD\Domain\AI\Entities\Connections\Adapters\AgentConnectionDriveItem;
use DDD\Domain\AI\Entities\Connections\Adapters\AgentConnectionDriveItems;
use DDD\Domain\AI\Libs\Connections\AgentConnectionDriveSearchFilters;
use DDD\Domain\AI\Services\Connections\Adapters\Fake\FakeAgentConnectionAdapter;

/**
 * The FAKE drive that counts every provider read it answers (a test proves a refusal came before any provider call)
 * and whose item search may apply fewer filters than the FAKE's (a provider that cannot apply a filter).
 */
class CountingFakeAgentConnectionAdapter extends FakeAgentConnectionAdapter
{
    public static int $providerCalls = 0;

    /** @var string[]|null The filters the item search applies; null = the FAKE's */
    public static ?array $supportedItemSearchFilters = null;

    public static function resetCounting(): void
    {
        static::$providerCalls = 0;
        static::$supportedItemSearchFilters = null;
    }

    public function getDriveItem(string $itemId): AgentConnectionDriveItem
    {
        static::$providerCalls++;
        return parent::getDriveItem($itemId);
    }

    public function listFolderChildren(string $folderId, ?string $pageToken, int $pageSize): AgentConnectionDriveItems
    {
        static::$providerCalls++;
        return parent::listFolderChildren($folderId, $pageToken, $pageSize);
    }

    public function searchDriveItems(string $query, ?string $pageToken, int $pageSize): AgentConnectionDriveItems
    {
        static::$providerCalls++;
        return parent::searchDriveItems($query, $pageToken, $pageSize);
    }

    public function searchDriveItemsInSharedDrive(string $sharedDriveId, string $query, ?string $pageToken, int $pageSize): AgentConnectionDriveItems
    {
        static::$providerCalls++;
        return parent::searchDriveItemsInSharedDrive($sharedDriveId, $query, $pageToken, $pageSize);
    }

    public function searchDriveItemsWithFilters(string $query, ?string $pageToken, int $pageSize, AgentConnectionDriveSearchFilters $searchFilters, ?string $sharedDriveId = null): AgentConnectionDriveItems
    {
        static::$providerCalls++;
        return parent::searchDriveItemsWithFilters($query, $pageToken, $pageSize, $searchFilters, $sharedDriveId);
    }

    public function downloadDriveItem(string $itemId, ?string $exportMimeType, int $maximumBytes): AgentConnectionDriveDownload
    {
        static::$providerCalls++;
        return parent::downloadDriveItem($itemId, $exportMimeType, $maximumBytes);
    }

    public function getSupportedDriveItemSearchFilters(): array
    {
        return static::$supportedItemSearchFilters ?? parent::getSupportedDriveItemSearchFilters();
    }
}
