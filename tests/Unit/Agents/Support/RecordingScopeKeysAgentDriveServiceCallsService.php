<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents\Support;

use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\AI\AgentDriveServiceCallsService;

/** K1 without the drive service: records the space key and scope keys a space is ensured with */
class RecordingScopeKeysAgentDriveServiceCallsService extends AgentDriveServiceCallsService
{
    /** @var array<string, string[]> space key => the scope keys it was ensured with */
    public array $scopeKeysBySpaceKey = [];

    public function findOrCreateSpaceByKey(string $spaceKey, DriveSpace $driveSpace, array $scopeKeys, string $systemJob = self::SYSTEM_JOB_AGENT_DRIVE): DriveSpace
    {
        $this->scopeKeysBySpaceKey[$spaceKey] = $scopeKeys;
        $driveSpace->id = 4;
        return $driveSpace;
    }
}
