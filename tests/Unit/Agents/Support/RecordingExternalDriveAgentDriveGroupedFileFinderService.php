<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents\Support;

use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveAgentStoreService;
use DDD\Domain\CloudDrive\Services\AI\External\GroupedFinders\ExternalDriveAgentDriveGroupedFileFinderService;

/** The grouped finder of the tests over a recording external store */
class RecordingExternalDriveAgentDriveGroupedFileFinderService extends ExternalDriveAgentDriveGroupedFileFinderService
{
    public function __construct(public RecordingExternalDriveAgentStoreService $recordingExternalDriveAgentStoreService)
    {
    }

    protected function getExternalDriveAgentStoreService(): ExternalDriveAgentStoreService
    {
        return $this->recordingExternalDriveAgentStoreService;
    }
}
