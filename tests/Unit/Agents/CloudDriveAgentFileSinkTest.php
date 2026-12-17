<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents;

use DDD\Domain\AI\Entities\Files\AgentFileSinkContext;
use DDD\Domain\AI\Entities\Files\AgentFileToStore;
use DDD\Domain\AI\Entities\Files\AgentStoredFile;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Services\AI\FileSink\CloudDriveAgentFileSinkService;
use DDD\Modules\CloudDrive\CloudDriveModule;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItem;
use DDD\Domain\CloudDrive\Entities\Versions\DriveNodeWriteAnswer;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Infrastructure\Exceptions\ServiceUnavailableException;
use DDD\Tests\CloudDrive\Unit\Agents\Support\FixedNodeDriveNodesService;
use DDD\Tests\CloudDrive\Unit\Agents\Support\FolderLookupAgentFileSinkService;
use DDD\Tests\CloudDrive\Unit\Agents\Support\FolderLookupDriveNodesService;
use DDD\Tests\CloudDrive\Unit\Agents\Support\PendingWriteAgentFileSinkService;
use DDD\Tests\CloudDrive\Unit\Agents\Support\ScanPollingAgentFileSinkService;
use DDD\Tests\CloudDrive\Unit\Agents\Support\SlotLimitedAgentFileSinkService;
use DDD\Tests\CloudDrive\Unit\Feed\Fakes\InMemoryLockCache;
use PHPUnit\Framework\TestCase;

/**
 * The drive's sink of files the agent's tools make (the image tools): only plain visible folders (never `.agent/`, no
 * `..`), names made safe, the state of a written file read from its blob, a call without an agent space refused before
 * any drive call; the sink registers only beside ddd-agents' port.
 */
class CloudDriveAgentFileSinkTest extends TestCase
{
    protected function setUp(): void
    {
        if (!interface_exists(CloudDriveModule::AGENT_FILE_SINK_CLASS)) {
            self::markTestSkipped('needs a ddd-agents release with the AgentFileSink port');
        }
    }

    public function testTheSinkRegistersOnlyBesideThePort(): void
    {
        $namespacesRequiringClasses = CloudDriveModule::getNamespacesRequiringClasses();
        $this->assertSame(CloudDriveModule::AGENT_FILE_SINK_CLASS, $namespacesRequiringClasses['DDD\\Domain\\CloudDrive\\Services\\AI\\FileSink\\'] ?? null);
        $this->assertTrue(interface_exists(CloudDriveModule::AGENT_FILE_SINK_CLASS));
    }

    public function testAWaveOfStoresSharesTheHostsWriteSlots(): void
    {
        $inMemoryLockCache = new InMemoryLockCache();
        $sink = new SlotLimitedAgentFileSinkService($inMemoryLockCache);
        $firstSlot = $sink->acquireWriteSlot();
        $secondSlot = $sink->acquireWriteSlot();
        $this->assertNotNull($firstSlot);
        $this->assertNotNull($secondSlot);
        $this->assertNotSame($firstSlot->lockKey, $secondSlot->lockKey);
        $this->assertCount(2, $inMemoryLockCache->lockTokensByKey);

        // a third store waits up to writeSlotWaitSeconds, then writes without a slot (the client waits for a busy drive)
        $this->assertNull($sink->acquireWriteSlot());
        $this->assertNotEmpty($sink->writeSlotPauses);
        $this->assertSame(1000, array_sum($sink->writeSlotPauses), 'the wait ends at writeSlotWaitSeconds');

        $sink->releaseWriteSlot($firstSlot);
        $this->assertCount(1, $inMemoryLockCache->lockTokensByKey);
        $thirdSlot = $sink->acquireWriteSlot();
        $this->assertSame($firstSlot->lockKey, $thirdSlot?->lockKey, 'a released slot is taken again');
        $sink->releaseWriteSlot(null);
    }

