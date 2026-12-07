<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\DriveNodesService;

/**
 * The shared-space store of the tests as the target of new folders: no name is taken yet, the nodes come from the given
 * drive nodes service.
 */
class FolderTargetAgentDriveStoreService extends SharedSpaceMountingAgentDriveStoreService
{
    public function __construct(protected DriveNodesService $folderDriveNodesService)
    {
        parent::__construct();
    }

    public function findTargetChild(DriveSpace $targetSpace, DriveNode $targetFolderNode, string $name): ?DriveNode
    {
        return null;
    }

    protected function getDriveNodesService(): DriveNodesService
    {
        return $this->folderDriveNodesService;
    }
}
