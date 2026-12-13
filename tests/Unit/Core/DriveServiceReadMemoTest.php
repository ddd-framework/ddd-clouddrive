<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Core;

use DDD\Domain\CloudDrive\Entities\Contexts\DriveCallContext;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceNotFoundException;
use DDD\Domain\CloudDrive\Services\DriveCallContextsService;
use DDD\Domain\CloudDrive\Services\Remote\DriveCallContextSigner;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceClient;
use DDD\Infrastructure\Services\DDDService;
use ReflectionMethod;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The client's read memo: a repeated read of the same caller is answered from the process for a few seconds; a write,
 * another principal or grant, another tenant, a new job and a scope switch never get an answer kept for someone else
 * or before the change; the counts by route show what was sent and what the memo answered.
 */
class DriveServiceReadMemoTest extends DriveClientServicesTestCase
{
    protected const string SPACE_ANSWER = '{"driveSpace":{"id":5,"audience":"INTERNAL"},"item":{"id":5,"canWrite":true}}';

    protected function setUp(): void
    {
        parent::setUp();
        static::getDriveServiceClient()->forgetReadMemo();
    }

    public function testARepeatedReadOfTheSameCallerIsSentOnceAndCounted(): void
    {
        $countsBefore = static::getDriveServiceClient()->findCallCountsOfProcess();
        $this->queueJson(self::SPACE_ANSWER);
        $firstAnswer = $this->asPrincipal('account:9', fn() => $this->readSpace(5));
        $secondAnswer = $this->asPrincipal('account:9', fn() => $this->readSpace(5));
        self::assertCount(1, $this->requests);
        self::assertSame(5, (int)$secondAnswer->get('driveSpace')->id);
        self::assertNotSame($firstAnswer->data, $secondAnswer->data, 'every hit decodes its own body');
        $countsAfter = static::getDriveServiceClient()->findCallCountsOfProcess();
        $routeCountAfter = $countsAfter->findByRouteTemplate('GET /spaces/{id}');
        $routeCountBefore = $countsBefore->findByRouteTemplate('GET /spaces/{id}');
        self::assertSame(1, $routeCountAfter->sentCount - ($routeCountBefore?->sentCount ?? 0));
        self::assertSame(1, $routeCountAfter->memoHitCount - ($routeCountBefore?->memoHitCount ?? 0));
    }

    public function testAnotherPrincipalOrGrantOrAudienceIsAskedAgain(): void
    {
        $this->queueJson(self::SPACE_ANSWER, self::SPACE_ANSWER, self::SPACE_ANSWER, self::SPACE_ANSWER);
        $this->asPrincipal('account:9', fn() => $this->readSpace(5));
        $this->asPrincipal('account:10', fn() => $this->readSpace(5));
        $this->asPrincipal('account:9', fn() => $this->readSpace(5), DriveCallContext::AUDIENCE_SHARED);
        $this->asPrincipal('account:9', fn() => $this->readSpace(5), DriveCallContext::AUDIENCE_INTERNAL, true);
        self::assertCount(4, $this->requests);
    }

    public function testAWriteEmptiesTheMemoAndAQueryDoesNot(): void
    {
        $this->queueJson(self::SPACE_ANSWER, '{"items":[]}');
        $this->asPrincipal('account:9', fn() => $this->readSpace(5));
        // a POST that only reads keeps the memo
        $this->asPrincipal('account:9', fn() => static::getDriveServiceClient()->requestJson('POST', '/versions/query', [], ['driveFileVersionIds' => [1]]));
        $this->asPrincipal('account:9', fn() => $this->readSpace(5));
        self::assertCount(2, $this->requests);
        // the client's own write: the next read is sent again
        $this->queueJson('{"driveNode":{"id":12}}', self::SPACE_ANSWER);
        $this->asPrincipal('account:9', fn() => static::getDriveServiceClient()->requestJson('POST', '/nodes/12/move', [], ['name' => 'b.txt'], DriveServiceClient::OPERATION_KEY_AUTO));
        $this->asPrincipal('account:9', fn() => $this->readSpace(5));
        self::assertCount(4, $this->requests);
        self::assertSame('/api/drive/spaces/5', $this->findRequestPath(3));
    }

    public function testANewJobAScopeSwitchAndOtherSettingsStartEmpty(): void
    {
        $driveServiceClient = static::getDriveServiceClient();
        $this->queueJson(self::SPACE_ANSWER, self::SPACE_ANSWER, self::SPACE_ANSWER);
        $this->asPrincipal('account:9', fn() => $this->readSpace(5));
        $driveServiceClient->resetWorkerStateForNewJob();
        $this->asPrincipal('account:9', fn() => $this->readSpace(5));
        $driveServiceClient->resetStateForScopeChange();
        $this->asPrincipal('account:9', fn() => $this->readSpace(5));
        self::assertCount(3, $this->requests);
    }

