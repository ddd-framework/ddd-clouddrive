<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Integration\Agents;

use DDD\Domain\AI\Entities\Files\AgentFileSinkContext;
use DDD\Domain\AI\Entities\Files\AgentFileToStore;
use DDD\Domain\CloudDrive\Entities\Remote\DriveRouteCallCount;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\DriveNodesService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Tests\CloudDrive\Integration\Agents\Support\AgentDriveServerTestCase;
use DDD\Tests\CloudDrive\Integration\Agents\Support\ScratchLookupAgentFileSinkService;

/**
 * A wave of pictures into one folder of the own drive: the first file looks the folder and the eval scratch drive up,
 * every further one costs seven calls (free name, reserve, bytes, complete, tags, working copy, pull mark): no folder
 * lookup, no scratch lookup, no blob read (the state comes from the metadata answer). Before: ten per file.
 */
class AgentFileSinkCallsIntegrationTest extends AgentDriveServerTestCase
{
    public function testTheFilesOfAWaveAfterTheFirstCostSevenCallsEach(): void
    {
        $ownDriveSpace = $this->asSystem(fn(): ?DriveSpace => static::getMountResolver()->findOrCreateOwnDriveSpace($this->agentSpace));
        $workspaceKey = 'space-' . (int)$this->agentSpace->id;
        $this->asAgent(fn() => static::getDriveWorkingCopiesService()->findOrCreateWorkingCopy($ownDriveSpace, $workspaceKey));
        $sink = new ScratchLookupAgentFileSinkService($ownDriveSpace, $this->buildAgentContext());
        $agentFileSinkContext = new AgentFileSinkContext();
        $agentFileSinkContext->agentSpaceId = (int)$this->agentSpace->id;
        $agentFileSinkContext->accountId = $this->accountId;
        $agentFileSinkContext->workspaceKey = $workspaceKey;

        $callCountsPerFile = [];
        for ($fileNumber = 1; $fileNumber <= 3; $fileNumber++) {
            $agentFileToStore = new AgentFileToStore();
            $agentFileToStore->bytes = 'picture ' . $fileNumber;
            $agentFileToStore->contentType = 'text/plain';
            $agentFileToStore->folderPath = 'AI images';
            $agentFileToStore->fileName = 'picture.txt';
            $agentFileToStore->tags = ['ai-image'];
            $agentFileToStore->description = 'a lion cub';
            $agentFileToStore->comment = 'AI image (generate) · Prompt: ' . str_repeat('word ', 300);
            $agentFileToStore->scanWaitSeconds = 30;
            $sentBefore = $this->countSentCalls();
            $agentStoredFile = $sink->storeFile($agentFileToStore, $agentFileSinkContext);
            $callCountsPerFile[] = $this->countSentCalls() - $sentBefore;
            self::assertTrue($agentStoredFile->isWritten(), (string)$agentStoredFile->reason);
            self::assertSame($fileNumber === 1 ? 'AI images/picture.txt' : 'AI images/picture (' . $fileNumber . ').txt', $agentStoredFile->path);
        }

        self::assertSame([8, 7, 7], $callCountsPerFile, 'the first file looks the folder and the scratch drive up, the next ones do not');
        $writtenNode = $this->asAgent(fn() => static::getNodesService()->findNodeByPath($ownDriveSpace, 'AI images/picture (3).txt'));
        self::assertSame('a lion cub', $writtenNode?->description);
        $driveFileVersions = $this->asAgent(fn() => static::getServiceCalls()->findVersionStates([(int)$writtenNode->latestVersionId], (int)$ownDriveSpace->id));
        self::assertGreaterThan(1000, mb_strlen((string)($driveFileVersions[(int)$writtenNode->latestVersionId]->driveFileVersion->comment ?? '')), 'the provenance is kept whole as the version comment');
    }

    public static function getNodesService(): DriveNodesService
    {
        /** @var DriveNodesService $driveNodesService */
        $driveNodesService = DDDService::instance()->getService(DriveNodesService::class);
        return $driveNodesService;
    }

    protected function countSentCalls(): int
    {
        $sentCallCount = 0;
        foreach (static::getDriveServiceClient()->findCallCountsOfProcess()->getElements() as $driveRouteCallCount) {
            /** @var DriveRouteCallCount $driveRouteCallCount */
            $sentCallCount += $driveRouteCallCount->sentCount;
        }
        return $sentCallCount;
    }
}
