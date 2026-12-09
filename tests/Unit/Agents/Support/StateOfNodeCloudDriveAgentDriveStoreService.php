<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents\Support;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveStoreService;

/**
 * The agent drive store with its state rule open to a test; `hasStateConstants` false plays a ddd-agents before 0.40.0
 */
class StateOfNodeCloudDriveAgentDriveStoreService extends CloudDriveAgentDriveStoreService
{
    public static bool $hasStateConstants = true;

    public function findStateOfNode(DriveNode $driveNode): ?string
    {
        return $this->findAgentDriveFileStateOfNode($driveNode);
    }

    /** @param DriveNode[] $driveNodes */
    public function prefetchStatesOfPage(int $driveSpaceId, array $driveNodes): void
    {
        $this->prefetchScanStatusesOfNewestVersions($driveSpaceId, $driveNodes);
    }

    protected static function hasAgentDriveFileStateConstants(): bool
    {
        return static::$hasStateConstants && parent::hasAgentDriveFileStateConstants();
    }
}
