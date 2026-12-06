<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\External;

use DDD\Domain\AI\Entities\Drives\AgentDriveMounts;
use DDD\Domain\AI\Services\Connections\AgentConnectionReach;
use DDD\Tests\CloudDrive\Domain\CloudDrive\External\Support\OmissionNotesAgentStoreService;
use PHPUnit\Framework\TestCase;

/** An own drive connection set "Only for me" that a conversation others read leaves out is named, with what helps */
class ExternalDriveOmissionNotesTest extends TestCase
{
    protected function setUp(): void
    {
        if (!property_exists(AgentDriveMounts::class, 'omissionNotes')) {
            self::markTestSkipped('ddd-agents below 0.21.6 has no omission notes on mounts');
        }
    }

    public function testALeftOutOwnConnectionIsNamedWithWhatHelps(): void
    {
        $agentStoreService = new OmissionNotesAgentStoreService();
        $agentStoreService->leftOutConnectionNames = ['Sales Drive'];
        $agentDriveMounts = new AgentDriveMounts();
        $agentConnectionReach = AgentConnectionReach::inSpace(3);
        $agentConnectionReach->aIConversationId = 99;

        $agentStoreService->addOmissionNotesForTest($agentDriveMounts, $agentConnectionReach);

        self::assertCount(1, $agentDriveMounts->omissionNotes);
        self::assertStringContainsString('"Sales Drive"', $agentDriveMounts->omissionNotes[0]);
        self::assertStringContainsString('"Only for me"', $agentDriveMounts->omissionNotes[0]);
        self::assertStringContainsString('"For the space"', $agentDriveMounts->omissionNotes[0]);
        self::assertStringContainsString('a chat thread others read', $agentDriveMounts->omissionNotes[0]);
    }

    public function testNoConversationNoNote(): void
    {
        $agentStoreService = new OmissionNotesAgentStoreService();
        $agentStoreService->leftOutConnectionNames = ['Sales Drive'];
        $agentDriveMounts = new AgentDriveMounts();

        $agentStoreService->addOmissionNotesForTest($agentDriveMounts, AgentConnectionReach::inSpace(3));

        self::assertSame([], $agentDriveMounts->omissionNotes);
    }
}
