<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents\Support;

use DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveFileFinderService;
use DDD\Domain\CloudDrive\Services\AI\MountSearches\Grouped\CloudDriveAgentDriveGroupedMountSearchLoaderService;

/** The grouped loader with a finder of the test (the drive client is the shared one of the test case) */
class FinderInjectedGroupedMountSearchLoaderService extends CloudDriveAgentDriveGroupedMountSearchLoaderService
{
    public function __construct(public CloudDriveAgentDriveFileFinderService $finder)
    {
    }

    protected function getCloudDriveAgentDriveFileFinderService(): CloudDriveAgentDriveFileFinderService
    {
        return $this->finder;
    }
}