    public function testAStoreNeverWaitsForTheScanEvenWhenTheToolAsksForAWait(): void
    {
        $sink = new PendingWriteAgentFileSinkService();
        $agentFileToStore = new AgentFileToStore();
        $agentFileToStore->bytes = 'png bytes';
        $agentFileToStore->contentType = 'image/png';
        $agentFileToStore->folderPath = 'AI images';
        $agentFileToStore->fileName = 'a.png';
        $agentFileToStore->scanWaitSeconds = 30;
        $agentFileSinkContext = new AgentFileSinkContext();
        $agentFileSinkContext->agentSpaceId = 13;

        $agentStoredFile = $sink->storeFile($agentFileToStore, $agentFileSinkContext);

        $this->assertSame(AgentStoredFile::STATE_SCAN_PENDING, $agentStoredFile->state, 'the file is in its scan when the store returns');
        $this->assertSame('drive/12', $agentStoredFile->reference);
        $this->assertSame([], $sink->scanPauses, 'no wait for the scan');
        $this->assertCount(1, $sink->writtenFiles);
        $this->assertSame(0, $sink->writtenFiles[0]->scanWaitSeconds, 'the write asks the drive for no wait either');
    }

    /** The helper a subclass may still call (the sink itself no longer waits) */
    public function testTheScanIsWaitedForOutsideTheWriteSlotThroughABusyDrive(): void
    {
        $writtenNode = new DriveNode();
        $writtenNode->latestVersionId = 7;
        $writtenNode->driveSpaceId = 3;
        $pending = new DriveBlob();
        $pending->state = DriveBlob::STATE_PENDING;
        $released = new DriveBlob();
        $released->state = DriveBlob::STATE_RELEASED;
        $exceptionDetails = null;
        $sink = new ScanPollingAgentFileSinkService($fixedNodeDriveNodesService = new FixedNodeDriveNodesService($writtenNode));
        $sink->scriptedBlobReads = [$pending, new ServiceUnavailableException('busy', $exceptionDetails, null, 1), $released];
        $writtenFile = AgentStoredFile::refused('', AgentStoredFile::STATE_SCAN_PENDING);
        $writtenFile->path = 'AI images/a.png';
        $writtenFile->reference = 'drive/12';
        $writtenFile->contentType = 'image/png';
        $writtenFile->sizeBytes = 5;

        $scannedFile = $sink->callWaitForScanOfStoredFile(new DriveSpace(), $writtenFile, 30);

        $this->assertSame(AgentStoredFile::STATE_STORED, $scannedFile->state, 'a busy read is read again, not a failure');
        $this->assertSame('drive/12', $scannedFile->reference);
        $this->assertSame('AI images/a.png', $scannedFile->path);
        $this->assertSame([100, 200, 400], $sink->scanPauses, 'the first read after 100 ms, each pause twice the one before');
        $this->assertSame(1, $fixedNodeDriveNodesService->pathLookupCount, 'the node is looked up once');

        // still pending at the end of the wait: the written answer stays
        $sink = new ScanPollingAgentFileSinkService(new FixedNodeDriveNodesService($writtenNode));
        $sink->scriptedBlobReads = [$pending];
        $this->assertSame(AgentStoredFile::STATE_SCAN_PENDING, $sink->callWaitForScanOfStoredFile(new DriveSpace(), $writtenFile, 0)->state);
    }

    public function testTheScanWaitBacksOffToOneSecondAndReadsTheWrittenNodeWithoutALookup(): void
    {
        $writtenNode = new DriveNode();
        $writtenNode->latestVersionId = 7;
        $pending = new DriveBlob();
        $pending->state = DriveBlob::STATE_PENDING;
        $released = new DriveBlob();
        $released->state = DriveBlob::STATE_RELEASED;
        $sink = new ScanPollingAgentFileSinkService($fixedNodeDriveNodesService = new FixedNodeDriveNodesService(null));
        $sink->scriptedBlobReads = [$pending, $pending, $pending, $pending, $pending, $pending, $released];
        $writtenFile = AgentStoredFile::refused('', AgentStoredFile::STATE_SCAN_PENDING);
        $writtenFile->path = 'AI images/a.png';
        $writtenFile->reference = 'drive/12';

        $scannedFile = $sink->callWaitForScanOfStoredFile(new DriveSpace(), $writtenFile, 30, $writtenNode);

        $this->assertSame(AgentStoredFile::STATE_STORED, $scannedFile->state);
        $this->assertSame([100, 200, 400, 800, 1000, 1000, 1000], $sink->scanPauses);
        $this->assertSame(0, $fixedNodeDriveNodesService->pathLookupCount, 'the written node is not looked up by its path');
    }

