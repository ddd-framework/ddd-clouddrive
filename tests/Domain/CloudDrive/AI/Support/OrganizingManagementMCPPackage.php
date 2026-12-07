<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support;

use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Services\Drives\AgentDriveStoresService;
use DDD\Domain\CloudDrive\Entities\AI\Mounts\DriveMountedNode;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveStoreService;
use DDD\Infrastructure\Exceptions\NotFoundException;

/**
 * The drive management tools of the tests over one mounted space: a path or reference names one of the given nodes
 * (`nodesByArgument`, several spellings of one node allowed), no drive service resolves it; the mount is the call's
 * mounted space.
 */
class OrganizingManagementMCPPackage extends NodeChangesRecordingManagementMCPPackage
{
    /** @var array<string, DriveNode> The node every argument names */
    public array $nodesByArgument = [];

    protected function requireNodeOfArgument(
        AgentDriveStoresService $agentDriveStoresService,
        CloudDriveAgentDriveStoreService $cloudDriveAgentDriveStoreService,
        AgentToolCallProvenance $callProvenance,
        string $argument
    ): DriveMountedNode {
        $driveNode = $this->nodesByArgument[$argument] ?? throw new NotFoundException(sprintf('"%s" does not exist in the drive.', $argument));
        $driveMountedNode = new DriveMountedNode();
        foreach ($agentDriveStoresService->findMountsOfCall($callProvenance)->getElements() as $mountOfCall) {
            if (!$mountOfCall->isOwnDrive) {
                $driveMountedNode->agentDriveMount = $mountOfCall;
                break;
            }
        }
        $driveMountedNode->driveNode = $driveNode;
        return $driveMountedNode;
    }
}
