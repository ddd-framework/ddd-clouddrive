<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents;

use DDD\Domain\AI\Entities\AgentSpaces\AgentSpace;
use DDD\Domain\AI\Entities\Evals\AgentEvalScope;
use DDD\Domain\AI\Entities\Evals\AgentEvalScratchFiles;
use DDD\Domain\AI\Interfaces\AIConversationProgressReporterInterface;
use DDD\Domain\Common\Entities\Accounts\Account;
use DDD\Domain\CloudDrive\Services\AI\DriveSpaceMountResolverService;
use DDD\Tests\CloudDrive\Unit\Agents\Support\RecordingCloudDriveEvalWorkspaceParticipantService;
use PHPUnit\Framework\TestCase;

/**
 * An eval case's scratch drive is reached through the same grants as the own drive: the agent's file tools call the
 * drive as the conversation's account, which holds no unrestricted rights unless it is an administrator.
 */
class EvalScratchDriveScopeKeysTest extends TestCase
{
    public function testTheScratchDriveGetsTheScopeKeysOfTheAgentSpacesOwnDriveAndOfTheEvalOwner(): void
    {
        $agentSpace = new AgentSpace();
        $agentSpace->id = 3;
        $agentSpace->accountId = 7;
        $ownerAccount = new Account();
        $ownerAccount->id = 9;
        $participantService = new RecordingCloudDriveEvalWorkspaceParticipantService();

        $participantService->prepareWorkspaceOfCase(AgentEvalScope::forAgentSpace($agentSpace, $ownerAccount), 'case-1', new AgentEvalScratchFiles(), $this->createStub(AIConversationProgressReporterInterface::class));

        self::assertSame(['agentDrive:account:7', 'agentDrive:account:9'], $participantService->recordingCallsService->scopeKeysBySpaceKey[DriveSpaceMountResolverService::buildScratchSpaceKey('case-1')]);
    }

    public function testWithoutAnAgentSpaceTheEvalOwnersOwnDriveKeyReachesIt(): void
    {
        $ownerAccount = new Account();
        $ownerAccount->id = 9;
        $participantService = new RecordingCloudDriveEvalWorkspaceParticipantService();

        $participantService->prepareWorkspaceOfCase(AgentEvalScope::forAgentSpace(null, $ownerAccount), 'case-2', new AgentEvalScratchFiles(), $this->createStub(AIConversationProgressReporterInterface::class));

        self::assertSame(['agentDrive:account:9'], $participantService->recordingCallsService->scopeKeysBySpaceKey[DriveSpaceMountResolverService::buildScratchSpaceKey('case-2')]);
    }
}
