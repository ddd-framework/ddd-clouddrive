<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents\Support;

use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveFileFinderService;
use DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveStoreService;

/** The agent's finder over spaces that exist by their id, with plain files ({@see PlainFilesCloudDriveAgentDriveStoreService}), no rerank setting */
class PlainSpacesCloudDriveAgentDriveFileFinderService extends CloudDriveAgentDriveFileFinderService
{
    public function __construct()
    {
    }

    protected function requireSpace(int $driveSpaceId): DriveSpace
    {
        $driveSpace = new DriveSpace();
        $driveSpace->id = $driveSpaceId;
        return $driveSpace;
    }

    protected function getCloudDriveAgentDriveStoreService(): CloudDriveAgentDriveStoreService
    {
        return new PlainFilesCloudDriveAgentDriveStoreService();
    }

    protected function getMinRerankScore(): float
    {
        return 0.3;
    }
}
