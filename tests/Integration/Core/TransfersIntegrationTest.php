<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Integration\Core;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodes;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\Transfers\DriveSpaceTransferResult;
use DDD\Domain\CloudDrive\Entities\Transfers\DriveTransferLostLink;
use DDD\Domain\CloudDrive\Entities\Transfers\DriveTransferLostLinks;
use DDD\Domain\CloudDrive\Entities\Transfers\DriveTransferredNodes;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveWorkingCopyFile;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceNotFoundException;
use DDD\Domain\CloudDrive\Services\DriveSpaceTransferListener;

/**
 * Transfers against the real server: H1 with the host's lost links, H2 → listeners → H4 in one call, H3 and a repeated
 * H4, 404 for a caller without a grant on the target.
 */
class TransfersIntegrationTest extends DriveCoreIntegrationTestCase
{
    /** @var string[] */
    protected array $listenerCalls = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->listenerCalls = [];
        $listenerCalls = &$this->listenerCalls;
        static::getDriveSpaceTransfersService()->setListeners([new class ($listenerCalls) implements DriveSpaceTransferListener {
            public function __construct(protected array &$listenerCalls)
            {
            }

            public function findLinksLostOnTransfer(DriveNodes $driveNodes, DriveSpace $targetDriveSpace): DriveTransferLostLinks
            {
                $driveTransferLostLinks = new DriveTransferLostLinks();
                $driveTransferLostLink = new DriveTransferLostLink();
                $driveTransferLostLink->driveNodeId = (int)$driveNodes->first()->id;
                $driveTransferLostLink->linkKind = 'post';
                $driveTransferLostLink->linkKey = 'post:1';
                $driveTransferLostLinks->add($driveTransferLostLink);
                return $driveTransferLostLinks;
            }

            public function onNodesTransferred(DriveNodes $driveNodes, DriveSpace $sourceDriveSpace, DriveSpace $targetDriveSpace, DriveTransferredNodes $driveTransferredNodes): void
            {
                $this->listenerCalls[] = sprintf('%d->%d:%d', $sourceDriveSpace->id, $targetDriveSpace->id, $driveTransferredNodes->count());
            }
        }]);
    }

    protected function tearDown(): void
    {
        static::getDriveSpaceTransfersService()->setListeners([]);
        parent::tearDown();
    }

    public function testAPreviewCountsTheFilesAndCarriesTheLostLinks(): void
    {
        [$sourceDriveSpace, $targetDriveSpace, $driveNodes] = $this->createSourceWithOneFile();
        $driveSpaceTransferPreview = $this->asWriterOf($sourceDriveSpace, fn() => static::getDriveSpaceTransfersService()->previewTransfer($driveNodes, $targetDriveSpace, null), otherDriveSpace: $targetDriveSpace);
        $this->assertSame(1, $driveSpaceTransferPreview->fileCount);
        $this->assertTrue($driveSpaceTransferPreview->isTransferable);
        $this->assertSame(1, $driveSpaceTransferPreview->lostLinks->count());
        $this->assertSame([], $this->listenerCalls);
    }

    public function testATransferIsRelinkedAndFinalizedAndCanBeFinalizedAgain(): void
    {
        [$sourceDriveSpace, $targetDriveSpace, $driveNodes] = $this->createSourceWithOneFile();
        $this->asWriterOf($sourceDriveSpace, function () use ($sourceDriveSpace, $targetDriveSpace, $driveNodes): void {
            $driveSpaceTransfersService = static::getDriveSpaceTransfersService();
            $driveSpaceTransferResult = $driveSpaceTransfersService->transferNodes($driveNodes, $targetDriveSpace, null);
            $this->assertSame(DriveSpaceTransferResult::STATE_FINALIZED, $driveSpaceTransferResult->state, (string)$driveSpaceTransferResult->failureReason);
            $this->assertSame(1, $driveSpaceTransferResult->transferredNodes->count());
            $this->assertSame([sprintf('%d->%d:1', $sourceDriveSpace->id, $targetDriveSpace->id)], $this->listenerCalls);

            $driveTransferId = (int)$driveSpaceTransferResult->driveTransferId;
            $this->assertSame(DriveSpaceTransferResult::STATE_FINALIZED, $driveSpaceTransfersService->findTransfer($driveTransferId)?->state);
            $this->assertSame(DriveSpaceTransferResult::STATE_FINALIZED, $driveSpaceTransfersService->finalizeTransfer($driveTransferId)->state, 'H4 is repeatable.');

            $driveWorkingCopiesService = static::getDriveWorkingCopiesService();
            $this->assertNotNull($driveWorkingCopiesService->buildBaseMap($driveWorkingCopiesService->findOrCreateWorkingCopy($targetDriveSpace, 'check'))->findByPath('moved.txt'));
            $this->assertNull($driveWorkingCopiesService->buildBaseMap($driveWorkingCopiesService->findOrCreateWorkingCopy($sourceDriveSpace, 'check'))->findByPath('moved.txt'));
        }, otherDriveSpace: $targetDriveSpace);
    }

    public function testACallerWithoutAGrantOnTheTargetGets404(): void
    {
        [$sourceDriveSpace, $targetDriveSpace, $driveNodes] = $this->createSourceWithOneFile();
        $this->asWriterOf($sourceDriveSpace, function () use ($targetDriveSpace, $driveNodes): void {
            try {
                static::getDriveSpaceTransfersService()->transferNodes($driveNodes, $targetDriveSpace, null);
                $this->fail('H2 without a grant on the target must answer 404.');
            } catch (DriveServiceNotFoundException $exception) {
                $this->assertSame(404, $exception->serviceStatus);
            }
            $this->assertNull(static::getDriveSpaceTransfersService()->findTransfer(PHP_INT_MAX >> 16));
        });
        $this->assertSame([], $this->listenerCalls);
    }

    /** @return array{0: DriveSpace, 1: DriveSpace, 2: DriveNodes} */
    protected function createSourceWithOneFile(): array
    {
        $sourceDriveSpace = $this->createSpace('source');
        $targetDriveSpace = $this->createSpace('target');
        $committedFile = $this->findCommittedFile($this->writeFiles($sourceDriveSpace, ['moved.txt' => static::uniqueContent('moved')]), 'moved.txt');
        return [$sourceDriveSpace, $targetDriveSpace, static::buildNodesOfFiles($sourceDriveSpace, $committedFile)];
    }

    public static function buildNodesOfFiles(DriveSpace $driveSpace, DriveWorkingCopyFile ...$driveWorkingCopyFiles): DriveNodes
    {
        $driveNodes = new DriveNodes();
        foreach ($driveWorkingCopyFiles as $driveWorkingCopyFile) {
            $driveNode = new DriveNode();
            $driveNode->id = (int)$driveWorkingCopyFile->driveNodeId;
            $driveNode->driveSpaceId = (int)$driveSpace->id;
            $driveNode->name = basename($driveWorkingCopyFile->path);
            $driveNodes->add($driveNode);
        }
        return $driveNodes;
    }
}
