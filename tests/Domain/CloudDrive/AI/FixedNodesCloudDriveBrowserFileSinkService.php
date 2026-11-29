<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\AI;

use DDD\Domain\AI\Entities\Browser\Files\BrowserFileSinkContext;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\AI\Browser\CloudDriveBrowserFileSinkService;

/**
 * The browser file sink over a fixed own drive: nodes by path and the blob of each node's write head, without a
 * database; counts the path lookups
 */
class FixedNodesCloudDriveBrowserFileSinkService extends CloudDriveBrowserFileSinkService
{
    public ?DriveSpace $fixedDriveSpace = null;

    /** @var DriveNode[] by drive path */
    public array $nodesByPath = [];

    /** @var DriveBlob[] by node id */
    public array $blobsByNodeId = [];

    /** @var string[] the paths looked up, in order */
    public array $lookedUpPaths = [];

    public function findDriveSpaceOfContext(BrowserFileSinkContext $browserFileSinkContext): ?DriveSpace
    {
        return $this->fixedDriveSpace;
    }

    public function findNodeOfPath(DriveSpace $driveSpace, string $drivePath): ?DriveNode
    {
        $this->lookedUpPaths[] = $drivePath;
        return $this->nodesByPath[$drivePath] ?? null;
    }

    public function findLatestBlobOfNode(DriveNode $driveNode): ?DriveBlob
    {
        return $this->blobsByNodeId[(int)$driveNode->id] ?? null;
    }
}
