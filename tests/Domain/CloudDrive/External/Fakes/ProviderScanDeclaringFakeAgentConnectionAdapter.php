<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\External\Fakes;

use DDD\Domain\AI\Services\Connections\Adapters\Fake\FakeAgentConnectionAdapter;
use DDD\Domain\CloudDrive\Entities\External\DriveProviderMalwareScan;
use DDD\Domain\CloudDrive\Services\AI\External\DriveProviderMalwareScanDeclaringAdapterInterface;

/**
 * The fake provider of the tests declaring a malware check of its own, as a provider adapter would (static: the
 * adapter is copied per connection)
 */
class ProviderScanDeclaringFakeAgentConnectionAdapter extends FakeAgentConnectionAdapter implements DriveProviderMalwareScanDeclaringAdapterInterface
{
    public static int $declaredMaxFileBytes = 104857600;

    public static bool $isDownloadedWithoutAbuseAcknowledgement = true;

    public function findProviderMalwareScan(): ?DriveProviderMalwareScan
    {
        return DriveProviderMalwareScan::create(static::$declaredMaxFileBytes, static::$isDownloadedWithoutAbuseAcknowledgement);
    }
}
