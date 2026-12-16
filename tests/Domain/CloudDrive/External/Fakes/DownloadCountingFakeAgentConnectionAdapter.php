<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\External\Fakes;

use DDD\Domain\AI\Entities\Connections\Adapters\AgentConnectionDriveDownload;
use DDD\Domain\AI\Services\Connections\Adapters\Fake\FakeAgentConnectionAdapter;
use RuntimeException;

/**
 * The fake provider that counts its downloads of bytes (a byte fetch, not a metadata read); static, since the adapter
 * is copied per connection ({@see FakeAgentConnectionAdapter::forConnection()})
 */
class DownloadCountingFakeAgentConnectionAdapter extends FakeAgentConnectionAdapter
{
    public static int $downloadCount = 0;

    /** @var string|null the next download fails with this message (a provider that does not answer), then works again */
    public static ?string $nextDownloadFailure = null;

    public function downloadDriveItem(string $itemId, ?string $exportMimeType, int $maximumBytes): AgentConnectionDriveDownload
    {
        static::$downloadCount++;
        if (static::$nextDownloadFailure !== null) {
            $failure = static::$nextDownloadFailure;
            static::$nextDownloadFailure = null;
            throw new RuntimeException($failure);
        }
        return parent::downloadDriveItem($itemId, $exportMimeType, $maximumBytes);
    }
}
