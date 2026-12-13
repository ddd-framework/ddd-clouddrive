<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Integration\Feed;

use DDD\DDDBundle;
use DDD\Domain\CloudDrive\Entities\Contexts\DriveScopeGrant;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Outbox\DriveOutboxEntry;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveBlobsService;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveContentService;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveSpacesService;
use DDD\Domain\CloudDrive\Services\DriveNodeLifecycleListenersService;
use DDD\Domain\CloudDrive\Services\Outbox\DriveHostTransactionsService;
use DDD\Domain\CloudDrive\Services\Outbox\DriveOutboxService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\IssuesLogService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\External\Fakes\InMemoryDriveFeedConsumerService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\External\Fakes\InMemoryDriveOutboxService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\External\Fakes\InMemoryExternalDriveContentService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\External\Fakes\InMemoryExternalDriveSpacesService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\External\Fakes\PassThroughHostTransactionsService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\External\Fakes\RecordingNodeLifecycleListenersService;
use DDD\Tests\CloudDrive\Integration\Support\DriveServerTestCase;
use DDD\Tests\CloudDrive\Unit\Feed\RecordingIssuesLogService;
use Psr\Log\LogLevel;
use ReflectionProperty;

/**
 * The change feed (J1) and the host outbox against the real server. The host rows (cursor, outbox, mirror) are in
 * memory; the service is real: a consumer started in the middle of the feed reads every later event of its spaces once
 * over several pages, the erase of a connected drive (K8) arrives as SPACE_ERASED, and an outbox call that met a
 * closed port is sent again with the same operation key and answered as a replay.
 */
class DriveFeedAndOutboxIntegrationTest extends DriveServerTestCase
{
    protected RecordingNodeLifecycleListenersService $nodeLifecycleListenersService;

    protected InMemoryExternalDriveSpacesService $externalDriveSpacesService;

    /** @var object[] */
    protected array $containerInstancesBefore = [];

