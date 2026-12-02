<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents\Support;

use DDD\Domain\CloudDrive\Services\AI\Browser\CloudDriveBrowserFileSinkService;

/** The sink without the pause before a repeated part; the pauses it would have made are recorded */
class NoWaitCloudDriveBrowserFileSinkService extends CloudDriveBrowserFileSinkService
{
    /** @var int[] */
    public array $waitedSeconds = [];

    protected function waitBeforePartRetry(int $delaySeconds): void
    {
        $this->waitedSeconds[] = $delaySeconds;
    }
}