    public function testTheStateOfAWrittenFileIsReadFromTheWriteAnswerWhenItCanTell(): void
    {
        $sink = new CloudDriveAgentFileSinkService();
        $writtenNode = new DriveNode();
        $writtenNode->id = 12;
        $writtenNode->latestVersionId = 7;
        $driveNodeListItem = new DriveNodeListItem();
        $driveNodeListItem->id = 12;
        $driveNodeListItem->sizeBytes = 5;
        $driveNodeWriteAnswer = new DriveNodeWriteAnswer();
        $driveNodeWriteAnswer->driveNode = $writtenNode;
        $driveNodeWriteAnswer->item = $driveNodeListItem;

        $expectedStates = [
            DriveBlob::SCAN_STATUS_CLEAN => AgentStoredFile::STATE_STORED,
            DriveBlob::SCAN_STATUS_PENDING => AgentStoredFile::STATE_SCAN_PENDING,
            DriveBlob::SCAN_STATUS_UPLOADING => AgentStoredFile::STATE_SCAN_PENDING,
            DriveBlob::SCAN_STATUS_INFECTED => AgentStoredFile::STATE_QUARANTINED,
        ];
        foreach ($expectedStates as $scanStatus => $expectedState) {
            $driveNodeListItem->scanStatus = $scanStatus;
            $driveBlob = $sink->buildBlobOfWriteAnswer($driveNodeWriteAnswer);
            $this->assertNotNull($driveBlob, $scanStatus);
            $this->assertSame($expectedState, $sink->buildStateOfBlob($driveBlob)->state, $scanStatus);
            $this->assertSame(5, $driveBlob->sizeBytes);
        }

        // the reason of a blocked or failed file is the blob's: read separately
        foreach ([DriveBlob::SCAN_STATUS_BLOCKED, DriveBlob::SCAN_STATUS_FAILED, null] as $scanStatus) {
            $driveNodeListItem->scanStatus = $scanStatus;
            $this->assertNull($sink->buildBlobOfWriteAnswer($driveNodeWriteAnswer));
        }
        // a newer version beside a current one: the item shows the current one
        $driveNodeListItem->scanStatus = DriveBlob::SCAN_STATUS_CLEAN;
        $writtenNode->currentVersionId = 6;
        $this->assertNull($sink->buildBlobOfWriteAnswer($driveNodeWriteAnswer));
        $writtenNode->currentVersionId = 7;
        $this->assertNotNull($sink->buildBlobOfWriteAnswer($driveNodeWriteAnswer));
        // no item (an older service) or another node's
        $driveNodeListItem->id = 13;
        $this->assertNull($sink->buildBlobOfWriteAnswer($driveNodeWriteAnswer));
        $driveNodeWriteAnswer->item = null;
        $this->assertNull($sink->buildBlobOfWriteAnswer($driveNodeWriteAnswer));
    }

    public function testTheFolderOfAWaveIsLookedUpOnceAndAgainWhenItIsGone(): void
    {
        $folderLookupDriveNodesService = new FolderLookupDriveNodesService();
        $folderLookupDriveNodesService->folderNodeIdsByPath = ['AI images' => 40];
        $sink = new FolderLookupAgentFileSinkService($folderLookupDriveNodesService);
        $driveSpace = new DriveSpace();
        $driveSpace->id = 3;

        $this->assertSame('a.png', $sink->findFreeNameInFolder($driveSpace, 'AI images', 'a.png'));
        $this->assertSame('b.png', $sink->findFreeNameInFolder($driveSpace, 'AI images', 'b.png'));
        $this->assertSame(['AI images'], $folderLookupDriveNodesService->lookedUpPaths, 'the second file takes the kept folder');
        $this->assertSame([40, 40], $folderLookupDriveNodesService->freeNameFolderNodeIds);

        // the folder was trashed and made again: the kept id answers 404, the path is looked up again
        $folderLookupDriveNodesService->goneFolderNodeIds = [40];
        $folderLookupDriveNodesService->folderNodeIdsByPath = ['AI images' => 41];
        $this->assertSame('c.png', $sink->findFreeNameInFolder($driveSpace, 'AI images', 'c.png'));
        $this->assertSame(['AI images', 'AI images'], $folderLookupDriveNodesService->lookedUpPaths);
        $this->assertSame(41, $sink->findMemoizedFolderNodeId($driveSpace, 'AI images'));

        // a folder that does not exist yet: the name as it is, nothing kept (the complete creates the folder)
        $this->assertSame('d.png', $sink->findFreeNameInFolder($driveSpace, 'New folder', 'd.png'));
        $this->assertNull($sink->findMemoizedFolderNodeId($driveSpace, 'New folder'));

        // a scope switch or a new job forgets the folders
        $sink->reset();
        $this->assertNull($sink->findMemoizedFolderNodeId($driveSpace, 'AI images'));
    }