    protected RecordingIssuesLogService $issuesLogService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->nodeLifecycleListenersService = new RecordingNodeLifecycleListenersService();
        $this->issuesLogService = new RecordingIssuesLogService();
        $this->externalDriveSpacesService = new InMemoryExternalDriveSpacesService();
        $this->externalDriveSpacesService->inMemoryExternalDriveContentService = new InMemoryExternalDriveContentService();
        $container = (new ReflectionProperty(DDDBundle::class, 'defaultContainer'))->getValue();
        $testInstancesProperty = new ReflectionProperty($container, 'testInstances');
        $this->containerInstancesBefore = $testInstancesProperty->getValue($container);
        $instances = [];
        foreach ([
            DriveNodeLifecycleListenersService::class => $this->nodeLifecycleListenersService,
            DriveHostTransactionsService::class => new PassThroughHostTransactionsService(),
            DriveOutboxService::class => new InMemoryDriveOutboxService(),
            ExternalDriveSpacesService::class => $this->externalDriveSpacesService,
            ExternalDriveContentService::class => $this->externalDriveSpacesService->inMemoryExternalDriveContentService,
            IssuesLogService::class => $this->issuesLogService,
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

    public function testAConsumerStartedInTheMiddleReadsEveryLaterEventOnceOverSeveralPages(): void
    {
        $driveFeedConsumerService = new InMemoryDriveFeedConsumerService();
        // the feed's present: everything before belongs to other tests
        $driveFeedConsumerService->consume('gap', 5000, 1000);
        $cursorOfThePresent = $driveFeedConsumerService->findCursorOfConsumer('gap');
        $driveFeedConsumerService->handledEventKeys = [];

        $ownScopeKey = static::uniqueKey('feed');
        $ownSpace = $this->createOwnSpace($ownScopeKey);
        $folderIds = [];
        foreach (['A', 'B', 'C', 'D', 'E'] as $folderName) {
            $folderIds[] = $this->createFolder($ownSpace, $ownScopeKey, $folderName);
        }
        $this->asSystem(fn () => static::getDriveServiceClient()->requestJson('POST', '/system/nodes/purge', [], ['driveNodeIds' => array_slice($folderIds, 0, 2)], '*'));

        // a cursor in the middle: the consumer starts after the first two purges of the space
        $driveFeedConsumerService->recordedSpaceIds = [(int)$ownSpace->id];
        $driveFeedConsumerService->consume('gap', 5000, 1000);
        self::assertSame(['PURGED ' . (int)$ownSpace->id . ' ' . $folderIds[0], 'PURGED ' . (int)$ownSpace->id . ' ' . $folderIds[1]], $driveFeedConsumerService->handledEventKeys);
        self::assertNotSame($cursorOfThePresent, $driveFeedConsumerService->findCursorOfConsumer('gap'));
        $driveFeedConsumerService->handledEventKeys = [];
        $this->nodeLifecycleListenersService->purgedNodeCalls = [];

        $this->asSystem(fn () => static::getDriveServiceClient()->requestJson('POST', '/system/nodes/purge', [], ['driveNodeIds' => array_slice($folderIds, 2)], '*'));
        $externalSpace = $this->getExternalDriveBlobsService()->ensureSpace(ExternalDriveBlobsService::buildSpaceKey(41, static::uniqueKey('root')), 'Team drive', 1024 * 1024, 1024 * 1024);
        $this->externalDriveSpacesService->addBinding((int)$externalSpace->id, 41, 'root');
        $this->asSystem(fn () => static::getDriveServiceClient()->requestJson('POST', '/system/spaces/' . (int)$externalSpace->id . '/erase', [], null, '*'));
        $driveFeedConsumerService->recordedSpaceIds = [(int)$ownSpace->id, (int)$externalSpace->id];

        $driveFeedConsumeResult = $driveFeedConsumerService->consume('gap', 2, 1000);

        self::assertGreaterThanOrEqual(2, $driveFeedConsumeResult->pageCount, 'several pages');
        self::assertSame([
            'PURGED ' . (int)$ownSpace->id . ' ' . $folderIds[2],
            'PURGED ' . (int)$ownSpace->id . ' ' . $folderIds[3],
            'PURGED ' . (int)$ownSpace->id . ' ' . $folderIds[4],
            'SPACE_ERASED ' . (int)$externalSpace->id . ' -',
        ], $driveFeedConsumerService->handledEventKeys, 'nothing skipped, nothing twice, in the order of the feed');
        $erasedSpaceCalls = array_values(array_filter($this->nodeLifecycleListenersService->purgedNodeCalls, static fn (string $call): bool => str_starts_with($call, (int)$externalSpace->id . ' ')));
        self::assertCount(1, $erasedSpaceCalls);
        self::assertStringStartsWith((int)$externalSpace->id . ' ' . $externalSpace->spaceKey . ' ', $erasedSpaceCalls[0], 'SPACE_ERASED carries the key of the gone space and its nodes');
        self::assertNull($this->externalDriveSpacesService->findBindingOfSpace((int)$externalSpace->id), 'the mirror of the erased connected drive went');
        self::assertTrue($driveFeedConsumeResult->isCaughtUp);

        $driveFeedConsumerService->handledEventKeys = [];
        $driveFeedConsumerService->consume('gap', 2, 1000);
        self::assertSame([], $driveFeedConsumerService->handledEventKeys, 'a caught-up consumer reads nothing again');
        $epoch = (string)$driveFeedConsumerService->cursorRowsByConsumerName['gap']->epoch;
        self::assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', $epoch, 'the cursor keeps the epoch of the service\'s feed (<system identifier>.<timeline>.<restore generation>)');

        // a cursor in the database's future (a restored service): the service refuses it, the consumer halts
        $driveFeedConsumerService->storeCursorOfConsumer('restored', '999999999999:1');
        $driveFeedConsumerService->cursorRowsByConsumerName['restored']->epoch = $epoch;
        $haltedResult = $driveFeedConsumerService->consume('restored', 2, 10);
        self::assertTrue($haltedResult->isHalted);
        self::assertSame(LogLevel::CRITICAL, $this->issuesLogService->recordedThrowables[0]['level'] ?? null);
        self::assertSame($epoch, $this->issuesLogService->recordedThrowables[0]['context']['serviceEpoch'] ?? null, 'the 409 carries the current epoch');
        self::assertSame('999999999999:1', $driveFeedConsumerService->findCursorOfConsumer('restored'));
        $driveFeedConsumerService->resetCursorOfConsumer('restored');
        self::assertFalse($driveFeedConsumerService->consume('restored', 5000, 1)->isHalted, 'after the reset it reads from the start');
        self::assertSame($epoch, $driveFeedConsumerService->cursorRowsByConsumerName['restored']->epoch);
    }

    public function testAnOutboxCallThatMetAClosedPortIsSentAgainWithTheSameKeyAndReplayed(): void
    {
        $driveOutboxService = new InMemoryDriveOutboxService();
        $externalSpace = $this->getExternalDriveBlobsService()->ensureSpace(ExternalDriveBlobsService::buildSpaceKey(43, static::uniqueKey('root')), 'Drive', 1024 * 1024, 1024 * 1024);
        $driveOutboxEntry = $driveOutboxService->enqueueSpaceErase((int)$externalSpace->id, ExternalDriveBlobsService::SYSTEM_JOB);

        $workingSettings = $this->driveTestServer->buildClientSettings();
        static::getDriveServiceClient()->setSettings(['url' => 'http://127.0.0.1:' . $this->findClosedPort(), 'maxAttempts' => 1, 'transientRefusalWaitSeconds' => 0, 'retryBaseDelayMilliseconds' => 1] + $workingSettings);
        $driveOutboxSendResult = $driveOutboxService->sendDueEntries();
        self::assertSame(1, $driveOutboxSendResult->retryCount, 'a closed port is tried again later');
        self::assertSame(DriveOutboxEntry::STATE_PENDING, $driveOutboxEntry->state);
        self::assertStringContainsString('not reachable', (string)$driveOutboxEntry->lastError);
        static::getDriveServiceClient()->setSettings($workingSettings);

        // the service took the call meanwhile (an earlier attempt whose answer was lost): the retry is a replay
        $firstAnswer = $this->asSystem(fn () => static::getDriveServiceClient()->requestJson('POST', '/system/spaces/' . (int)$externalSpace->id . '/erase', [], null, (string)$driveOutboxEntry->operationKey), ExternalDriveBlobsService::SYSTEM_JOB);
        self::assertFalse($firstAnswer->isReplayed());
        $driveOutboxService->testTimestamp += DriveOutboxService::calculateRetryDelaySeconds(1);
        $driveOutboxSendResult = $driveOutboxService->sendDueEntries();
        self::assertSame(1, $driveOutboxSendResult->sentCount);
        self::assertSame(1, $driveOutboxSendResult->replayedCount, 'answered with X-Drive-Operation-Replayed');
        self::assertSame(DriveOutboxEntry::STATE_SENT, $driveOutboxEntry->state);
        self::assertSame(2, $driveOutboxEntry->attempts);
        self::assertNull($this->getExternalDriveBlobsService()->findSpace((int)$externalSpace->id));
    }

    protected function createOwnSpace(string $scopeKey): DriveSpace
    {
        return $this->asSystem(fn () => static::getDriveServiceClient()->requestJson('PUT', '/system/spaces/keys/' . rawurlencode(static::uniqueKey('ownspace')), [], ['spaceKind' => 'default', 'audience' => 'INTERNAL', 'title' => 'Feed test', 'scopeKeys' => [$scopeKey]], '*')->hydrate('driveSpace', DriveSpace::class));
    }

    protected function createFolder(DriveSpace $driveSpace, string $scopeKey, string $name): int
    {
        $driveNode = $this->asUser('account:5', [$scopeKey], [DriveScopeGrant::RIGHT_READ, DriveScopeGrant::RIGHT_WRITE], fn () => static::getDriveServiceClient()->requestJson('POST', '/spaces/' . (int)$driveSpace->id . '/folders', [], ['name' => $name], '*')->hydrate('driveNode', DriveNode::class));
        return (int)$driveNode->id;
    }

    protected function findClosedPort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int)substr((string)stream_socket_get_name($socket, false), strrpos((string)stream_socket_get_name($socket, false), ':') + 1);
        fclose($socket);
        return $port;
    }

    protected function getExternalDriveBlobsService(): ExternalDriveBlobsService
    {
        /** @var ExternalDriveBlobsService $externalDriveBlobsService */
        $externalDriveBlobsService = DDDService::instance()->getService(ExternalDriveBlobsService::class);
        return $externalDriveBlobsService;
    }
}
