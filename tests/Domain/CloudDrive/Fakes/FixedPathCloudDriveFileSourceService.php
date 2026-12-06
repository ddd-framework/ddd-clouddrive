<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\Fakes;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\DriveNodesService;
use DDD\Domain\CloudDrive\Services\Files\CloudDriveFileSourceService;
use DDD\Domain\Common\Entities\Files\Sources\FileFacts;

/** The drive file source with the node's name as its path (no service call), its facts builder open to tests */
class FixedPathCloudDriveFileSourceService extends CloudDriveFileSourceService
{
    public function buildFileFactsOfNode(DriveNode $driveNode, DriveSpace $driveSpace): FileFacts
    {
        return $this->buildFileFacts($driveNode, $driveSpace);
    }

    protected function getDriveNodesService(): DriveNodesService
    {
        return new FixedPathDriveNodesService();
    }
}
