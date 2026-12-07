<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support;

use DDD\Domain\AI\Entities\AgentSpaces\AgentSpace;
use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Drives\AgentDriveMounts;
use DDD\Domain\CloudDrive\Entities\AI\Mounts\DriveSpaceMount;

/**
 * A host's drive store of the tests that mounts one further space for every call with an agent space (the space of
 * {@see NamedSpaceOpeningAgentDriveStoreService::$namedDriveSpace}, under the mode `grantedMode`), built like every
 * space mount by `buildSpaceMountOfCall()`. No own drive, no drive service.
 */
class SharedSpaceMountingAgentDriveStoreService extends NamedSpaceOpeningAgentDriveStoreService
{
    public string $mountName = 'record-77';

    protected function addSpaceMountsOfCall(AgentToolCallProvenance $callProvenance, AgentSpace $agentSpace, AgentDriveMounts $agentDriveMounts): void
    {
        $this->spaceMountCalls++;
        $this->getDriveCallContextsService()->setCurrentAudience($this->agentAudience);
        $driveSpaceMount = new DriveSpaceMount();
        $driveSpaceMount->driveSpace = $this->namedDriveSpace;
        $driveSpaceMount->mountName = $this->mountName;
        $driveSpaceMount->mode = $this->grantedMode;
        $driveSpaceMount->audienceDescription = $this->namedDriveSpace->isShared() ? 'partner users of the record' : null;
        $sharedSpaceMount = $this->buildSpaceMountOfCall($callProvenance, $driveSpaceMount, null);
        $agentDriveMounts->add($sharedSpaceMount);
    }
}
