<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents\Support;

use DDD\Domain\AI\Entities\Drives\AgentDriveFindResult;
use DDD\Domain\AI\Entities\Drives\AgentDriveMount;
use DDD\Tests\CloudDrive\Unit\Agents\Fixtures\TotalHitCountAgentDriveFindResult;

/** The plain finder whose results carry the total fields of ddd-agents 3.3.0 ({@see TotalHitCountAgentDriveFindResult}) */
class TotalHitCountCloudDriveAgentDriveFileFinderService extends PlainSpacesCloudDriveAgentDriveFileFinderService
{
    protected function buildEmptyFindResult(AgentDriveMount $agentDriveMount): AgentDriveFindResult
    {
        $agentDriveFindResult = new TotalHitCountAgentDriveFindResult();
        $agentDriveFindResult->agentDriveMount = $agentDriveMount;
        $agentDriveFindResult->placeLine = static::buildPlaceLineOfMount($agentDriveMount);
        return $agentDriveFindResult;
    }
}
