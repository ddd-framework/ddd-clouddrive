<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents;

use DDD\Domain\CloudDrive\Entities\Contexts\DriveCallContext;
use DDD\Domain\CloudDrive\Services\AI\ReadCaches\CloudDriveProcessReadCachesInvalidatorService;
use DDD\Domain\CloudDrive\Services\DriveCallContextsService;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceResponse;
use DDD\Infrastructure\Services\DDDService;
use DDD\Modules\CloudDrive\CloudDriveModule;
use DDD\Tests\CloudDrive\Unit\Agents\Support\AgentStepFakeDrive;
use PHPUnit\Framework\TestCase;

/**
 * A parallel tool call ran in a child process and renamed a file there: the turn worker's read memo still holds the old
 * node until ddd-agents (2.19.0+) tells the drive that the forked tool calls joined (or a step starts); then the next
 * read is sent again and sees the child's write
 */
class CloudDriveProcessReadCachesInvalidatorTest extends TestCase
{
    protected ?AgentStepFakeDrive $agentStepFakeDrive = null;

    protected function setUp(): void
    {
        parent::setUp();
        if (!interface_exists(CloudDriveModule::AGENT_PROCESS_READ_CACHES_INVALIDATOR_CLASS)) {
            self::markTestSkipped('needs ddd-agents 2.19.0 (AgentProcessReadCachesInvalidator)');
        }
        $this->agentStepFakeDrive = new AgentStepFakeDrive();
        $this->agentStepFakeDrive->install();
        AgentStepFakeDrive::getDriveServiceClient()->resetStateForScopeChange();
    }

    protected function tearDown(): void
    {
        $this->agentStepFakeDrive?->uninstall();
        parent::tearDown();
    }

    public function testAWriteOfAForkedChildIsReadFreshAfterTheJoin(): void
    {
        self::assertSame('notes.txt', $this->readNodeName(703));
        // the child process renames the file: a write the turn worker's client never saw
        $this->agentStepFakeDrive->nodesById[703]['name'] = 'renamed.txt';
        self::assertSame('notes.txt', $this->readNodeName(703), 'without the hook the memo answers the old name');
        (new CloudDriveProcessReadCachesInvalidatorService())->forgetProcessReadCaches('forkedToolCallsJoined');
        self::assertSame('renamed.txt', $this->readNodeName(703));
        self::assertSame(2, $this->agentStepFakeDrive->countRoutes()['GET /nodes/{id}'] ?? 0);
    }

    protected function readNodeName(int $driveNodeId): string
    {
        $driveCallContext = new DriveCallContext();
        $driveCallContext->principalKey = 'account:3';
        /** @var DriveCallContextsService $driveCallContextsService */
        $driveCallContextsService = DDDService::instance()->getService(DriveCallContextsService::class);
        /** @var DriveServiceResponse $driveServiceResponse */
        $driveServiceResponse = $driveCallContextsService->runWithContext($driveCallContext, fn() => AgentStepFakeDrive::getDriveServiceClient()->requestJson('GET', '/nodes/' . $driveNodeId));
        return (string)$driveServiceResponse->get('driveNode')->name;
    }
}
