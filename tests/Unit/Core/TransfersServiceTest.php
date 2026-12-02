<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Core;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodes;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\Transfers\DriveSpaceTransferResult;
use DDD\Domain\CloudDrive\Entities\Transfers\DriveTransferLostLink;
use DDD\Domain\CloudDrive\Entities\Transfers\DriveTransferLostLinks;
use DDD\Domain\CloudDrive\Entities\Transfers\DriveTransferredNodes;
use DDD\Domain\CloudDrive\Services\DriveSpaceTransferListener;
use DDD\Domain\CloudDrive\Services\DriveSpaceTransfersService;
use DDD\DDDBundle;
use DDD\Domain\CloudDrive\Services\Outbox\DriveHostTransactionsService;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Services\DDDService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\External\Fakes\PassThroughHostTransactionsService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\External\Fakes\RecordingTransferListener;
use ReflectionProperty;
use RuntimeException;

/**
 * The transfer client without a server: H1 with the host's lost links, H2 PREPARED → listeners → H4, H2 QUEUED
 * answered as it is, nodes of two spaces refused before a call.
 */
class TransfersServiceTest extends DriveClientServicesTestCase
{
    /** @var string[] */
    protected array $listenerCalls = [];

    protected PassThroughHostTransactionsService $hostTransactionsService;

