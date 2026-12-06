<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support;

use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Drives\AgentDriveMount;
use DDD\Domain\AI\Entities\Drives\AgentDriveMounts;

/** A host's drive store that mounts one further drive for the call (the caller's personal drive) beside the package's */
class PersonalDriveMountingAgentDriveStoreService extends FixedMountsAgentDriveStoreService
{
    public function __construct(AgentDriveMounts $fixedMounts, public AgentDriveMount $personalDriveMount)
    {
        parent::__construct($fixedMounts);
    }

    public function findMountsOfCall(AgentToolCallProvenance $callProvenance): AgentDriveMounts
    {
        $agentDriveMounts = parent::findMountsOfCall($callProvenance);
        $agentDriveMounts->add($this->personalDriveMount);
        return $agentDriveMounts;
    }
}
