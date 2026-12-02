<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Integration\Agents\Support;

use DDD\Domain\AI\Entities\AgentSpaces\AgentSpace;
use DDD\Domain\AI\Entities\Drives\AgentDriveMount;
use DDD\Domain\CloudDrive\Entities\AI\Mounts\DriveSpaceMount;
use DDD\Domain\CloudDrive\Entities\AI\Mounts\DriveSpaceMounts;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\AI\DriveSpaceMountResolverService;

/** The package's resolver plus one writable team space, as a host mounts a space its operator may write */
class TestMountResolverService extends DriveSpaceMountResolverService
{
    public ?DriveSpace $teamSpace = null;

    public function findMountsOfAgentSpace(AgentSpace $agentSpace): DriveSpaceMounts
    {
        $driveSpaceMounts = parent::findMountsOfAgentSpace($agentSpace);
        if ($this->teamSpace !== null) {
            $teamMount = new DriveSpaceMount();
            $teamMount->driveSpace = $this->teamSpace;
            $teamMount->mountName = 'team';
            $teamMount->mode = AgentDriveMount::MODE_READ_WRITE;
            $driveSpaceMounts->add($teamMount);
        }
        return $driveSpaceMounts;
    }
}
