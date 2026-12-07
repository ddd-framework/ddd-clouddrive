<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support;

use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Drives\AgentDriveMount;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Presentation\Mcp\Client\CloudDrive\CloudDriveManagementMCPPackage;

/** The drive management tools of the tests: the file changes of a call are recorded here, not in ddd-agents' store */
class NodeChangesRecordingManagementMCPPackage extends CloudDriveManagementMCPPackage
{
    /** @var string[] `<change type> <path>` of every recorded change */
    public array $recordedNodeChanges = [];

    protected function recordNodeChange(
        AgentToolCallProvenance $callProvenance,
        AgentDriveMount $agentDriveMount,
        DriveNode $driveNode,
        string $changeType,
        ?string $path = null,
        ?string $previousPath = null
    ): void {
        $this->recordedNodeChanges[] = $changeType . ' ' . $path;
    }
}
