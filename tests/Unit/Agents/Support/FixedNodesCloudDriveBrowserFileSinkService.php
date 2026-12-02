<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents\Support;

use DDD\Domain\AI\Entities\Browser\Files\BrowserFileSinkContext;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\AI\Browser\CloudDriveBrowserFileSinkService;

/** The sink on fixed nodes and blob facts instead of the service (C6 and D5 stand-ins); no context switch */
class FixedNodesCloudDriveBrowserFileSinkService extends CloudDriveBrowserFileSinkService
{
    public ?DriveSpace $fixedDriveSpace = null;

    /** @var DriveNode[] by path */
    public array $nodesByPath = [];

    /** @var DriveBlob[] by node id */
    public array $blobsByNodeId = [];

    /** @var string[] */
    public array $lookedUpPaths = [];

    public function findDriveSpaceOfContext(BrowserFileSinkContext $browserFileSinkContext): ?DriveSpace
    {
        return $this->fixedDriveSpace;
    }

    public function runInSinkContext(BrowserFileSinkContext $browserFileSinkContext, callable $callback, mixed ...$arguments): mixed
    {
        return $callback(...$arguments);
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
