<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Feed;

use DDD\DDDBundle;
use DDD\Domain\CloudDrive\Entities\Contexts\DriveCallContext;
use DDD\Domain\CloudDrive\Entities\Contexts\DriveScopeGrant;
use DDD\Domain\CloudDrive\Entities\Outbox\DriveOutboxEntry;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceBadRequestException;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceConflictException;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceProtocolException;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceUnavailableException;
use DDD\Domain\CloudDrive\Services\Outbox\DriveOutboxService;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceClient;
use DDD\Infrastructure\Exceptions\InternalErrorException;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\IssuesLogService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\External\Fakes\InMemoryDriveOutboxService;
use DDD\Tests\CloudDrive\Unit\Core\DriveClientServicesTestCase;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The host outbox: an entry keeps the operation key fixed at enqueue through every attempt, waits with
 * a growing backoff, and is given up and reported to the issue log 24 h after it was enqueued (at once on a refusal
 * no attempt can change). The rows are in memory; the service answers from mock responses.
 */
class DriveOutboxServiceTest extends DriveClientServicesTestCase
{
    protected InMemoryDriveOutboxService $driveOutboxService;

    protected RecordingIssuesLogService $issuesLogService;

    /** @var object[] */
    protected array $containerInstancesBefore = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->driveOutboxService = new InMemoryDriveOutboxService();
        $this->issuesLogService = new RecordingIssuesLogService();
        $container = (new ReflectionProperty(DDDBundle::class, 'defaultContainer'))->getValue();
        $testInstancesProperty = new ReflectionProperty($container, 'testInstances');
        $this->containerInstancesBefore = $testInstancesProperty->getValue($container);
        $instances = [];
        foreach ([IssuesLogService::class => $this->issuesLogService] as $className => $instance) {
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

    public function testTheBackoffDoublesFromFifteenSecondsUpToHalfAnHour(): void
    {
        $delays = array_map(static fn (int $attempts): int => DriveOutboxService::calculateRetryDelaySeconds($attempts), [1, 2, 3, 4, 5, 6, 7, 8, 20, 99]);
        self::assertSame([15, 30, 60, 120, 240, 480, 960, 1800, 1800, 1800], $delays);
        self::assertSame(15, DriveOutboxService::calculateRetryDelaySeconds(0), 'never shorter than the base');
    }

    public function testEnqueueFixesTheKeyAndTheContextAndIsIdempotentByKey(): void
    {
        $driveOutboxEntry = $this->driveOutboxService->enqueueSpaceErase(101, 'external-drive');
        self::assertSame('POST', $driveOutboxEntry->method);
        self::assertSame('/system/spaces/101/erase', $driveOutboxEntry->path);
        self::assertSame('outbox-erase-space-101', $driveOutboxEntry->operationKey);
        self::assertSame(DriveCallContext::MODE_SYSTEM, $driveOutboxEntry->contextMode);
        self::assertSame(DriveOutboxEntry::STATE_PENDING, $driveOutboxEntry->state);
        self::assertSame(0, $driveOutboxEntry->attempts);
        self::assertSame($this->driveOutboxService->testTimestamp, $driveOutboxEntry->nextAttemptAt?->getTimestamp(), 'due at once');
        self::assertSame($driveOutboxEntry, $this->driveOutboxService->enqueueSpaceErase(101, 'external-drive'), 'a pending entry of the key is answered again');
        self::assertCount(1, $this->driveOutboxService->entriesById);

        $hostEvent = $this->asSystem(fn (): DriveOutboxEntry => $this->driveOutboxService->enqueueHostEvent(7, 'OPENED', 'detail'));
        self::assertStringStartsWith('outbox:post:nodes.7.hostEvents', (string)$hostEvent->operationKey, 'a key made at enqueue');
        self::assertSame(['eventType' => 'OPENED', 'detail' => 'detail'], json_decode((string)$hostEvent->body, true));
        self::assertNotSame($hostEvent->operationKey, $this->asSystem(fn (): DriveOutboxEntry => $this->driveOutboxService->enqueueHostEvent(7, 'OPENED'))->operationKey);
    }

    public function testTheStoredClaimsGiveTheSameContextBack(): void
    {
        $driveCallContext = new DriveCallContext();
        $driveCallContext->mode = DriveCallContext::MODE_USER;
        $driveCallContext->principalKey = 'account:5';
        $driveCallContext->onBehalfOfPrincipalKey = 'account:1';
        $driveCallContext->unrestrictedRights = ['READ'];
        $driveScopeGrant = DriveScopeGrant::create(['agentSpace:13'], ['READ', 'WRITE']);
        $driveCallContext->scopeGrants->add($driveScopeGrant);
        $driveOutboxEntry = $this->driveOutboxService->enqueueHostEvent(9, 'SHARED', null, $driveCallContext);

        $rebuiltContext = DriveOutboxService::buildContextOfClaims((string)$driveOutboxEntry->contextClaims);
        self::assertSame($driveCallContext->toClaims(), $rebuiltContext->toClaims());
        self::assertSame('account:5', $driveOutboxEntry->principalKey);
        self::assertSame(DriveCallContext::MODE_USER, DriveOutboxService::buildContextOfClaims('{"mode":"OTHER"}')->mode, 'never SYSTEM by accident');
    }

    public function testASentEntryUsesItsKeyAndCountsAReplay(): void
    {
        $driveOutboxEntry = $this->driveOutboxService->enqueueTransferFinalize(33, 'feed-consumer');
        $this->responseQueue[] = new MockResponse('{"driveTransfer":{}}', ['http_code' => 200, 'response_headers' => ['Content-Type' => 'application/json', DriveServiceClient::HEADER_REPLAYED => 'true']]);

        $driveOutboxSendResult = $this->driveOutboxService->sendDueEntries();

        self::assertSame(1, $driveOutboxSendResult->sentCount);
        self::assertSame(1, $driveOutboxSendResult->replayedCount);
        self::assertSame(DriveOutboxEntry::STATE_SENT, $driveOutboxEntry->state);
        self::assertSame(1, $driveOutboxEntry->attempts);
        self::assertSame('POST', $this->requests[0]['method']);
        self::assertStringEndsWith('/transfers/33/finalize', $this->findRequestPath(0));
        self::assertSame('outbox-transfer-finalize-33', $this->requests[0]['headers'][strtolower(DriveServiceClient::HEADER_OPERATION_KEY)] ?? null);
        self::assertSame(0, $this->driveOutboxService->sendDueEntries()->sentCount, 'a sent entry is not sent again');
    }

    public function testAFailedEntryWaitsWithBackoffAndKeepsItsKey(): void
    {
        $driveOutboxEntry = $this->driveOutboxService->enqueueSpaceErase(102);
        $this->queueStatus(503, 'SERVICE_UNAVAILABLE');
        $driveOutboxSendResult = $this->driveOutboxService->sendDueEntries();
        self::assertSame(1, $driveOutboxSendResult->retryCount);
        self::assertSame(DriveOutboxEntry::STATE_PENDING, $driveOutboxEntry->state);
        self::assertSame($this->driveOutboxService->testTimestamp + 15, $driveOutboxEntry->nextAttemptAt?->getTimestamp());
        self::assertStringContainsString(DriveServiceUnavailableException::class, (string)$driveOutboxEntry->lastError);

        $this->driveOutboxService->sendDueEntries();
        self::assertCount(1, $this->requests, 'not due before its time');
        $this->driveOutboxService->testTimestamp += 15;
        $this->queueStatus(409, 'OPERATION_IN_PROGRESS');
        $this->driveOutboxService->sendDueEntries();
        self::assertSame(2, $driveOutboxEntry->attempts);
        self::assertSame($this->driveOutboxService->testTimestamp + 30, $driveOutboxEntry->nextAttemptAt?->getTimestamp(), 'a running operation of the key is waited for');

        $this->driveOutboxService->testTimestamp += 30;
        $this->queueJson('{"driveSpaceId":102}');
        self::assertSame(1, $this->driveOutboxService->sendDueEntries()->sentCount);
        self::assertCount(3, $this->requests);
        foreach ($this->requests as $request) {
            self::assertSame('outbox-erase-space-102', $request['headers'][strtolower(DriveServiceClient::HEADER_OPERATION_KEY)] ?? null, 'the same key on every attempt');
        }
        self::assertSame([], $this->driveOutboxService->reportedEntries);
    }

    public function testAnEntryIsGivenUpAfterTwentyFourHoursAndReported(): void
    {
        $driveOutboxEntry = $this->driveOutboxService->enqueueSpaceErase(103);
        $this->queueStatus(503, 'SERVICE_UNAVAILABLE');
        $this->driveOutboxService->sendDueEntries();
        $this->driveOutboxService->testTimestamp += DriveOutboxService::GIVE_UP_AFTER_SECONDS - 1;
        $this->queueStatus(503, 'SERVICE_UNAVAILABLE');
        self::assertSame(1, $this->driveOutboxService->sendDueEntries()->retryCount, 'still inside the 24 h');

        $this->driveOutboxService->testTimestamp += 1800;
        $this->queueStatus(503, 'SERVICE_UNAVAILABLE');
        $driveOutboxSendResult = $this->driveOutboxService->sendDueEntries();
        self::assertSame(1, $driveOutboxSendResult->gaveUpCount);
        self::assertSame(DriveOutboxEntry::STATE_GAVE_UP, $driveOutboxEntry->state);
        self::assertSame(3, $driveOutboxEntry->attempts);
        self::assertArrayHasKey((int)$driveOutboxEntry->id, $this->driveOutboxService->reportedEntries);
        self::assertSame(0, $this->driveOutboxService->sendDueEntries()->gaveUpCount, 'a given-up entry is not sent again');
        self::assertCount(3, $this->requests);
    }

    public function testARefusalNoAttemptCanChangeIsGivenUpAtOnce(): void
    {
        $driveOutboxEntry = $this->driveOutboxService->enqueueScopeKeys(104, ['agentSpace:13']);
        $this->queueStatus(400, 'INVALID_SCOPE_KEY');
        self::assertSame(1, $this->driveOutboxService->sendDueEntries()->gaveUpCount);
        self::assertSame(DriveOutboxEntry::STATE_GAVE_UP, $driveOutboxEntry->state);
        self::assertSame('PUT', $this->requests[0]['method']);
        self::assertSame(['scopeKeys' => ['agentSpace:13']], $this->findRequestBody(0));
        self::assertTrue(DriveOutboxService::isRetryable(new RuntimeException('connection refused')), 'a transport failure is tried again');
        self::assertTrue(DriveOutboxService::isRetryable(DriveServiceProtocolException::fromServiceAnswer(404, 'The route does not exist.', DriveServiceProtocolException::REASON_ROUTE_NOT_FOUND)), 'a release skew during a rollout is tried again');
        self::assertFalse(DriveOutboxService::isRetryable(DriveServiceConflictException::fromServiceAnswer(409, 'key reused', 'OPERATION_KEY_MISMATCH')));
        self::assertFalse(DriveOutboxService::isRetryable(DriveServiceBadRequestException::fromServiceAnswer(400, 'bad', null)));
    }

    public function testAGatewayRefusalWaitsForItsRetry(): void
    {
        foreach ([429, 408, 425, 401, 500, 502, 503, 504] as $index => $statusCode) {
            $driveOutboxEntry = $this->driveOutboxService->enqueueSpaceErase(200 + $index);
            $this->queueStatus($statusCode, 'REFUSED');
            $driveOutboxSendResult = $this->driveOutboxService->sendDueEntries();
            self::assertSame(1, $driveOutboxSendResult->retryCount, $statusCode . ' is tried again');
            self::assertSame(DriveOutboxEntry::STATE_PENDING, $driveOutboxEntry->state);
            self::assertSame($this->driveOutboxService->testTimestamp + 15, $driveOutboxEntry->nextAttemptAt?->getTimestamp());
        }
        $driveOutboxEntry = $this->driveOutboxService->enqueueSpaceErase(299);
        $this->responseQueue[] = new MockResponse('', ['http_code' => 403, 'response_headers' => [DriveServiceClient::HEADER_REFUSAL => '429']]);
        self::assertSame(1, $this->driveOutboxService->sendDueEntries()->retryCount, '403 with the gateway refusal is its 429');
        self::assertSame(DriveOutboxEntry::STATE_PENDING, $driveOutboxEntry->state);
        self::assertSame([], $this->driveOutboxService->reportedEntries);
    }

    public function testATenantUnavailableAnswerEndsTheRunAndWaitsAsTheServiceAsks(): void
    {
        $firstEntry = $this->driveOutboxService->enqueueSpaceErase(401);
        $secondEntry = $this->driveOutboxService->enqueueSpaceErase(402);
        $this->responseQueue[] = new MockResponse(
            (string)json_encode(['error' => 'The tenant is not available right now.', 'reasonCode' => 'TENANT_UNAVAILABLE']),
            ['http_code' => 503, 'response_headers' => ['Content-Type' => 'application/json', 'Retry-After' => '120']]
        );

        $driveOutboxSendResult = $this->driveOutboxService->sendDueEntries();

        self::assertTrue($driveOutboxSendResult->isTenantUnavailable);
        self::assertSame(1, $driveOutboxSendResult->retryCount);
        self::assertCount(1, $this->requests, 'one call per run while the tenant is out, never a burst over every due entry');
        self::assertSame(DriveOutboxEntry::STATE_PENDING, $firstEntry->state);
        self::assertSame($this->driveOutboxService->testTimestamp + 120, $firstEntry->nextAttemptAt?->getTimestamp(), 'the longer of backoff and Retry-After');
        self::assertSame(0, $secondEntry->attempts, 'the other entries stay due, untouched');
        self::assertSame([], $this->driveOutboxService->reportedEntries, 'never given up for it inside the 24 h');

        $this->queueJson('{"driveSpaceId":402}');
        self::assertSame(1, $this->driveOutboxService->sendDueEntries()->sentCount, 'the next run goes on with the entries that are due');
        self::assertSame(DriveOutboxEntry::STATE_SENT, $secondEntry->state);
    }

    public function testATransferCredentialAnswerWaitsLikeA401AndKeepsTheErase(): void
    {
        $driveOutboxEntry = $this->driveOutboxService->enqueueSpaceErase(501);
        $this->queueStatus(403, DriveServiceUnavailableException::REASON_TRANSFER_CREDENTIAL);

        $driveOutboxSendResult = $this->driveOutboxService->sendDueEntries();

        self::assertSame(0, $driveOutboxSendResult->gaveUpCount, 'the host holds a TRANSFER credential: a configuration fix ends it, the erase is not lost');
        self::assertSame(1, $driveOutboxSendResult->retryCount);
        self::assertSame(DriveOutboxEntry::STATE_PENDING, $driveOutboxEntry->state);
        self::assertSame($this->driveOutboxService->testTimestamp + 15, $driveOutboxEntry->nextAttemptAt?->getTimestamp());
        self::assertSame([], $this->driveOutboxService->reportedEntries);

        $this->driveOutboxService->testTimestamp += 15;
        $this->queueJson('{"driveSpaceId":501}');
        self::assertSame(1, $this->driveOutboxService->sendDueEntries()->sentCount, 'sent once the host has its own credential');
        self::assertFalse(DriveOutboxService::isRetryable(DriveServiceUnavailableException::fromServiceAnswer(403, 'read-only', 'READ_ONLY_CREDENTIAL')), 'another 403 stays permanent');
    }

    public function testAPermanentClientErrorIsGivenUpAtOnceAndReported(): void
    {
        foreach ([403, 404, 411, 413, 415, 422] as $index => $statusCode) {
            $driveOutboxEntry = $this->driveOutboxService->enqueueSpaceErase(300 + $index);
            $this->queueStatus($statusCode, 'REFUSED');
            $driveOutboxSendResult = $this->driveOutboxService->sendDueEntries();
            self::assertSame(1, $driveOutboxSendResult->gaveUpCount, $statusCode . ' is given up at once');
            self::assertSame(0, $driveOutboxSendResult->retryCount);
            self::assertSame(DriveOutboxEntry::STATE_GAVE_UP, $driveOutboxEntry->state);
            self::assertSame(1, $driveOutboxEntry->attempts);
        }
        self::assertCount(6, $this->driveOutboxService->reportedEntries, 'every given-up entry is reported (the issue log)');
        self::assertTrue(DriveOutboxService::isRetryable(DriveServiceUnavailableException::fromServiceAnswer(401, 'credential', null)), 'a credential fix or key rotation ends a 401: the entry waits for it');
        self::assertFalse(DriveOutboxService::isPermanentClientErrorStatus(401));
        self::assertFalse(DriveOutboxService::isRetryable(DriveServiceUnavailableException::fromServiceAnswer(415, 'form body', null)));
        self::assertTrue(DriveOutboxService::isRetryable(DriveServiceUnavailableException::fromServiceAnswer(0, 'unreachable', 'SERVICE_UNREACHABLE')));
        self::assertTrue(DriveOutboxService::isRetryable(DriveServiceUnavailableException::fromServiceAnswer(429, 'no free slot', 'TOO_MANY_REQUESTS')));
        self::assertTrue(DriveOutboxService::isRetryable(DriveServiceConflictException::fromServiceAnswer(409, 'running', 'OPERATION_IN_PROGRESS')));
        self::assertTrue(DriveOutboxService::isPermanentClientErrorStatus(411));
        self::assertFalse(DriveOutboxService::isPermanentClientErrorStatus(429));
        self::assertFalse(DriveOutboxService::isPermanentClientErrorStatus(503));
    }

    public function testAnEntryWaitsWhileAnOlderEntryOfTheSameResourceIsUnsent(): void
    {
        $linkedEntry = $this->driveOutboxService->enqueueHostEvent(7, 'LINKED', null, DriveCallContext::forSystem('test'));
        $unlinkedEntry = $this->driveOutboxService->enqueueHostEvent(7, 'UNLINKED', null, DriveCallContext::forSystem('test'));
        $otherNodeEntry = $this->driveOutboxService->enqueueHostEvent(8, 'LINKED', null, DriveCallContext::forSystem('test'));
        $this->queueStatus(503, 'SERVICE_UNAVAILABLE');
        $this->queueJson('{}');

        $driveOutboxSendResult = $this->driveOutboxService->sendDueEntries();
        self::assertSame(1, $driveOutboxSendResult->retryCount);
        self::assertSame(1, $driveOutboxSendResult->sentCount, 'another resource is not held back');
        self::assertSame(1, $driveOutboxSendResult->heldBackCount);
        self::assertSame(DriveOutboxEntry::STATE_PENDING, $unlinkedEntry->state, 'UNLINKED does not overtake the LINKED that waits for its retry');
        self::assertSame(0, (int)$unlinkedEntry->attempts);
        self::assertSame(DriveOutboxEntry::STATE_SENT, $otherNodeEntry->state);
        self::assertCount(2, $this->requests);

        self::assertSame(1, $this->driveOutboxService->sendDueEntries()->heldBackCount, 'still held back while the older entry is not due');
        self::assertCount(2, $this->requests);

        $this->driveOutboxService->testTimestamp += 15;
        $this->queueJson('{}', '{}');
        self::assertSame(2, $this->driveOutboxService->sendDueEntries()->sentCount);
        self::assertSame(['LINKED', 'UNLINKED'], [$this->findRequestBody(2)['eventType'], $this->findRequestBody(3)['eventType']], 'in the order they were written');
        self::assertSame(DriveOutboxEntry::STATE_SENT, $linkedEntry->state);
        self::assertSame(DriveOutboxEntry::STATE_SENT, $unlinkedEntry->state);
    }

    public function testTheLastErrorOfAnEntryCarriesNoUrl(): void
    {
        $driveOutboxEntry = $this->driveOutboxService->enqueueSpaceErase(106);
        $this->responseQueue[] = new MockResponse(
            (string)json_encode(['error' => 'Gateway https://gw.internal/drive-content/b/5?token=SECRET-TOKEN timed out', 'reasonCode' => 'SERVICE_UNAVAILABLE']),
            ['http_code' => 503, 'response_headers' => ['Content-Type' => 'application/json']]
        );
        $this->driveOutboxService->sendDueEntries();
        self::assertStringNotContainsString('SECRET-TOKEN', (string)$driveOutboxEntry->lastError);
        self::assertStringNotContainsString('https://', (string)$driveOutboxEntry->lastError);
        self::assertSame('RuntimeException: failed at [url]', DriveOutboxService::buildLastError(new RuntimeException('failed at "http://drive.test/x?token=SECRET-TOKEN"')));
    }

    public function testSendingRefreshesItsLockAfterEveryEntryAndStopsWhenTheLockIsLost(): void
    {
        $this->driveOutboxService->enqueueSpaceErase(201);
        $this->driveOutboxService->enqueueSpaceErase(202);
        $this->driveOutboxService->enqueueSpaceErase(203);
        $this->queueJson('{}', '{}', '{}');
        $heartbeats = 0;
        $driveOutboxSendResult = $this->driveOutboxService->sendDueEntries(null, function () use (&$heartbeats): bool {
            $heartbeats++;
            return $heartbeats < 2;
        });
        self::assertSame(2, $heartbeats, 'one refresh per entry');
        self::assertSame(2, $driveOutboxSendResult->sentCount, 'no entry after the lock was lost');
        self::assertTrue($driveOutboxSendResult->isLockLost);
        self::assertCount(2, $this->requests);
    }

    public function testTheReportOfAGivenUpEntryGoesToTheIssueLog(): void
    {
        $driveOutboxEntry = $this->driveOutboxService->enqueueSpaceErase(105);
        $driveOutboxEntry->attempts = 4;
        $driveOutboxEntry->lastError = 'unavailable';
        $lastThrowable = DriveServiceUnavailableException::fromServiceAnswer(503, 'down', 'SERVICE_UNAVAILABLE');

        $this->driveOutboxService->reportGivenUpEntryForReal($driveOutboxEntry, $lastThrowable);

        self::assertCount(1, $this->issuesLogService->recordedThrowables);
        $loggedThrowable = $this->issuesLogService->recordedThrowables[0];
        self::assertInstanceOf(InternalErrorException::class, $loggedThrowable['throwable']);
        self::assertSame($lastThrowable, $loggedThrowable['throwable']->getPrevious());
        self::assertStringContainsString('outbox-erase-space-105', $loggedThrowable['throwable']->getMessage());
        self::assertSame('outbox-erase-space-105', $loggedThrowable['context']['operationKey']);
        self::assertSame(4, $loggedThrowable['context']['attempts']);
        self::assertSame(IssuesLogService::LOG_MESSAGE_SECTION_CLI, $loggedThrowable['section']);
    }

    protected function queueStatus(int $statusCode, string $reasonCode): void
    {
        $this->responseQueue[] = new MockResponse(
            (string)json_encode(['error' => 'answer ' . $statusCode, 'reasonCode' => $reasonCode]),
            ['http_code' => $statusCode, 'response_headers' => ['Content-Type' => 'application/json']]
        );
    }
}
