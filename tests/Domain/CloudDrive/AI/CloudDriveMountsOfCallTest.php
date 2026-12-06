<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\AI;

use DDD\Domain\AI\Entities\AgentSpaces\AgentSpace;
use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Conversations\AIConversation;
use DDD\Domain\AI\Entities\Conversations\Messages\RunSettings;
use DDD\Domain\AI\Entities\Drives\AgentDriveMount;
use DDD\Domain\AI\Entities\Drives\AgentDriveMounts;
use DDD\Domain\CloudDrive\Entities\AI\Mounts\DriveSpaceMount;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support\ExternalMountsOnlyAgentDriveStoreService;
use PHPUnit\Framework\TestCase;

/** The mounts of a call: external drives without an agent space, and the further mounts an eval case keeps writable */
class CloudDriveMountsOfCallTest extends TestCase
{
    public function testAConversationWithoutAgentSpaceStillMountsTheExternalDrives(): void
    {
        $externalMount = new AgentDriveMount();
        $externalMount->mountName = 'Sales';
        $externalMount->spaceKey = 'external/12';
        $externalMounts = new AgentDriveMounts();
        $externalMounts->add($externalMount);
        $agentDriveStoreService = new ExternalMountsOnlyAgentDriveStoreService($externalMounts);

        $agentDriveMounts = $agentDriveStoreService->findMountsOfCall(AgentToolCallProvenance::forEvalHarness(null));

        self::assertSame(['external/12'], array_map(static fn(AgentDriveMount $mount): string => (string)$mount->spaceKey, array_values($agentDriveMounts->getElements())));
        self::assertSame(0, $agentDriveStoreService->spaceMountCalls, 'no own drive without an agent space');
    }

    public function testAnEvalCaseKeepsTheMountsItNamesWritable(): void
    {
        $agentDriveStoreService = new ExternalMountsOnlyAgentDriveStoreService(new AgentDriveMounts());
        $provenance = AgentToolCallProvenance::forEvalHarness(AgentSpace::newInstance(), $this->buildConversation('eval-copy-r1-abc', ['campaign-*']), 'eval-copy-r1-abc');

        self::assertTrue($agentDriveStoreService->isMountWritableInEvalCaseForTest($provenance, $this->buildDriveSpaceMount('campaign-42', 'campaign:42')));
        self::assertTrue($agentDriveStoreService->isMountWritableInEvalCaseForTest($provenance, $this->buildDriveSpaceMount('Kampagne', 'campaign-42')));
        self::assertFalse($agentDriveStoreService->isMountWritableInEvalCaseForTest($provenance, $this->buildDriveSpaceMount('library', 'world:7')));

        $caseWithoutKey = AgentToolCallProvenance::forEvalHarness(AgentSpace::newInstance(), $this->buildConversation('eval-copy-r1-abc', []), 'eval-copy-r1-abc');
        self::assertFalse($agentDriveStoreService->isMountWritableInEvalCaseForTest($caseWithoutKey, $this->buildDriveSpaceMount('campaign-42', 'campaign:42')));
    }

    /** @param string[] $patterns */
    protected function buildConversation(string $workspaceKey, array $patterns): AIConversation
    {
        $conversation = AIConversation::newInstance();
        $conversation->runSettings = RunSettings::newInstance();
        $conversation->runSettings->workspaceKey = $workspaceKey;
        $conversation->runSettings->writableMountNamePatterns = $patterns;
        return $conversation;
    }

    protected function buildDriveSpaceMount(string $mountName, string $spaceKey): DriveSpaceMount
    {
        $driveSpace = DriveSpace::newInstance();
        $driveSpace->spaceKey = $spaceKey;
        $driveSpaceMount = new DriveSpaceMount();
        $driveSpaceMount->driveSpace = $driveSpace;
        $driveSpaceMount->mountName = $mountName;
        return $driveSpaceMount;
    }
}
