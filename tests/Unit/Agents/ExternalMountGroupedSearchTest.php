<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents;

use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Drives\AgentDriveFindRequest;
use DDD\Domain\AI\Entities\Drives\AgentDriveMount;
use DDD\Domain\AI\Entities\Drives\AgentDriveMounts;
use DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveFileFinderService;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveAgentStoreService;
use DDD\Tests\CloudDrive\Unit\Agents\Support\RecordingExternalDriveAgentDriveGroupedFileFinderService;
use DDD\Tests\CloudDrive\Unit\Agents\Support\RecordingExternalDriveAgentStoreService;
use PHPUnit\Framework\TestCase;

/**
 * Beside ddd-agents 2.26+ the external mounts (connected drives) have their own finder: the first pages of the folder
 * roots of one connection go to the store as ONE search, every other page per mount; the finder of our spaces leaves
 * the external mounts to it. A continued page, a folder named with `in` and a mount of ours join no group.
 */
class ExternalMountGroupedSearchTest extends TestCase
{
    protected function setUp(): void
    {
        if (!interface_exists(CloudDriveAgentDriveFileFinderService::AGENT_DRIVE_GROUPED_FILE_FINDER_CLASS)) {
            self::markTestSkipped('ddd-agents without the grouped finder port (before 2.26)');
        }
    }

    public function testTheExternalMountsHaveTheirOwnFinderBesideTheGroupedPort(): void
    {
        $recordingExternalDriveAgentStoreService = new RecordingExternalDriveAgentStoreService();
        $groupedFileFinder = new RecordingExternalDriveAgentDriveGroupedFileFinderService($recordingExternalDriveAgentStoreService);
        $externalMount = $this->buildMount(ExternalDriveAgentStoreService::SPACE_KEY_PREFIX . '11');
        $ourMount = $this->buildMount('7');

        self::assertTrue($groupedFileFinder->searchesMount($externalMount));
        self::assertFalse($groupedFileFinder->searchesMount($ourMount));
        self::assertFalse((new CloudDriveAgentDriveFileFinderService())->searchesMount($externalMount), 'the finder of our spaces leaves them to it');
        self::assertTrue((new CloudDriveAgentDriveFileFinderService())->searchesMount($ourMount));
    }

    public function testTheGroupGoesToTheStoreAsOneSearchAndEveryMountKeepsItsResult(): void
    {
        $recordingExternalDriveAgentStoreService = new RecordingExternalDriveAgentStoreService();
        $groupedFileFinder = new RecordingExternalDriveAgentDriveGroupedFileFinderService($recordingExternalDriveAgentStoreService);
        $agentDriveMounts = new AgentDriveMounts();
        foreach (['11', '12', '13'] as $spaceId) {
            $agentDriveMount = $this->buildMount(ExternalDriveAgentStoreService::SPACE_KEY_PREFIX . $spaceId);
            $agentDriveMounts->add($agentDriveMount);
        }

        $agentDriveFindResults = $groupedFileFinder->findFilesInMounts(AgentToolCallProvenance::forEvalHarness(null), $agentDriveMounts, new AgentDriveFindRequest());

        self::assertSame(['group external/11,external/12,external/13'], $recordingExternalDriveAgentStoreService->recordedCalls);
        self::assertSame(3, $agentDriveFindResults->count());
        self::assertNotNull($agentDriveFindResults->findByMountKey($agentDriveMounts->first()->uniqueKey()), 'each mount keeps its own result');
    }

    public function testAContinuedPageAFolderAndAMountOfOursJoinNoGroup(): void
    {
        $externalDriveAgentStoreService = new ExternalDriveAgentStoreService();
        $externalMount = $this->buildMount(ExternalDriveAgentStoreService::SPACE_KEY_PREFIX . '11');
        $continuedRequest = new AgentDriveFindRequest();
        $continuedRequest->continuation = 'next';
        $folderRequest = new AgentDriveFindRequest();
        $folderRequest->pathInMount = 'Reports';

        self::assertNull($externalDriveAgentStoreService->findFindGroupKeyOfMount(AgentToolCallProvenance::forEvalHarness(null), $externalMount, $continuedRequest), 'a continued page goes per mount');
        self::assertNull($externalDriveAgentStoreService->findFindGroupKeyOfMount(AgentToolCallProvenance::forEvalHarness(null), $externalMount, $folderRequest), 'a folder named with `in` goes per mount');
        self::assertNull($externalDriveAgentStoreService->findFindGroupKeyOfMount(AgentToolCallProvenance::forEvalHarness(null), $this->buildMount('7'), new AgentDriveFindRequest()), 'a mount of ours is no connected drive');
    }

    public function testAContinuedPageOfAnExternalMountGoesToItsOwnSearch(): void
    {
        $recordingExternalDriveAgentStoreService = new RecordingExternalDriveAgentStoreService();
        $groupedFileFinder = new RecordingExternalDriveAgentDriveGroupedFileFinderService($recordingExternalDriveAgentStoreService);

        $groupedFileFinder->findFiles(AgentToolCallProvenance::forEvalHarness(null), $this->buildMount(ExternalDriveAgentStoreService::SPACE_KEY_PREFIX . '12'), new AgentDriveFindRequest());

        self::assertSame(['findFiles external/12'], $recordingExternalDriveAgentStoreService->recordedCalls);
    }

    protected function buildMount(string $spaceKey): AgentDriveMount
    {
        $agentDriveMount = new AgentDriveMount();
        $agentDriveMount->storeName = 'clouddrive';
        $agentDriveMount->spaceKey = $spaceKey;
        $agentDriveMount->mountName = 'place-' . str_replace('/', '-', $spaceKey);
        $agentDriveMount->isConnectedDrive = str_starts_with($spaceKey, ExternalDriveAgentStoreService::SPACE_KEY_PREFIX);
        return $agentDriveMount;
    }
}
