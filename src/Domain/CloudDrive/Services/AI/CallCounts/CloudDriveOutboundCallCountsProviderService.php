<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\AI\CallCounts;

use DDD\Domain\AI\Entities\Conversations\OutboundCalls\AgentOutboundCallCount;
use DDD\Domain\AI\Entities\Conversations\OutboundCalls\AgentOutboundCallCounts;
use DDD\Domain\AI\Services\Conversations\OutboundCalls\AgentOutboundCallCountsProvider;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceClient;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;

/**
 * The drive's calls of this process for the agent's turns (ddd-agents' outbound call counts port, 2.19.0+): the client's
 * counts by route ({@see DriveServiceClient::findCallCountsOfProcess()}), the attempts sent and the reads its memo
 * answered. A turn's `turnEnd` event carries the difference as `outboundCalls.clouddrive`.
 */
class CloudDriveOutboundCallCountsProviderService extends Service implements AgentOutboundCallCountsProvider
{
    public const string SERVICE_NAME = 'clouddrive';

    public function findOutboundCallCountsOfProcess(): AgentOutboundCallCounts
    {
        $agentOutboundCallCounts = new AgentOutboundCallCounts();
        foreach ($this->getDriveServiceClient()->findCallCountsOfProcess()->getElements() as $driveRouteCallCount) {
            $agentOutboundCallCount = AgentOutboundCallCount::create(static::SERVICE_NAME, $driveRouteCallCount->routeTemplate, $driveRouteCallCount->sentCount, $driveRouteCallCount->memoHitCount);
            $agentOutboundCallCounts->add($agentOutboundCallCount);
        }
        return $agentOutboundCallCounts;
    }

    protected function getDriveServiceClient(): DriveServiceClient
    {
        /** @var DriveServiceClient $driveServiceClient */
        $driveServiceClient = DDDService::instance()->getService(DriveServiceClient::class);
        return $driveServiceClient;
    }
}
