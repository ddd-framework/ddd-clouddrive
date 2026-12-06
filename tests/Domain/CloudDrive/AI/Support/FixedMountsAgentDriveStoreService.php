<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support;

use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Drives\AgentDriveFile;
use DDD\Domain\AI\Entities\Drives\AgentDriveMounts;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeDetails;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveStoreService;
use DDD\Domain\CloudDrive\Services\DriveNodesService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\Fakes\FixedPathDriveNodesService;

/**
 * The drive store with fixed mounts of the call and fixed nodes (by id for references, by space and path for paths),
 * no drive service and no host links. A host's store that mounts further drives overrides {@see findMountsOfCall()}.
 */
class FixedMountsAgentDriveStoreService extends CloudDriveAgentDriveStoreService
{
    /** @var array<int, DriveNode> The nodes a reference finds, by node id */
    public array $driveNodesById = [];

    /** @var array<string, DriveNode> The nodes a path finds, by "<spaceId>:<path>" */
    public array $driveNodesBySpaceAndPath = [];

    public function __construct(public AgentDriveMounts $fixedMounts)
    {
    }

    public function findMountsOfCall(AgentToolCallProvenance $callProvenance): AgentDriveMounts
    {
        $agentDriveMounts = new AgentDriveMounts();
        foreach ($this->fixedMounts->getElements() as $agentDriveMount) {
            $agentDriveMounts->add($agentDriveMount);
        }
        return $agentDriveMounts;
    }

    protected function applyOpenLink(AgentDriveFile $agentDriveFile, DriveNode $driveNode): void
    {
    }

    protected function getDriveNodesService(): DriveNodesService
    {
        $fixedMountsStore = $this;
        return new class ($fixedMountsStore) extends FixedPathDriveNodesService {
            public function __construct(protected FixedMountsAgentDriveStoreService $fixedMountsStore)
            {
            }

            public function findNodeDetails(int $driveNodeId): ?DriveNodeDetails
            {
                $driveNode = $this->fixedMountsStore->driveNodesById[$driveNodeId] ?? null;
                if ($driveNode === null) {
                    return null;
                }
                $driveNodeDetails = new DriveNodeDetails();
                $driveNodeDetails->driveNode = $driveNode;
                return $driveNodeDetails;
            }

            public function findNodeByPath(DriveSpace $driveSpace, string $path): ?DriveNode
            {
                return $this->fixedMountsStore->driveNodesBySpaceAndPath[$driveSpace->id . ':' . $path] ?? null;
            }
        };
    }
}
