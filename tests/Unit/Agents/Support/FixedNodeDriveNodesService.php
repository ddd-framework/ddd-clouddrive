<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents\Support;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\DriveNodesService;

/** Nodes without a service: every path resolves to the one node given, and the lookups are counted */
class FixedNodeDriveNodesService extends DriveNodesService
{
    public int $pathLookupCount = 0;

    public function __construct(public ?DriveNode $driveNode)
    {
    }

    public function findNodeByPath(DriveSpace $driveSpace, string $path): ?DriveNode
    {
        $this->pathLookupCount++;
        return $this->driveNode;
    }
}
