<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support;

use DDD\Domain\AI\Entities\AgentSpaces\AgentSpace;
use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Drives\AgentDriveMount;
use DDD\Domain\AI\Entities\Drives\AgentDriveMounts;
use DDD\Domain\AI\Entities\Drives\AgentDrivePath;
use DDD\Domain\CloudDrive\Entities\AI\Mounts\DriveSpaceMount;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveStoreService;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveAgentStoreService;

/**
 * A host's drive store that keeps one further drive (the caller's personal drive) readable only by reference, through
 * the seam `findMountsOfReference()`: in a shared agent space an unscoped search must not reach into it. Built like
 * every space mount by `buildSpaceMountOfCall()`. No drive service: the own drive is a fixed space, no external drive
 * mounts.
 */
class ReferenceOnlyMountingAgentDriveStoreService extends CloudDriveAgentDriveStoreService
{
    public function __construct(public DriveSpace $ownDriveSpace, public DriveSpaceMount $furtherDriveSpaceMount)
    {
    }

    protected function addSpaceMountsOfCall(AgentToolCallProvenance $callProvenance, AgentSpace $agentSpace, AgentDriveMounts $agentDriveMounts): void
    {
        $ownDriveMount = $this->buildMount($this->ownDriveSpace, '', AgentDriveMount::MODE_READ_WRITE, null);
        $ownDriveMount->isOwnDrive = true;
        $agentDriveMounts->add($ownDriveMount);
    }

    protected function findMountsOfReference(AgentToolCallProvenance $callProvenance, AgentDrivePath $agentDrivePath): AgentDriveMounts
    {
        $agentDriveMounts = parent::findMountsOfReference($callProvenance, $agentDrivePath);
        if ($agentDrivePath->reference !== null) {
            $furtherDriveMount = $this->buildSpaceMountOfCall($callProvenance, $this->furtherDriveSpaceMount, null);
            $agentDriveMounts->add($furtherDriveMount);
        }
        return $agentDriveMounts;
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