    /** @var object[] */
    protected array $containerInstancesBefore = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->hostTransactionsService = new PassThroughHostTransactionsService();
        $container = (new ReflectionProperty(DDDBundle::class, 'defaultContainer'))->getValue();
        $testInstancesProperty = new ReflectionProperty($container, 'testInstances');
        $this->containerInstancesBefore = $testInstancesProperty->getValue($container);
        $testInstancesProperty->setValue($container, [
            DriveHostTransactionsService::class => $this->hostTransactionsService,
            DDDService::instance()->getContainerServiceClassNameForClass(DriveHostTransactionsService::class) ?? DriveHostTransactionsService::class => $this->hostTransactionsService,
        ] + $this->containerInstancesBefore);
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
                $this->listenerCalls[] = 'findLinksLostOnTransfer';
                return $driveTransferLostLinks;
            }

            public function onNodesTransferred(DriveNodes $driveNodes, DriveSpace $sourceDriveSpace, DriveSpace $targetDriveSpace, DriveTransferredNodes $driveTransferredNodes): void
            {
                $this->listenerCalls[] = sprintf('onNodesTransferred:%d->%d:%d', $sourceDriveSpace->id, $targetDriveSpace->id, $driveTransferredNodes->count());
            }
        }]);
    }

    protected function tearDown(): void
    {
        $container = (new ReflectionProperty(DDDBundle::class, 'defaultContainer'))->getValue();
        (new ReflectionProperty($container, 'testInstances'))->setValue($container, $this->containerInstancesBefore);
        static::getDriveSpaceTransfersService()->setListeners([]);
        parent::tearDown();
    }

    public function testThePreviewCarriesTheLostLinksOfTheHost(): void
    {
        $this->queueJson('{"preview":{"sourceDriveSpaceId":5,"targetDriveSpaceId":6,"fileCount":1,"isTransferable":true}}');
        $driveSpaceTransferPreview = $this->asSystem(fn() => static::getDriveSpaceTransfersService()->previewTransfer($this->buildNodes(5, 101), $this->buildSpace(6), null));
        $this->assertSame('/api/drive/spaces/5/nodes/transfer/preview', $this->findRequestPath(0));
        $this->assertSame(['driveNodeIds' => [101], 'targetDriveSpaceId' => 6], $this->findRequestBody(0));
        $this->assertTrue($driveSpaceTransferPreview->isTransferable);
        $this->assertSame(1, $driveSpaceTransferPreview->lostLinks->count());
        $this->assertSame(['findLinksLostOnTransfer'], $this->listenerCalls);
    }

    public function testAPreparedTransferIsRelinkedAndFinalized(): void
    {
        $this->queueJson(
            '{"result":{"driveTransferId":12,"state":"PREPARED","processedCount":1,"fileCount":1,"transferredNodes":{"elements":[{"sourceDriveNodeId":101,"targetDriveNodeId":201}]},"skipped":{"elements":[]}}}',
            '{"driveSpace":{"id":5,"spaceKey":"source","audience":"INTERNAL"}}',
            '{"result":{"driveTransferId":12,"state":"FINALIZED","processedCount":1,"fileCount":1,"transferredNodes":{"elements":[]},"skipped":{"elements":[]}}}'
        );
        $driveSpaceTransferResult = $this->asSystem(fn() => static::getDriveSpaceTransfersService()->transferNodes($this->buildNodes(5, 101), $this->buildSpace(6), $this->buildFolder(6, 600)));
        $this->assertSame('/api/drive/spaces/5/nodes/transfer', $this->findRequestPath(0));
        $this->assertSame(['driveNodeIds' => [101], 'targetDriveSpaceId' => 6, 'targetFolderNodeId' => 600], $this->findRequestBody(0));
        $this->assertSame('/api/drive/transfers/12/finalize', $this->findRequestPath(2));
        $this->assertArrayHasKey('x-drive-operation-key', $this->requests[2]['headers']);
        $this->assertSame(['onNodesTransferred:5->6:1'], $this->listenerCalls);
        $this->assertSame(DriveSpaceTransferResult::STATE_FINALIZED, $driveSpaceTransferResult->state);
        $this->assertSame(1, $driveSpaceTransferResult->transferredNodes->count(), 'The id mapping of step 1 stays in the answer.');
    }

    public function testAFailingRelinkLeavesTheTransferPreparedAndIsThrown(): void
    {
        $failingListener = new RecordingTransferListener();
        $failingListener->isFailing = true;
        $relinkingListener = new RecordingTransferListener();
        static::getDriveSpaceTransfersService()->setListeners([$relinkingListener, $failingListener]);
        $this->queueJson(
            '{"result":{"driveTransferId":12,"state":"PREPARED","processedCount":1,"fileCount":1,"transferredNodes":{"elements":[{"sourceDriveNodeId":101,"targetDriveNodeId":201}]},"skipped":{"elements":[]}}}',
            '{"driveSpace":{"id":5,"spaceKey":"source","audience":"INTERNAL"}}',
        );
        $thrown = null;
        try {
            $this->asSystem(fn() => static::getDriveSpaceTransfersService()->transferNodes($this->buildNodes(5, 101), $this->buildSpace(6), null));
        } catch (RuntimeException $runtimeException) {
            $thrown = $runtimeException;
        }
        $this->assertNotNull($thrown, 'A failing re-link was passed over (the campaign and challenge links would be lost silently).');
        $this->assertSame('the host could not re-link', $thrown->getMessage());
        $this->assertCount(2, $this->requests, 'no H4: the transfer stays PREPARED');
        $this->assertSame(1, $this->hostTransactionsService->transactionCount, 'the listeners run in one host transaction');
        $this->assertSame(1, $this->hostTransactionsService->rollbackCount, 'the re-links of the other listeners roll back with it');
        $this->assertSame(['5->6 101:201'], $relinkingListener->transferCalls);
    }

    public function testAQueuedTransferIsAnsweredWithoutListenersOrStepTwo(): void
    {
        $this->queueJson('{"result":{"driveTransferId":13,"state":"QUEUED","transferredNodes":{"elements":[]},"skipped":{"elements":[]}}}');
        $driveSpaceTransferResult = $this->asSystem(fn() => static::getDriveSpaceTransfersService()->transferNodes($this->buildNodes(5, 101), $this->buildSpace(6), null));
        $this->assertTrue($driveSpaceTransferResult->isQueued);
        $this->assertSame(13, $driveSpaceTransferResult->driveTransferId);
        $this->assertCount(1, $this->requests);
        $this->assertSame([], $this->listenerCalls);
    }

    public function testNodesOfTwoSpacesAreRefusedBeforeAnyCall(): void
    {
        $driveNodes = $this->buildNodes(5, 101);
        $otherSpaceNode = $this->buildFolder(7, 102);
        $driveNodes->add($otherSpaceNode);
        $this->expectException(BadRequestException::class);
        try {
            static::getDriveSpaceTransfersService()->transferNodes($driveNodes, $this->buildSpace(6), null);
        } finally {
            $this->assertSame([], $this->requests);
        }
    }

    protected function buildNodes(int $driveSpaceId, int $driveNodeId): DriveNodes
    {
        $driveNode = new DriveNode();
        $driveNode->id = $driveNodeId;
        $driveNode->driveSpaceId = $driveSpaceId;
        $driveNode->name = 'file-' . $driveNodeId . '.txt';
        $driveNodes = new DriveNodes();
        $driveNodes->add($driveNode);
        return $driveNodes;
    }

    protected function buildFolder(int $driveSpaceId, int $driveNodeId): DriveNode
    {
        $driveNode = new DriveNode();
        $driveNode->id = $driveNodeId;
        $driveNode->driveSpaceId = $driveSpaceId;
        return $driveNode;
    }

    protected function buildSpace(int $driveSpaceId): DriveSpace
    {
        $driveSpace = new DriveSpace();
        $driveSpace->id = $driveSpaceId;
        return $driveSpace;
    }

    public static function getDriveSpaceTransfersService(): DriveSpaceTransfersService
    {
        /** @var DriveSpaceTransfersService $driveSpaceTransfersService */
        $driveSpaceTransfersService = DDDService::instance()->getService(DriveSpaceTransfersService::class);
        return $driveSpaceTransfersService;
    }
}
