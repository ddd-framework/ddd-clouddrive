<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeDetails;
use DDD\Domain\CloudDrive\Services\DriveNodesService;

/**
 * The drive nodes of the tests: one trashed node (and further ones), answered without a drive service; a restore is recorded and gives the
 * node back.
 */
class TrashedNodesDriveNodesService extends DriveNodesService
{
    /** @var int[] The ids of the nodes restored, in order */
    public array $restoredNodeIds = [];

    /** @var DriveNode[] Further trashed nodes answered beside the first */
    public array $furtherTrashedDriveNodes = [];

    public function __construct(public DriveNode $trashedDriveNode)
    {
    }

    public function findNodeDetails(int $driveNodeId): ?DriveNodeDetails
    {
        foreach ([$this->trashedDriveNode, ...$this->furtherTrashedDriveNodes] as $trashedDriveNode) {
            if ($driveNodeId === (int)$trashedDriveNode->id) {
                $driveNodeDetails = new DriveNodeDetails();
                $driveNodeDetails->driveNode = $trashedDriveNode;
                return $driveNodeDetails;
            }
        }
        return null;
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
