<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Integration\Agents\Support;

use DDD\Domain\AI\Entities\Files\AgentFileSinkContext;
use DDD\Domain\CloudDrive\Entities\Contexts\DriveCallContext;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\AI\FileSink\CloudDriveAgentFileSinkService;

/** The agent file sink on the test's own drive as the test's agent account, with the sink's own scratch drive lookup */
class ScratchLookupAgentFileSinkService extends CloudDriveAgentFileSinkService
{
    public function __construct(protected DriveSpace $ownDriveSpace, protected DriveCallContext $agentDriveCallContext)
    {
    }

    public function findDriveSpaceOfContext(AgentFileSinkContext $agentFileSinkContext): ?DriveSpace
    {
        return $this->ownDriveSpace;
    }

    public function buildOperatorContext(AgentFileSinkContext $agentFileSinkContext): DriveCallContext
    {
        return $this->agentDriveCallContext;
    }
}
