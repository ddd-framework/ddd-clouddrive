<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support;

use DDD\Domain\AI\Entities\AgentSpaces\AgentSpace;
use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Drives\AgentDriveMount;
use DDD\Domain\AI\Entities\Drives\AgentDriveMounts;
use DDD\Domain\CloudDrive\Entities\AI\Mounts\DriveSpaceMount;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveStoreService;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveAgentStoreService;

/**
 * A host's drive store that mounts one further drive for the call (the caller's personal drive, read-only) through the
 * seam `addSpaceMountsOfCall()`, built like every space mount by `buildSpaceMountOfCall()`. No drive service: the own
 * drive is a fixed space, no external drive mounts.
 */
class FurtherSpaceMountingAgentDriveStoreService extends CloudDriveAgentDriveStoreService
{
    public function __construct(public DriveSpace $ownDriveSpace, public DriveSpaceMount $furtherDriveSpaceMount)
    {
    }

    protected function addSpaceMountsOfCall(AgentToolCallProvenance $callProvenance, AgentSpace $agentSpace, AgentDriveMounts $agentDriveMounts): void
    {
        $ownDriveMount = $this->buildMount($this->ownDriveSpace, '', AgentDriveMount::MODE_READ_WRITE, null);
        $ownDriveMount->isOwnDrive = true;
        $agentDriveMounts->add($ownDriveMount);
        $furtherDriveMount = $this->buildSpaceMountOfCall($callProvenance, $this->furtherDriveSpaceMount, null);
        $agentDriveMounts->add($furtherDriveMount);
    }

    protected function getExternalDriveAgentStoreService(): ExternalDriveAgentStoreService
    {
        return new class extends ExternalDriveAgentStoreService {
            public function __construct()
            {
            }

            public function buildMountsOfCall(AgentToolCallProvenance $callProvenance): AgentDriveMounts
            {
                return new AgentDriveMounts();
            }
        };
    }
}
