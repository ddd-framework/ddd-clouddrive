<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\External\Fakes;

use DDD\Domain\AI\Entities\Connections\Adapters\AgentConnectionDriveDownload;
use DDD\Domain\AI\Services\Connections\Adapters\Fake\FakeAgentConnectionAdapter;

/**
 * The fake provider that counts its downloads of bytes (a byte fetch, not a metadata read); static, since the adapter
 * is copied per connection ({@see FakeAgentConnectionAdapter::forConnection()})
 */
class DownloadCountingFakeAgentConnectionAdapter extends FakeAgentConnectionAdapter
{
    public static int $downloadCount = 0;

    public function downloadDriveItem(string $itemId, ?string $exportMimeType, int $maximumBytes): AgentConnectionDriveDownload
    {
        static::$downloadCount++;
        return parent::downloadDriveItem($itemId, $exportMimeType, $maximumBytes);
    }
}
