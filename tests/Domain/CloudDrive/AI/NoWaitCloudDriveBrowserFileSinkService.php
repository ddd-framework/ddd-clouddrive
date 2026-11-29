<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\AI;

use DDD\Domain\CloudDrive\Services\AI\Browser\CloudDriveBrowserFileSinkService;

/** The browser sink of the send tests: a part is sent again at once, the pauses are recorded */
class NoWaitCloudDriveBrowserFileSinkService extends CloudDriveBrowserFileSinkService
{
    /** @var int[] */
    public array $waitedSeconds = [];

    protected function waitBeforePartRetry(int $delaySeconds): void
    {
        $this->waitedSeconds[] = $delaySeconds;
    }
}
