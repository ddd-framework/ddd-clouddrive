<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Feed;

use DDD\DDDBundle;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveContentService;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveSpacesService;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\DriveNodeLifecycleListener;
use DDD\Domain\CloudDrive\Services\DriveNodeLifecycleListenersService;
use DDD\Domain\CloudDrive\Services\Feed\DriveFeedConsumerService;
use DDD\Domain\CloudDrive\Services\Outbox\DriveHostTransactionsService;
use DDD\Domain\CloudDrive\Services\Outbox\DriveOutboxService;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\InternalErrorException;
use DDD\Infrastructure\Services\IssuesLogService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\External\Fakes\InMemoryDriveFeedConsumerService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\External\Fakes\InMemoryDriveOutboxService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\External\Fakes\InMemoryExternalDriveContentService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\External\Fakes\InMemoryExternalDriveSpacesService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\External\Fakes\PassThroughHostTransactionsService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\External\Fakes\RecordingNodeLifecycleListenersService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\External\Fakes\RecordingTransferListener;
use DDD\Tests\CloudDrive\Unit\Core\DriveClientServicesTestCase;
use DDD\Symfony\Commands\CloudDriveClient\DriveFeedResetCursor;
use ReflectionProperty;
use Psr\Log\LogLevel;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\Response\MockResponse;
use RuntimeException;

/**
 * The host's consumer of the change feed (J1): reads after its stored cursor, acts on PURGED (grouped per space),
 * SPACE_ERASED (purge port and the connected drive's mirror) and TRANSFER_PREPARED (the transfer listeners, then the
 * finalize into the outbox), ignores every other type, and stores the cursor in the same host transaction as the
 * effects: a page that failed is read again whole.
 */
class DriveFeedConsumerServiceTest extends DriveClientServicesTestCase
{
    protected InMemoryDriveFeedConsumerService $driveFeedConsumerService;

    protected RecordingNodeLifecycleListenersService $nodeLifecycleListenersService;

    protected RecordingTransferListener $transferListener;

    protected PassThroughHostTransactionsService $hostTransactionsService;

    protected InMemoryDriveOutboxService $driveOutboxService;

    protected InMemoryExternalDriveSpacesService $externalDriveSpacesService;

    protected RecordingIssuesLogService $issuesLogService;

    /** @var object[] */
    protected array $containerInstancesBefore = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->nodeLifecycleListenersService = new RecordingNodeLifecycleListenersService();
        $this->transferListener = new RecordingTransferListener();
        $this->hostTransactionsService = new PassThroughHostTransactionsService();
        $this->driveOutboxService = new InMemoryDriveOutboxService();
        $this->externalDriveSpacesService = new InMemoryExternalDriveSpacesService();
        $this->externalDriveSpacesService->inMemoryExternalDriveContentService = new InMemoryExternalDriveContentService();
        $this->externalDriveSpacesService->addBinding(101, 41, 'root-a');
        $this->issuesLogService = new RecordingIssuesLogService();
        $this->driveFeedConsumerService = new InMemoryDriveFeedConsumerService();
        $this->driveFeedConsumerService->setTransferListeners([$this->transferListener]);

