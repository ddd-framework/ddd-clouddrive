<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents\Support;

use DDD\Domain\CloudDrive\Services\AI\FileSink\CloudDriveAgentFileSinkService;
use DDD\Domain\CloudDrive\Services\DriveNodesService;

/** The sink's free-name step against {@see FolderLookupDriveNodesService} */
class FolderLookupAgentFileSinkService extends CloudDriveAgentFileSinkService
{
    public function __construct(public FolderLookupDriveNodesService $folderLookupDriveNodesService)
    {
    }

    protected function getDriveNodesService(): DriveNodesService
    {
        return $this->folderLookupDriveNodesService;
    }
}
