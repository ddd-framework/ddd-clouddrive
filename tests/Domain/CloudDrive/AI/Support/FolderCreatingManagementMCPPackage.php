<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support;

use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Services\Drives\AgentDriveStoresService;
use DDD\Domain\CloudDrive\Entities\AI\Mounts\DriveMountedNode;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveStoreService;

/**
 * The drive management tools of the tests over one mounted space: every path names its root folder (no drive service
 * resolves it), the mount is the call's mounted space.
 */
class FolderCreatingManagementMCPPackage extends NodeChangesRecordingManagementMCPPackage
{
    protected function requireNodeOfArgument(
        AgentDriveStoresService $agentDriveStoresService,
        CloudDriveAgentDriveStoreService $cloudDriveAgentDriveStoreService,
        AgentToolCallProvenance $callProvenance,
        string $argument
    ): DriveMountedNode {
        $agentDriveMount = null;
        foreach ($agentDriveStoresService->findMountsOfCall($callProvenance)->getElements() as $mountOfCall) {
            if (!$mountOfCall->isOwnDrive) {
                $agentDriveMount = $mountOfCall;
                break;
            }
        }
        $rootFolderNode = DriveNode::newInstance();
        $rootFolderNode->id = 1;
        $rootFolderNode->driveSpaceId = (int)$agentDriveMount->spaceKey;
        $rootFolderNode->parentNodeId = null;
        $rootFolderNode->nodeType = DriveNode::NODE_TYPE_FOLDER;
        $rootFolderNode->name = '';
        $driveMountedNode = new DriveMountedNode();
        $driveMountedNode->agentDriveMount = $agentDriveMount;
        $driveMountedNode->driveNode = $rootFolderNode;
        return $driveMountedNode;
    }
}