    public function testTheKeyHoldsTheTenantCredential(): void
    {
        $driveServiceClient = static::getDriveServiceClient();
        $this->queueJson(self::SPACE_ANSWER, self::SPACE_ANSWER);
        $this->asPrincipal('account:9', fn() => $this->readSpace(5));
        $readMemoKeyMethod = new ReflectionMethod($driveServiceClient, 'buildReadMemoKey');
        $driveCallContext = new DriveCallContext();
        $driveCallContext->principalKey = 'account:9';
        $firstTenantKey = $readMemoKeyMethod->invoke($driveServiceClient, 'GET', '/spaces/5', [], null, $driveCallContext);
        $driveServiceClient->setSettings(['url' => 'http://drive.test', 'credential' => 'other-tenant-credential', 'maxAttempts' => 1, 'transientRefusalWaitSeconds' => 0]);
        self::assertNotSame($firstTenantKey, $readMemoKeyMethod->invoke($driveServiceClient, 'GET', '/spaces/5', [], null, $driveCallContext));
    }

    public function testAMissingSpaceKeyIsKeptUntilTheKeyIsCreated(): void
    {
        $this->responseQueue[] = new MockResponse('{"reasonCode":"NOT_FOUND"}', ['http_code' => 404]);
        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                $this->asSystem(fn() => static::getDriveServiceClient()->requestJson('GET', '/system/spaces/keys/evalScratch%3Aw1'));
                self::fail('a missing key is not found');
            } catch (DriveServiceNotFoundException) {
                $this->addToAssertionCount(1);
            }
        }
        self::assertCount(1, $this->requests);
        // K1 creates the space: a write, so the next lookup asks the service
        $this->queueJson('{"driveSpace":{"id":8}}', '{"driveSpace":{"id":8}}');
        $this->asSystem(fn() => static::getDriveServiceClient()->requestJson('PUT', '/system/spaces/keys/evalScratch%3Aw1', [], ['spaceKind' => 'evalScratch'], DriveServiceClient::OPERATION_KEY_AUTO));
        $this->asSystem(fn() => static::getDriveServiceClient()->requestJson('GET', '/system/spaces/keys/evalScratch%3Aw1'));
        self::assertCount(3, $this->requests);
    }

    public function testTheWorkingCopyOfAKeyIsEnsuredOncePerMemoAndARouteCanBeSwitchedOff(): void
    {
        $driveServiceClient = static::getDriveServiceClient();
        $this->queueJson('{"driveWorkingCopy":{"id":55}}');
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $this->asPrincipal('account:9', fn() => $driveServiceClient->requestJson('PUT', '/spaces/5/workingCopies/conversation-1', [], null, DriveServiceClient::OPERATION_KEY_AUTO));
        }
        self::assertCount(1, $this->requests);
        self::assertSame('PUT /spaces/{id}/workingCopies/{key}', DriveServiceClient::buildRouteTemplate('PUT', '/api/drive/spaces/5/workingCopies/conversation-1'));
        self::assertSame('GET /workingCopies/{id}/entries', DriveServiceClient::buildRouteTemplate('GET', '/api/drive/workingCopies/55/entries'));

        $this->replaceSettings(['url' => 'http://drive.test', 'credential' => 'secret-credential', 'maxAttempts' => 1, 'transientRefusalWaitSeconds' => 0, 'readMemoSecondsByRoute' => ['GET /spaces/{id}' => 0]]);
        $this->queueJson(self::SPACE_ANSWER, self::SPACE_ANSWER);
        $this->asPrincipal('account:9', fn() => $this->readSpace(5));
        $this->asPrincipal('account:9', fn() => $this->readSpace(5));
        self::assertCount(3, $this->requests);
        self::assertSame(0, $driveServiceClient->findReadMemoSeconds('GET', '/spaces/5'));
        $this->replaceSettings(['url' => 'http://drive.test', 'credential' => 'secret-credential', 'readMemoEnabled' => false]);
        self::assertSame(0, $driveServiceClient->findReadMemoSeconds('POST', '/spaces/query'));
    }

    /** @param array<string, mixed> $settings */
    protected function replaceSettings(array $settings): void
    {
        $driveServiceClient = static::getDriveServiceClient();
        $driveServiceClient->setSettings($settings);
        $keyPair = sodium_crypto_sign_keypair();
        $driveServiceClient->setDriveCallContextSigner(new DriveCallContextSigner('host-1', 'key-1', sodium_crypto_sign_secretkey($keyPair)));
    }

    protected function readSpace(int $driveSpaceId): mixed
    {
        return static::getDriveServiceClient()->requestJson('GET', '/spaces/' . $driveSpaceId);
    }

    protected function asPrincipal(string $principalKey, callable $callback, string $audience = DriveCallContext::AUDIENCE_INTERNAL, bool $withUnrestrictedRead = false): mixed
    {
        $driveCallContext = new DriveCallContext();
        $driveCallContext->principalKey = $principalKey;
        $driveCallContext->audience = $audience;
        $driveCallContext->unrestrictedRights = $withUnrestrictedRead ? ['READ'] : [];
        /** @var DriveCallContextsService $driveCallContextsService */
        $driveCallContextsService = DDDService::instance()->getService(DriveCallContextsService::class);
        return $driveCallContextsService->runWithContext($driveCallContext, $callback);
    }
}
