<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support;

use DDD\Domain\AI\Entities\AgentSpaces\AgentSpace;
use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Drives\AgentDriveMounts;
use DDD\Domain\CloudDrive\Entities\AI\Mounts\DriveSpaceMount;
use DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveStoreService;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveAgentStoreService;

/** The drive store with fixed external mounts and no drive service: counts the space mounts it was asked for */
class ExternalMountsOnlyAgentDriveStoreService extends CloudDriveAgentDriveStoreService
{
    public int $spaceMountCalls = 0;

    public function __construct(protected AgentDriveMounts $externalMounts)
    {
    }

    public function isMountWritableInEvalCaseForTest(AgentToolCallProvenance $callProvenance, DriveSpaceMount $driveSpaceMount): bool
    {
        return $this->isMountWritableInEvalCase($callProvenance, $driveSpaceMount);
    }

    protected function addSpaceMountsOfCall(AgentToolCallProvenance $callProvenance, AgentSpace $agentSpace, AgentDriveMounts $agentDriveMounts): void
    {
        $this->spaceMountCalls++;
    }

    protected function getExternalDriveAgentStoreService(): ExternalDriveAgentStoreService
    {
        $externalMounts = $this->externalMounts;
        return new class ($externalMounts) extends ExternalDriveAgentStoreService {
            public function __construct(protected AgentDriveMounts $fixedMounts)
            {
            }

            public function buildMountsOfCall(AgentToolCallProvenance $callProvenance): AgentDriveMounts
            {
                return $this->fixedMounts;
            }
        };
    }
}