        $container = (new ReflectionProperty(DDDBundle::class, 'defaultContainer'))->getValue();
        $testInstancesProperty = new ReflectionProperty($container, 'testInstances');
        $this->containerInstancesBefore = $testInstancesProperty->getValue($container);
        $instances = [];
        foreach ([
            DriveNodeLifecycleListenersService::class => $this->nodeLifecycleListenersService,
            DriveHostTransactionsService::class => $this->hostTransactionsService,
            DriveOutboxService::class => $this->driveOutboxService,
            ExternalDriveSpacesService::class => $this->externalDriveSpacesService,
            ExternalDriveContentService::class => $this->externalDriveSpacesService->inMemoryExternalDriveContentService,
            IssuesLogService::class => $this->issuesLogService,
            DriveFeedConsumerService::class => $this->driveFeedConsumerService,
        ] as $className => $instance) {
            $instances[$className] = $instance;
            $instances[DDDService::instance()->getContainerServiceClassNameForClass($className) ?? $className] = $instance;
        }
        $testInstancesProperty->setValue($container, $instances + $this->containerInstancesBefore);
    }

    protected function tearDown(): void
    {
        $container = (new ReflectionProperty(DDDBundle::class, 'defaultContainer'))->getValue();
        (new ReflectionProperty($container, 'testInstances'))->setValue($container, $this->containerInstancesBefore);
        parent::tearDown();
    }

    public function testTheCursorIsTxidAndIdInDecimal(): void
    {
        self::assertSame('12:34', DriveFeedConsumerService::normalizeCursor('12:34'));
        self::assertSame('7:0', DriveFeedConsumerService::normalizeCursor(' 007:000 '));
        self::assertNull(DriveFeedConsumerService::normalizeCursor(null));
        self::assertNull(DriveFeedConsumerService::normalizeCursor(''), 'from the start');
        foreach (['x', '12', '1:2:3', '-1:2', '1:a', '123456789012345678901:1'] as $badCursor) {
            try {
                DriveFeedConsumerService::normalizeCursor($badCursor);
                self::fail($badCursor . ' was taken as a cursor');
            } catch (BadRequestException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testAPageIsHandledInOrderAndItsCursorStoredWithItsEffects(): void
    {
        $this->queueJson($this->buildPage([
            ['eventType' => 'PURGED', 'driveSpaceId' => 5, 'driveNodeId' => 1, 'txid' => 10],
            ['eventType' => 'PURGED', 'driveSpaceId' => 5, 'driveNodeId' => 2, 'txid' => 10],
            ['eventType' => 'NODE_CREATED', 'driveSpaceId' => 5, 'driveNodeId' => 3, 'txid' => 10],
            ['eventType' => 'SPACE_ERASED', 'driveSpaceId' => null, 'txid' => 11, 'payload' => ['driveSpaceId' => 101, 'spaceKey' => 'external:41:root-a', 'driveNodeIds' => [7, 8]]],
            ['eventType' => 'PURGED', 'driveSpaceId' => 6, 'driveNodeId' => 4, 'txid' => 12],
            ['eventType' => 'TRANSFER_PREPARED', 'driveSpaceId' => 5, 'txid' => 13, 'payload' => [
                'driveTransferId' => 9, 'sourceDriveSpaceId' => 5, 'targetDriveSpaceId' => 6,
                'transferredNodes' => [['sourceDriveNodeId' => 21, 'targetDriveNodeId' => 31], ['sourceDriveNodeId' => 22, 'targetDriveNodeId' => 32]],
            ]],
        ], '13:6'));

        $driveFeedConsumeResult = $this->driveFeedConsumerService->consumePage('host', 50);

        self::assertSame('GET', $this->requests[0]['method']);
        self::assertStringContainsString('/changes?', $this->findRequestPath(0));
        self::assertStringContainsString('limit=50', $this->findRequestPath(0));
        self::assertStringNotContainsString('after=1', $this->findRequestPath(0), 'a new consumer reads from the start');
        self::assertSame(['5 - 1,2', '101 external:41:root-a 7,8', '6 - 4'], $this->nodeLifecycleListenersService->purgedNodeCalls, 'PURGED grouped per space, in the order of the feed');
        self::assertSame([101], $this->externalDriveSpacesService->deletedMirrorSpaceIds, 'the mirror of an erased connected drive goes');
        self::assertNull($this->externalDriveSpacesService->findBindingOfSpace(101));
        self::assertSame(['5->6 21:31,22:32'], $this->transferListener->transferCalls);
        self::assertSame(['outbox-transfer-finalize-9'], array_values(array_map(static fn ($entry): string => (string)$entry->operationKey, $this->driveOutboxService->entriesById)));
        self::assertSame(6, $driveFeedConsumeResult->readEvents);
        self::assertSame(5, $driveFeedConsumeResult->handledEvents, 'the other types are ignored');
        self::assertTrue($driveFeedConsumeResult->isCaughtUp);
        self::assertSame('13:6', $this->driveFeedConsumerService->findCursorOfConsumer('host'));
        self::assertSame(5, $this->driveFeedConsumerService->cursorRowsByConsumerName['host']->handledEvents);
        self::assertSame(1, $this->hostTransactionsService->transactionCount, 'effects and cursor in one transaction');

        $this->queueJson($this->buildPage([], '13:6'));
        $this->driveFeedConsumerService->consumePage('host', 50);
        self::assertStringContainsString('after=13%3A6', $this->findRequestPath(1), 'the next page starts after the stored cursor');
        self::assertNull($this->driveFeedConsumerService->findCursorOfConsumer('other'), 'one cursor per consumer name');
    }

    public function testAFailingEventKeepsTheEventsBeforeItAndIsReadAgainFromItsCursor(): void
    {
        $this->driveFeedConsumerService->storeCursorOfConsumer('host', '5:1');
        $failingPage = $this->buildPage([
            ['eventType' => 'PURGED', 'driveSpaceId' => 5, 'driveNodeId' => 1, 'txid' => 6, 'id' => 2],
            ['eventType' => 'TRANSFER_PREPARED', 'driveSpaceId' => 5, 'txid' => 7, 'id' => 3, 'payload' => ['driveTransferId' => 4, 'sourceDriveSpaceId' => 5, 'targetDriveSpaceId' => 6, 'transferredNodes' => [['sourceDriveNodeId' => 1, 'targetDriveNodeId' => 2]]]],
            ['eventType' => 'PURGED', 'driveSpaceId' => 6, 'driveNodeId' => 9, 'txid' => 8, 'id' => 4],
        ], '8:4');
        $this->transferListener->isFailing = true;
        $this->queueJson($failingPage);
        try {
            $this->driveFeedConsumerService->consumePage('host');
            self::fail('a failing listener was passed over');
        } catch (RuntimeException) {
        }
        self::assertSame('6:2', $this->driveFeedConsumerService->findCursorOfConsumer('host'), 'the purge before the failing event is kept');
        self::assertSame(['5 - 1'], $this->nodeLifecycleListenersService->purgedNodeCalls, 'nothing after the failing event ran');
        self::assertSame([], $this->driveOutboxService->entriesById, 'no finalize without the re-link');
        $cursorRow = $this->driveFeedConsumerService->cursorRowsByConsumerName['host'];
        self::assertSame('7:3', $cursorRow->failingEventCursor);
        self::assertSame(1, $cursorRow->failedAttempts);
        self::assertSame(1, $this->hostTransactionsService->savepointRollbackCount, 'the failing event rolled back its own savepoint only');

        $this->transferListener->isFailing = false;
        $this->queueJson($this->buildPage([
            ['eventType' => 'TRANSFER_PREPARED', 'driveSpaceId' => 5, 'txid' => 7, 'id' => 3, 'payload' => ['driveTransferId' => 4, 'sourceDriveSpaceId' => 5, 'targetDriveSpaceId' => 6, 'transferredNodes' => [['sourceDriveNodeId' => 1, 'targetDriveNodeId' => 2]]]],
            ['eventType' => 'PURGED', 'driveSpaceId' => 6, 'driveNodeId' => 9, 'txid' => 8, 'id' => 4],
        ], '8:4'));
        $this->driveFeedConsumerService->consumePage('host');
        self::assertStringContainsString('after=6%3A2', $this->findRequestPath(1));
        self::assertSame('8:4', $this->driveFeedConsumerService->findCursorOfConsumer('host'));
        self::assertSame(['5->6 1:2'], $this->transferListener->transferCalls);
        self::assertCount(1, $this->driveOutboxService->entriesById);
        self::assertNull($this->driveFeedConsumerService->cursorRowsByConsumerName['host']->failingEventCursor, 'the error counter is reset');
        self::assertSame(0, $this->driveFeedConsumerService->cursorRowsByConsumerName['host']->failedAttempts);
    }

    public function testAnEventFailingFiveTimesIsDeadLetteredAndTheFeedMovesOn(): void
    {
        $this->driveFeedConsumerService->storeCursorOfConsumer('host', '5:1');
        $page = $this->buildPage([
            ['eventType' => 'TRANSFER_PREPARED', 'driveSpaceId' => 5, 'txid' => 7, 'id' => 3, 'payload' => ['driveTransferId' => 4, 'sourceDriveSpaceId' => 5, 'targetDriveSpaceId' => 6, 'transferredNodes' => [['sourceDriveNodeId' => 1, 'targetDriveNodeId' => 2]]]],
            ['eventType' => 'PURGED', 'driveSpaceId' => 6, 'driveNodeId' => 9, 'txid' => 8, 'id' => 4],
        ], '8:4');
        $this->transferListener->isFailing = true;
        for ($attempt = 1; $attempt < DriveFeedConsumerService::MAX_EVENT_ATTEMPTS; $attempt++) {
            $this->queueJson($page);
            try {
                $this->driveFeedConsumerService->consumePage('host');
                self::fail('attempt ' . $attempt . ' passed the failing event over');
            } catch (RuntimeException) {
            }
            self::assertSame('5:1', $this->driveFeedConsumerService->findCursorOfConsumer('host'));
            self::assertSame($attempt, $this->driveFeedConsumerService->cursorRowsByConsumerName['host']->failedAttempts);
        }
        self::assertSame([], $this->issuesLogService->recordedThrowables);

        $this->queueJson($page);
        $driveFeedConsumeResult = $this->driveFeedConsumerService->consumePage('host');
        self::assertSame('8:4', $this->driveFeedConsumerService->findCursorOfConsumer('host'), 'the feed moves on past the dead-lettered event');
        self::assertSame(['6 - 9'], $this->nodeLifecycleListenersService->purgedNodeCalls, 'the events after it are handled');
        self::assertSame(1, $driveFeedConsumeResult->deadLetteredEvents);
        self::assertCount(1, $this->issuesLogService->recordedThrowables);
        $recorded = $this->issuesLogService->recordedThrowables[0];
        self::assertSame('7:3', $recorded['context']['eventCursor']);
        self::assertSame('TRANSFER_PREPARED', $recorded['context']['eventType']);
        self::assertSame(DriveFeedConsumerService::MAX_EVENT_ATTEMPTS, $recorded['context']['attempts']);
        self::assertInstanceOf(RuntimeException::class, $recorded['throwable']->getPrevious());
        self::assertSame([], $this->driveOutboxService->entriesById, 'a dead-lettered transfer is not finalized');
        self::assertNull($this->driveFeedConsumerService->cursorRowsByConsumerName['host']->failingEventCursor);
    }

    public function testABusyDriveServiceCountsNoAttemptAndNeverDeadLettersTheEvent(): void
    {
        $this->driveFeedConsumerService->storeCursorOfConsumer('host', '5:1');
        $page = $this->buildPage([
            ['eventType' => 'TRANSFER_PREPARED', 'driveSpaceId' => 5, 'txid' => 7, 'id' => 3, 'payload' => ['driveTransferId' => 4, 'sourceDriveSpaceId' => 5, 'targetDriveSpaceId' => 6, 'transferredNodes' => [['sourceDriveNodeId' => 1, 'targetDriveNodeId' => 2]]]],
        ], '7:3');
        $this->transferListener->isFailing = true;
        $busyRefusal = \DDD\Domain\CloudDrive\Exceptions\DriveServiceUnavailableException::fromServiceAnswer(429, 'The drive is busy right now (no free slot for this call); nothing was changed. Retry this call in about 5 s.', 'TOO_MANY_REQUESTS');
        $busyRefusal->retryAfterSeconds = 5;
        $this->transferListener->failure = $busyRefusal;
        for ($run = 1; $run <= DriveFeedConsumerService::MAX_EVENT_ATTEMPTS + 2; $run++) {
            $this->queueJson($page);
            try {
                $this->driveFeedConsumerService->consumePage('host');
                self::fail('run ' . $run . ' passed the refused event over');
            } catch (\DDD\Domain\CloudDrive\Exceptions\DriveServiceUnavailableException $exception) {
                self::assertTrue($exception->isTransientRefusal());
            }
            self::assertSame('5:1', $this->driveFeedConsumerService->findCursorOfConsumer('host'));
            self::assertSame(0, (int)$this->driveFeedConsumerService->cursorRowsByConsumerName['host']->failedAttempts, 'a busy drive is no failed attempt');
        }
        self::assertSame([], $this->issuesLogService->recordedThrowables, 'never dead-lettered for a busy drive');

        $this->transferListener->isFailing = false;
        $this->queueJson($page);
        $this->driveFeedConsumerService->consumePage('host');
        self::assertSame('7:3', $this->driveFeedConsumerService->findCursorOfConsumer('host'));
        self::assertSame(['5->6 1:2'], $this->transferListener->transferCalls);
    }

    public function testAPurgeListenerThatFailsRunsInItsOwnSavepointAndFailsTheEvent(): void
    {
        $calls = [];
        $driveNodeLifecycleListenersService = new DriveNodeLifecycleListenersService();
        $driveNodeLifecycleListenersService->setListeners([
            new class ($calls) implements DriveNodeLifecycleListener {
                public function __construct(protected array &$calls)
                {
                }

                public function onNodesPurged(DriveSpace $driveSpace, array $driveNodeIds): void
                {
                    $this->calls[] = 'failing';
                    throw new RuntimeException('a DB error inside the listener');
                }
            },
            new class ($calls) implements DriveNodeLifecycleListener {
                public function __construct(protected array &$calls)
                {
                }

                public function onNodesPurged(DriveSpace $driveSpace, array $driveNodeIds): void
                {
                    $this->calls[] = 'other';
                }
            },
        ]);
        try {
            $driveNodeLifecycleListenersService->notifyNodesPurged(DriveFeedConsumerService::buildSpaceReference(5, null), [1]);
            self::fail('a failing purge listener was passed over silently');
        } catch (RuntimeException $runtimeException) {
            self::assertSame('a DB error inside the listener', $runtimeException->getMessage());
        }
        self::assertSame(['failing', 'other'], $calls, 'the other listeners still run');
        self::assertSame(2, $this->hostTransactionsService->savepointCount, 'every listener in its own savepoint');
        self::assertSame(1, $this->hostTransactionsService->savepointRollbackCount);
    }

    public function testACursorFromAnotherEpochHaltsTheConsumerUntilItIsReset(): void
    {
        $this->driveFeedConsumerService->storeCursorOfConsumer('host', '9:9');
        $this->driveFeedConsumerService->cursorRowsByConsumerName['host']->epoch = '7300.1';
        $this->responseQueue[] = new MockResponse((string)json_encode(['error' => 'The cursor is from another epoch.', 'reasonCode' => DriveFeedConsumerService::REASON_CURSOR_FROM_OTHER_EPOCH, 'epoch' => '7300.2']), ['http_code' => 409, 'response_headers' => ['Content-Type' => 'application/json', 'X-App-Release' => 'r-42']]);

        $driveFeedConsumeResult = $this->driveFeedConsumerService->consume('host');
        self::assertStringContainsString('epoch=7300.1', $this->findRequestPath(0), 'the stored epoch goes with every page request');
        self::assertTrue($driveFeedConsumeResult->isHalted);
        self::assertSame(DriveFeedConsumerService::REASON_CURSOR_FROM_OTHER_EPOCH, $driveFeedConsumeResult->haltReasonCode);
        self::assertSame('9:9', $this->driveFeedConsumerService->findCursorOfConsumer('host'), 'the cursor is not reused or moved silently');
        self::assertSame('7300.1', $this->driveFeedConsumerService->cursorRowsByConsumerName['host']->epoch, 'the new epoch is not adopted silently');
        self::assertSame(DriveFeedConsumerService::REASON_CURSOR_FROM_OTHER_EPOCH, $this->driveFeedConsumerService->cursorRowsByConsumerName['host']->haltReasonCode);
        self::assertCount(1, $this->issuesLogService->recordedThrowables);
        $recorded = $this->issuesLogService->recordedThrowables[0];
        self::assertSame(LogLevel::CRITICAL, $recorded['level']);
        self::assertSame(DriveFeedConsumerService::REASON_CURSOR_FROM_OTHER_EPOCH, $recorded['context']['reasonCode']);
        self::assertSame('7300.1', $recorded['context']['epoch']);
        self::assertSame('7300.2', $recorded['context']['serviceEpoch']);
        self::assertSame('r-42', $recorded['context']['serviceRelease']);

        $haltedResult = $this->driveFeedConsumerService->consume('host');
        self::assertTrue($haltedResult->isHalted);
        self::assertCount(1, $this->requests, 'a halted consumer does not read');
        self::assertCount(1, $this->issuesLogService->recordedThrowables, 'reported once');

        $this->driveFeedConsumerService->resetCursorOfConsumer('host');
        self::assertNull($this->driveFeedConsumerService->cursorRowsByConsumerName['host']->haltReasonCode);
        self::assertNull($this->driveFeedConsumerService->cursorRowsByConsumerName['host']->epoch);
        $this->queueJson($this->buildPage([], '1:1', '7300.2'));
        $resumedResult = $this->driveFeedConsumerService->consume('host');
        self::assertFalse($resumedResult->isHalted);
        self::assertStringNotContainsString('after=', $this->findRequestPath(1), 'read from the start after the reset');
        self::assertStringNotContainsString('epoch=', $this->findRequestPath(1));
        self::assertSame('1:1', $this->driveFeedConsumerService->findCursorOfConsumer('host'));
        self::assertSame('7300.2', $this->driveFeedConsumerService->cursorRowsByConsumerName['host']->epoch, 'the new epoch is adopted from the first page');
    }

    public function testACursorWithoutEpochAdoptsTheEpochOfThePageAndAnotherEpochHalts(): void
    {
        $this->driveFeedConsumerService->storeCursorOfConsumer('host', '5:1');
        $this->queueJson($this->buildPage([['eventType' => 'PURGED', 'driveSpaceId' => 5, 'driveNodeId' => 1, 'txid' => 6, 'id' => 2]], '6:2', '7300.0'));
        $this->driveFeedConsumerService->consumePage('host');
        self::assertStringNotContainsString('epoch=', $this->findRequestPath(0), 'a cursor of before the update has no epoch');
        self::assertSame('7300.0', $this->driveFeedConsumerService->cursorRowsByConsumerName['host']->epoch);

        $this->queueJson($this->buildPage([['eventType' => 'PURGED', 'driveSpaceId' => 5, 'driveNodeId' => 2, 'txid' => 7, 'id' => 3]], '7:3', '7300.1'));
        $driveFeedConsumeResult = $this->driveFeedConsumerService->consumePage('host');
        self::assertStringContainsString('epoch=7300.0', $this->findRequestPath(1));
        self::assertTrue($driveFeedConsumeResult->isHalted, 'a page of another epoch is never read silently');
        self::assertSame('6:2', $this->driveFeedConsumerService->findCursorOfConsumer('host'));
        self::assertSame(['5 - 1'], $this->nodeLifecycleListenersService->purgedNodeCalls, 'nothing of the foreign page was handled');
        self::assertSame(LogLevel::CRITICAL, $this->issuesLogService->recordedThrowables[0]['level']);
    }

    public function testTheResetCommandStartsTheFeedOver(): void
    {
        $this->driveFeedConsumerService->storeCursorOfConsumer('host', '9:9');
        $cursorRow = $this->driveFeedConsumerService->cursorRowsByConsumerName['host'];
        $cursorRow->epoch = '7300.1';
        $cursorRow->haltReasonCode = DriveFeedConsumerService::REASON_CURSOR_FROM_OTHER_EPOCH;
        $cursorRow->failingEventCursor = '9:10';
        $cursorRow->failedAttempts = 3;

        $commandTester = new CommandTester(new DriveFeedResetCursor());
        self::assertSame(Command::INVALID, $commandTester->execute([]), 'the operator confirms the start with --to-start');
        self::assertSame('9:9', $this->driveFeedConsumerService->findCursorOfConsumer('host'));
        self::assertSame(Command::SUCCESS, $commandTester->execute(['--consumer' => 'host', '--to-start' => true]));
        $cursorRow = $this->driveFeedConsumerService->cursorRowsByConsumerName['host'];
        self::assertNull($cursorRow->cursor);
        self::assertNull($cursorRow->epoch);
        self::assertNull($cursorRow->haltReasonCode);
        self::assertNull($cursorRow->failingEventCursor);
        self::assertSame(0, $cursorRow->failedAttempts);
        self::assertStringContainsString('9:9', $commandTester->getDisplay());
        self::assertStringContainsString('7300.1', $commandTester->getDisplay());
    }

    public function testTheCursorOnlyMovesForward(): void
    {
        self::assertSame(-1, DriveFeedConsumerService::compareCursors('9:9', '10:1'));
        self::assertSame(1, DriveFeedConsumerService::compareCursors('10:2', '10:1'));
        self::assertSame(0, DriveFeedConsumerService::compareCursors('10:1', '10:1'));
        self::assertSame(1, DriveFeedConsumerService::compareCursors('10:1', null));
        self::assertSame(-1, DriveFeedConsumerService::compareCursors('99999999999999999998:1', '99999999999999999999:0'), 'compared as decimal digits, not floats');

        $this->driveFeedConsumerService->storeCursorOfConsumer('host', '9:9');
        $this->queueJson($this->buildPage([], '5:1'));
        try {
            $this->driveFeedConsumerService->consumePage('host');
            self::fail('a cursor before the stored one was taken');
        } catch (InternalErrorException) {
        }
        self::assertSame('9:9', $this->driveFeedConsumerService->findCursorOfConsumer('host'));
    }

    public function testConsumeRefreshesItsLockAfterEveryPageAndStopsWhenTheLockIsLost(): void
    {
        $this->queueJson(
            $this->buildPage([['eventType' => 'PURGED', 'driveSpaceId' => 5, 'driveNodeId' => 1, 'txid' => 1]], '1:1'),
            $this->buildPage([['eventType' => 'PURGED', 'driveSpaceId' => 5, 'driveNodeId' => 2, 'txid' => 2]], '2:1'),
            $this->buildPage([['eventType' => 'PURGED', 'driveSpaceId' => 5, 'driveNodeId' => 3, 'txid' => 3]], '3:1'),
        );
        $heartbeats = 0;
        $driveFeedConsumeResult = $this->driveFeedConsumerService->consume('host', 1, 10, function () use (&$heartbeats): bool {
            $heartbeats++;
            return $heartbeats < 2;
        });
        self::assertSame(2, $heartbeats, 'one refresh per page');
        self::assertSame(2, $driveFeedConsumeResult->pageCount, 'no page after the lock was lost');
        self::assertTrue($driveFeedConsumeResult->isLockLost);
        self::assertCount(2, $this->requests);
    }

    public function testConsumeReadsPagesUntilTheFeedIsCaughtUp(): void
    {
        $this->queueJson(
            $this->buildPage([['eventType' => 'PURGED', 'driveSpaceId' => 5, 'driveNodeId' => 1, 'txid' => 1], ['eventType' => 'PURGED', 'driveSpaceId' => 5, 'driveNodeId' => 2, 'txid' => 1]], '1:2'),
            $this->buildPage([['eventType' => 'PURGED', 'driveSpaceId' => 5, 'driveNodeId' => 3, 'txid' => 2]], '2:3'),
        );
        $driveFeedConsumeResult = $this->driveFeedConsumerService->consume('host', 2, 10);
        self::assertSame(2, $driveFeedConsumeResult->pageCount);
        self::assertSame(3, $driveFeedConsumeResult->handledEvents);
        self::assertNull($driveFeedConsumeResult->cursorBefore);
        self::assertSame('2:3', $driveFeedConsumeResult->cursorAfter);
        self::assertTrue($driveFeedConsumeResult->isCaughtUp);
        self::assertCount(2, $this->requests);
        self::assertSame(['5 - 1,2', '5 - 3'], $this->nodeLifecycleListenersService->purgedNodeCalls);
        self::assertStringContainsString('limit=2', $this->findRequestPath(1));

        $this->driveFeedConsumerService->consumePage('host', 99999);
        self::assertStringContainsString('limit=' . DriveFeedConsumerService::MAX_PAGE_SIZE, $this->findRequestPath(2), 'pages hold at most 5000 events');
    }

    /** @param array<int, array<string, mixed>> $events */
    public function testARefusedFileIsReportedAfterwardsToTheHostsListenerWithItsOwner(): void
    {
        $refusedFileListener = new RecordingRefusedFileListener();
        $failingListener = new RecordingRefusedFileListener();
        $failingListener->isFailing = true;
        $this->driveFeedConsumerService->setRefusedFileListeners([$failingListener, $refusedFileListener]);
        $this->queueJson(
            $this->buildPage([
                ['eventType' => 'RELEASED', 'driveSpaceId' => 5, 'driveNodeId' => 1, 'driveFileVersionId' => 10, 'txid' => 20],
                ['eventType' => 'BLOCKED', 'driveSpaceId' => 5, 'driveNodeId' => 2, 'driveFileVersionId' => 11, 'path' => 'imports/invoice.pdf', 'actorPrincipalKey' => 'agent:7', 'txid' => 21],
            ], '21:2'),
            (string)json_encode(['items' => ['elements' => [[
                'driveFileVersion' => ['id' => 11, 'driveNodeId' => 2, 'versionNumber' => 3, 'origin' => 'IMPORT', 'authorPrincipalKey' => 'agent:7', 'onBehalfOfPrincipalKey' => 'account:4'],
                'driveNodeId' => 2,
                'blobState' => 'BLOCKED',
                'blobStateReasonCode' => 'SCAN_INFECTED',
            ]]]])
        );

        $driveFeedConsumeResult = $this->driveFeedConsumerService->consumePage('host', 50);

        self::assertSame('21:2', $driveFeedConsumeResult->cursorAfter, 'a failing listener never stops the feed');
        self::assertCount(1, $refusedFileListener->refusedFiles, 'only the BLOCKED version is reported');
        $driveRefusedFile = $refusedFileListener->refusedFiles[0];
        self::assertSame(11, $driveRefusedFile->driveFileVersionId);
        self::assertSame(2, $driveRefusedFile->driveNodeId);
        self::assertSame('imports/invoice.pdf', $driveRefusedFile->path);
        self::assertSame('account:4', $driveRefusedFile->findOwnerPrincipalKey(), 'the person the agent wrote it for');
        self::assertSame('SCAN_INFECTED', $driveRefusedFile->reasonCode);
        self::assertSame('malware found by the scan', $driveRefusedFile->findReadableReason());
        self::assertSame(3, $driveRefusedFile->versionNumber);
        $listenerFailures = array_values(array_filter($this->issuesLogService->recordedThrowables, static fn (array $recorded): bool => str_contains($recorded['throwable']->getMessage(), 'refused-file listener')));
        self::assertCount(1, $listenerFailures, 'the failing listener is in the issue log');
        $versionsQueries = array_values(array_filter($this->requests, static fn (array $request): bool => str_contains($request['url'], '/versions/query')));
        self::assertNotEmpty($versionsQueries);
        self::assertSame([11], json_decode(end($versionsQueries)['body'], true)['driveFileVersionIds'], 'one D5 read for the page\'s refused versions');
    }

    public function testWithoutAListenerARefusedFileCostsNoCall(): void
    {
        $this->driveFeedConsumerService->setRefusedFileListeners([]);
        $this->queueJson($this->buildPage([['eventType' => 'BLOCKED', 'driveSpaceId' => 5, 'driveNodeId' => 2, 'driveFileVersionId' => 11, 'txid' => 21]], '21:1'));
        $this->driveFeedConsumerService->consumePage('host', 50);
        self::assertSame([], array_values(array_filter($this->requests, static fn (array $request): bool => str_contains($request['url'], '/versions/query'))));
    }

    protected function buildPage(array $events, string $nextCursor, string $epoch = '7300.0'): string
    {
        $eventId = 1;
        foreach ($events as &$event) {
            $event += ['id' => $eventId++, 'driveNodeId' => null, 'payload' => null];
        }
        return (string)json_encode(['driveChangeEvents' => $events, 'nextCursor' => $nextCursor, 'epoch' => $epoch]);
    }
}