    public function testWithoutALimitOrALockCacheAStoreTakesNoSlot(): void
    {
        $inMemoryLockCache = new InMemoryLockCache();
        $this->assertNull((new SlotLimitedAgentFileSinkService($inMemoryLockCache, 0))->acquireWriteSlot());
        $inMemoryLockCache->isLockCapable = false;
        $this->assertNull((new SlotLimitedAgentFileSinkService($inMemoryLockCache))->acquireWriteSlot());
        $this->assertSame([], $inMemoryLockCache->lockTokensByKey);
        $this->assertSame(CloudDriveAgentFileSinkService::DEFAULT_MAX_CONCURRENT_WRITES, (new SlotLimitedAgentFileSinkService($inMemoryLockCache, null))->getMaxConcurrentWrites());
        $this->assertLessThan(14 - 3, CloudDriveAgentFileSinkService::DEFAULT_MAX_CONCURRENT_WRITES, 'below the background slots of one drive pod');
    }

    public function testOnlyPlainVisibleFoldersAreAccepted(): void
    {
        $sink = new CloudDriveAgentFileSinkService();
        $this->assertTrue($sink->isSafeFolder('AI images'));
        $this->assertTrue($sink->isSafeFolder('Generated-pictures'));
        $this->assertTrue($sink->isSafeFolder('Kampagnen/2026 Frühling'));
        $this->assertFalse($sink->isSafeFolder('.agent/images'));
        $this->assertFalse($sink->isSafeFolder('AI images/../work'));
        $this->assertFalse($sink->isSafeFolder('a//b'));
        $this->assertFalse($sink->isSafeFolder(''));
    }

    public function testNamesAreMadeSafe(): void
    {
        $sink = new CloudDriveAgentFileSinkService();
        $this->assertSame('2026-12-12 Radler im Regen.png', $sink->buildSafeFileName('2026-12-12 Radler im Regen.png'));
        $this->assertSame('evil-name.png', $sink->buildSafeFileName('..evil/name.png'));
        $this->assertSame('file', $sink->buildSafeFileName('...'));
    }

    public function testTheStateOfAWrittenFileComesFromItsBlob(): void
    {
        $sink = new CloudDriveAgentFileSinkService();
        $this->assertSame(AgentStoredFile::STATE_STORED, $sink->buildStateOfBlob(null)->state);
        $released = new DriveBlob();
        $released->state = DriveBlob::STATE_RELEASED;
        $this->assertSame(AgentStoredFile::STATE_STORED, $sink->buildStateOfBlob($released)->state);
        $pending = new DriveBlob();
        $pending->state = DriveBlob::STATE_PENDING;
        $this->assertSame(AgentStoredFile::STATE_SCAN_PENDING, $sink->buildStateOfBlob($pending)->state);
        $failed = new DriveBlob();
        $failed->state = DriveBlob::STATE_FAILED;
        $this->assertSame(AgentStoredFile::STATE_REFUSED, $sink->buildStateOfBlob($failed)->state);
    }

    public function testACallWithoutAnAgentSpaceIsRefusedBeforeAnyDriveCall(): void
    {
        $agentFileToStore = new AgentFileToStore();
        $agentFileToStore->bytes = 'x';
        $agentFileToStore->folderPath = 'AI images';
        $agentFileToStore->fileName = 'a.png';
        $agentStoredFile = (new CloudDriveAgentFileSinkService())->storeFile($agentFileToStore, new AgentFileSinkContext());
        $this->assertSame(AgentStoredFile::STATE_REFUSED, $agentStoredFile->state);
        $this->assertStringContainsString('no agent space', (string)$agentStoredFile->reason);
    }

    public function testAHiddenFolderIsRefused(): void
    {
        $agentFileToStore = new AgentFileToStore();
        $agentFileToStore->bytes = 'x';
        $agentFileToStore->folderPath = '.agent';
        $agentFileToStore->fileName = 'a.png';
        $agentFileSinkContext = new AgentFileSinkContext();
        $agentFileSinkContext->agentSpaceId = 7;
        $this->assertStringContainsString('no plain visible folder', (string)(new CloudDriveAgentFileSinkService())->storeFile($agentFileToStore, $agentFileSinkContext)->reason);
    }
}
