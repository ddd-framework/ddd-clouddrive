<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeDetails;
use DDD\Domain\CloudDrive\Services\DriveNodesService;

/**
 * The drive nodes of the tests: one trashed node, answered without a drive service; a restore is recorded and gives the
 * node back.
 */
class TrashedNodesDriveNodesService extends DriveNodesService
{
    /** @var int[] The ids of the nodes restored, in order */
    public array $restoredNodeIds = [];

    public function __construct(public DriveNode $trashedDriveNode)
    {
    }

    public function findNodeDetails(int $driveNodeId): ?DriveNodeDetails
    {
        if ($driveNodeId !== (int)$this->trashedDriveNode->id) {
            return null;
        }
        $driveNodeDetails = new DriveNodeDetails();
        $driveNodeDetails->driveNode = $this->trashedDriveNode;
        return $driveNodeDetails;
    }

    public function restoreNode(DriveNode $driveNode, ?string $workingCopyKey = null): DriveNode
    {
        $this->restoredNodeIds[] = (int)$driveNode->id;
        return $driveNode;
    }

    public function buildPath(DriveNode $driveNode): string
    {
        return 'Offers/' . $driveNode->name;
    }
}
