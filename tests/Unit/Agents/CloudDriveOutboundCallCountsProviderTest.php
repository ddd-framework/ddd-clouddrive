<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents;

use DDD\Domain\CloudDrive\Entities\Contexts\DriveCallContext;
use DDD\Domain\CloudDrive\Services\AI\CallCounts\CloudDriveOutboundCallCountsProviderService;
use DDD\Domain\CloudDrive\Services\DriveCallContextsService;
use DDD\Modules\CloudDrive\CloudDriveModule;
use DDD\Infrastructure\Services\DDDService;
use DDD\Tests\CloudDrive\Unit\Agents\Support\AgentStepFakeDrive;
use PHPUnit\Framework\TestCase;

/**
 * The drive's calls for the turn's `turnEnd` event (ddd-agents with AgentOutboundCallCountsProvider): the client's counts by route, sent and answered
 * by the read memo, under the service name `clouddrive`
 */
class CloudDriveOutboundCallCountsProviderTest extends TestCase
{
    protected ?AgentStepFakeDrive $agentStepFakeDrive = null;

    protected function setUp(): void
    {
        parent::setUp();
        if (!interface_exists(CloudDriveModule::AGENT_OUTBOUND_CALL_COUNTS_PROVIDER_CLASS)) {
            self::markTestSkipped('needs ddd-agents with AgentOutboundCallCountsProvider');
        }
        $this->agentStepFakeDrive = new AgentStepFakeDrive();
        $this->agentStepFakeDrive->install();
    }

    protected function tearDown(): void
    {
        $this->agentStepFakeDrive?->uninstall();
        parent::tearDown();
    }

    public function testTheTurnSeesTheDrivesCallsAndMemoHitsByRoute(): void
    {
        $cloudDriveOutboundCallCountsProviderService = new CloudDriveOutboundCallCountsProviderService();
        $countsBefore = $cloudDriveOutboundCallCountsProviderService->findOutboundCallCountsOfProcess();
        $driveCallContext = new DriveCallContext();
        $driveCallContext->principalKey = 'account:3';
        /** @var DriveCallContextsService $driveCallContextsService */
        $driveCallContextsService = DDDService::instance()->getService(DriveCallContextsService::class);
        for ($readNumber = 0; $readNumber < 3; $readNumber++) {
            $driveCallContextsService->runWithContext($driveCallContext, fn() => AgentStepFakeDrive::getDriveServiceClient()->requestJson('GET', '/spaces/70'));
        }
        $turnCounts = $cloudDriveOutboundCallCountsProviderService->findOutboundCallCountsOfProcess()->buildDifferenceSince($countsBefore);
        $spaceReadCount = $turnCounts->findByServiceAndRoute(CloudDriveOutboundCallCountsProviderService::SERVICE_NAME, 'GET /spaces/{id}');
        self::assertSame(1, $spaceReadCount?->callCount);
        self::assertSame(2, $spaceReadCount?->memoHitCount);
        self::assertSame(['calls' => 1, 'memoHits' => 2, 'routes' => ['GET /spaces/{id}' => 1]], $turnCounts->toEventPayload()['clouddrive']);
    }
}
