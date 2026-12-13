<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Integration\Agents\Support;

use DDD\Domain\AI\Entities\Files\AgentFileSinkContext;
use DDD\Domain\CloudDrive\Entities\Contexts\DriveCallContext;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\AI\FileSink\CloudDriveAgentFileSinkService;

/** The agent file sink on the test's own drive and as the test's agent account (no agent space or account rows) */
class OwnDriveAgentFileSinkService extends CloudDriveAgentFileSinkService
{
    public function __construct(protected DriveSpace $ownDriveSpace, protected DriveCallContext $agentDriveCallContext)
    {
    }

    public function findDriveSpaceOfContext(AgentFileSinkContext $agentFileSinkContext): ?DriveSpace
    {
        return $this->ownDriveSpace;
    }

    public function findScratchDriveSpaceOfContext(AgentFileSinkContext $agentFileSinkContext): ?DriveSpace
    {
        return null;
    }

    public function buildOperatorContext(AgentFileSinkContext $agentFileSinkContext): DriveCallContext
    {
        return $this->agentDriveCallContext;
    }
}
