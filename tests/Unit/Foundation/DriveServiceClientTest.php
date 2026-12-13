<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Foundation;

use DDD\Domain\Base\Repo\DB\DBEntity;
use DDD\Domain\CloudDrive\Entities\Contexts\DriveCallContext;
use DDD\Domain\CloudDrive\Entities\Contexts\DriveScopeGrant;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Exceptions\DriveLocationNotFoundException;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceBadRequestException;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceConflictException;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceForbiddenException;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceNotFoundException;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceProtocolException;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceUnavailableException;
use DDD\Domain\CloudDrive\Exceptions\DriveTenantUnavailableException;
use DDD\Domain\CloudDrive\Services\DriveCallContextsService;
use DDD\Domain\CloudDrive\Services\Remote\DriveCallContextSigner;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceClient;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The transport without a server: headers of every call, the operation key across retries, the mapping of refusals,
 * the registration of a large context, `objectType` of the server's classes, the SYSTEM mode when the rights are off.
 */
class DriveServiceClientTest extends TestCase
{
    /** @var array<int, array{method: string, url: string, headers: array<string, string>, body: string}> */
    protected array $requests = [];

    protected string $publicKey;

    protected function buildClient(MockResponse ...$responses): DriveServiceClient
    {
        $this->requests = [];
        $queue = $responses;
        $driveServiceClient = new DriveServiceClient();
        $driveServiceClient->setSettings(['url' => 'http://drive.test', 'credential' => 'secret-credential', 'maxAttempts' => 3, 'transientRefusalWaitSeconds' => 0, 'retryBaseDelayMilliseconds' => 1]);
        $driveServiceClient->setHttpClient(new MockHttpClient(function (string $method, string $url, array $options) use (&$queue): MockResponse {
            $headers = [];
            foreach ($options['headers'] ?? [] as $headerLine) {
                [$name, $value] = explode(': ', $headerLine, 2);
                $headers[strtolower($name)] = $value;
            }
            $body = $options['body'] ?? '';
            $this->requests[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => is_string($body) ? $body : ''];
            return array_shift($queue) ?? new MockResponse('{}', ['http_code' => 200]);
        }));
        $keyPair = sodium_crypto_sign_keypair();
        $this->publicKey = sodium_crypto_sign_publickey($keyPair);
        $driveServiceClient->setDriveCallContextSigner(new DriveCallContextSigner('host-1', 'key-1', sodium_crypto_sign_secretkey($keyPair)));
        return $driveServiceClient;
    }

    public function testACallCarriesTheCredentialAContextBoundToItAndTheOperationKey(): void
    {
        $driveServiceClient = $this->buildClient(new MockResponse('{"driveSpace":{"objectType":"DDD\\\\Domain\\\\CloudDrive\\\\Entities\\\\Server\\\\Spaces\\\\DriveSpace","id":12,"spaceKey":"world:3:files"}}', ['http_code' => 200, 'response_headers' => ['X-Drive-Operation-Replayed' => 'true']]));
        $driveCallContext = new DriveCallContext();
        $driveCallContext->principalKey = 'account:7';
        $driveServiceResponse = $driveServiceClient->requestJson('POST', '/spaces/12/folders', ['a' => 1, 'b' => null, 'c' => true], ['name' => 'X'], 'op-1', $driveCallContext);
        $request = $this->requests[0];
        $this->assertSame('http://drive.test/api/drive/spaces/12/folders?a=1&c=true', $request['url']);
        $this->assertSame('Bearer secret-credential', $request['headers']['authorization']);
        $this->assertSame('op-1', $request['headers']['x-drive-operation-key']);
        $this->assertSame('{"name":"X"}', $request['body']);
        $payload = DriveCallContextSigner::decodePayload($request['headers']['x-drive-context']);
        $this->assertSame(hash('sha256', 'POST /api/drive/spaces/12/folders'), $payload['cb']);
        $this->assertSame('account:7', $payload['principalKey']);
        $this->assertTrue($driveServiceResponse->isReplayed());
        $driveSpace = $driveServiceResponse->hydrate('driveSpace', DriveSpace::class);
        $this->assertInstanceOf(DriveSpace::class, $driveSpace);
        $this->assertSame('world:3:files', $driveSpace->spaceKey);
        $this->assertStringContainsString('Entities\\\\Spaces\\\\DriveSpace', DriveServiceClient::mapObjectTypes('"DDD\\\\Domain\\\\CloudDrive\\\\Entities\\\\Server\\\\Spaces\\\\DriveSpace"'));
    }

    public function testATransientAnswerIsRetriedWithTheSameOperationKeyAndAFreshContext(): void
    {
        $driveServiceClient = $this->buildClient(
            new MockResponse('{"error":"busy","reasonCode":"OPERATION_IN_PROGRESS"}', ['http_code' => 409, 'response_headers' => ['Retry-After' => '0']]),
            new MockResponse('', ['http_code' => 503]),
            new MockResponse('{"ok":true}', ['http_code' => 200])
        );
        $driveServiceResponse = $driveServiceClient->requestJson('POST', '/uploads/5/complete', [], ['name' => 'a.txt'], DriveServiceClient::OPERATION_KEY_AUTO, DriveCallContext::forSystem('test'));
        $this->assertTrue($driveServiceResponse->get('ok'));
        $this->assertCount(3, $this->requests);
        $operationKeys = array_unique(array_map(static fn(array $request): string => $request['headers']['x-drive-operation-key'], $this->requests));
        $this->assertCount(1, $operationKeys);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9._:-]{1,128}$/', $operationKeys[0]);
        $jtis = array_map(static fn(array $request): string => DriveCallContextSigner::decodePayload($request['headers']['x-drive-context'])['jti'], $this->requests);
        $this->assertCount(3, array_unique($jtis));
    }

    public function testAPostWithoutOperationKeyIsNotRetried(): void
    {
        $driveServiceClient = $this->buildClient(new MockResponse('', ['http_code' => 503]), new MockResponse('{}', ['http_code' => 200]));
        try {
            $driveServiceClient->requestJson('POST', '/cards', [], ['references' => []], null, DriveCallContext::forSystem('test'));
            $this->fail('A 503 without an operation key must not be retried.');
        } catch (DriveServiceUnavailableException $exception) {
            $this->assertSame(503, $exception->serviceStatus);
        }
        $this->assertCount(1, $this->requests);
    }

    public function testATenantUnavailableAnswerIsNeverRetriedWithinTheCallAndIsItsOwnException(): void
    {
        $tenantUnavailableAnswer = '{"error":"The tenant is not available right now.","reasonCode":"TENANT_UNAVAILABLE"}';
        $driveServiceClient = $this->buildClient(
            new MockResponse($tenantUnavailableAnswer, ['http_code' => 503, 'response_headers' => ['Retry-After' => '30', 'Content-Type' => 'application/json']]),
            new MockResponse('{"ok":true}', ['http_code' => 200])
        );
        try {
            $driveServiceClient->requestJson('GET', '/spaces/5', [], null, null, DriveCallContext::forSystem('test'));
            $this->fail('A 503 TENANT_UNAVAILABLE must be thrown.');
        } catch (DriveTenantUnavailableException $exception) {
            $this->assertSame(503, $exception->serviceStatus);
            $this->assertSame(DriveTenantUnavailableException::REASON_TENANT_UNAVAILABLE, $exception->reasonCode);
            $this->assertSame(30, $exception->retryAfterSeconds);
            $this->assertSame(503, $exception->getCode(), 'the own routes of the host answer it as 503, not 500');
            $this->assertInstanceOf(DriveServiceUnavailableException::class, $exception, 'every catch of the unavailable exception still catches it');
        }
        $this->assertCount(1, $this->requests, 'a read is not sent again while the tenant is out (no retry storm)');

        // a mutating call with an operation key, also behind the gateway's 403 mapping
        $driveServiceClient = $this->buildClient(
            new MockResponse($tenantUnavailableAnswer, ['http_code' => 403, 'response_headers' => [DriveServiceClient::HEADER_REFUSAL => '503']]),
            new MockResponse('{"ok":true}', ['http_code' => 200])
        );
        try {
            $driveServiceClient->requestJson('POST', '/uploads/5/complete', [], ['name' => 'a.txt'], DriveServiceClient::OPERATION_KEY_AUTO, DriveCallContext::forSystem('test'));
            $this->fail('A 503 TENANT_UNAVAILABLE must be thrown.');
        } catch (DriveTenantUnavailableException $exception) {
            $this->assertNull($exception->retryAfterSeconds);
        }
        $this->assertCount(1, $this->requests);

        // a 503 without the reason (the gateway, a restart) stays retried, and the reason alone on another status is no tenant refusal
        $this->assertTrue($driveServiceClient->isRetriedWithinTheCall(503, null));
        $this->assertTrue($driveServiceClient->isRetriedWithinTheCall(503, 'GATEWAY_UNAVAILABLE'));
        $this->assertFalse($driveServiceClient->isRetriedWithinTheCall(503, 'TENANT_UNAVAILABLE'));
        $this->assertFalse(DriveServiceClient::isTenantUnavailableAnswer(500, 'TENANT_UNAVAILABLE'));
    }

    public function testATransferCredentialOfThisHostIsAConfigurationErrorNotAMissingRight(): void
    {
        $driveServiceClient = $this->buildClient(
            new MockResponse('{"error":"A transfer credential reaches the working-copy byte routes only.","reasonCode":"TRANSFER_CREDENTIAL"}', ['http_code' => 403]),
            new MockResponse('{"ok":true}', ['http_code' => 200])
        );
        try {
            $driveServiceClient->requestJson('GET', '/spaces/5', [], null, null, DriveCallContext::forSystem('test'));
            $this->fail('A 403 TRANSFER_CREDENTIAL must be thrown.');
        } catch (DriveServiceUnavailableException $exception) {
            $this->assertNotInstanceOf(DriveTenantUnavailableException::class, $exception);
            $this->assertSame(DriveServiceUnavailableException::REASON_TRANSFER_CREDENTIAL, $exception->reasonCode);
            $this->assertSame(403, $exception->serviceStatus);
            $this->assertSame(503, $exception->getCode(), 'the host\'s configuration, not a right the caller lacks');
            $this->assertSame([], $exception->getResponseHeaders(), 'a configuration error needs a fix, not time: no Retry-After');
            $this->assertStringContainsString(DriveServiceClient::ENVIRONMENT_VARIABLES['credential'], $exception->getMessage());
            $this->assertStringContainsString('kind TRANSFER', $exception->getMessage());
        }
        $this->assertCount(1, $this->requests, 'the same on every attempt: never sent again');
        $this->assertTrue(DriveServiceClient::isTransferCredentialAnswer(403, 'TRANSFER_CREDENTIAL'));
        $this->assertFalse(DriveServiceClient::isTransferCredentialAnswer(403, 'READ_ONLY_CREDENTIAL'), 'a read-only credential stays a 403');
    }

    public function testATenantUnavailableAnswerToTheContextRegistrationKeepsItsRetryAfter(): void
    {
        $driveServiceClient = $this->buildClient(
            new MockResponse('{"error":"The tenant cannot be served now; retry later.","reasonCode":"TENANT_UNAVAILABLE"}', ['http_code' => 503, 'response_headers' => ['Retry-After' => '10']]),
            new MockResponse('{"ok":true}', ['http_code' => 200])
        );
        $driveCallContext = new DriveCallContext();
        $driveCallContext->principalKey = 'account:1';
        $driveScopeGrant = DriveScopeGrant::create(array_map(static fn(int $index): string => 'worldFiles:' . (1_000_000 + $index), range(1, 400)), ['READ']);
        $driveCallContext->scopeGrants->add($driveScopeGrant);
        try {
            $driveServiceClient->requestJson('GET', '/spaces/list', [], null, null, $driveCallContext);
            $this->fail('A 503 TENANT_UNAVAILABLE of the context registration must be thrown.');
        } catch (DriveTenantUnavailableException $exception) {
            $this->assertSame(10, $exception->retryAfterSeconds);
            $this->assertSame(503, $exception->getCode());
        }
        $this->assertCount(1, $this->requests, 'the call itself is not sent after its context was refused');
        $this->assertSame('http://drive.test/api/drive/contexts', $this->requests[0]['url']);
    }

    public function testATenantUnavailableAnswerIsDistinctFromAMissingConfiguration(): void
    {
        $driveServiceClient = new DriveServiceClient();
        $driveServiceClient->setSettings(['url' => 'http://drive.test']);
        try {
            $driveServiceClient->requestJson('GET', '/spaces/5', [], null, null, DriveCallContext::forSystem('test'));
            $this->fail('A missing credential must be refused.');
        } catch (DriveServiceUnavailableException $exception) {
            $this->assertNotInstanceOf(DriveTenantUnavailableException::class, $exception);
            $this->assertSame(DriveServiceUnavailableException::REASON_SERVICE_NOT_CONFIGURED, $exception->reasonCode);
        }
        $driveServiceClient = $this->buildClient(new MockResponse('', ['http_code' => 503, 'response_headers' => ['Retry-After' => '1.2']]));
        $exception = null;
        try {
            $driveServiceClient->requestJson('POST', '/cards', [], [], null, DriveCallContext::forSystem('test'));
        } catch (DriveServiceUnavailableException $exception) {
        }
        $this->assertNotInstanceOf(DriveTenantUnavailableException::class, $exception, 'a 503 without the reason is no tenant refusal');
        $this->assertSame(2, DriveServiceClient::parseRetryAfterSeconds('1.2'));
        $this->assertSame(86400, DriveServiceClient::parseRetryAfterSeconds('1e400'));
        $this->assertNull(DriveServiceClient::parseRetryAfterSeconds('Wed, 21 Oct 2026 07:28:00 GMT'));
        $this->assertNull(DriveServiceClient::parseRetryAfterSeconds(null));
    }

    public function testAGatewayRefusalIsRetriedOnAReadAndOnACallWithAnOperationKey(): void
    {
        foreach ([429, 408, 502, 503, 504] as $statusCode) {
            $driveServiceClient = $this->buildClient(
                new MockResponse('{"error":"refused","reasonCode":"TOO_MANY_REQUESTS"}', ['http_code' => $statusCode, 'response_headers' => ['Retry-After' => '0']]),
                new MockResponse('{"ok":true}', ['http_code' => 200])
            );
            $this->assertTrue($driveServiceClient->requestJson('GET', '/spaces/12', [], null, null, DriveCallContext::forSystem('test'))->get('ok'));
            $this->assertCount(2, $this->requests, $statusCode . ' on a GET is sent again');
        }

        $driveServiceClient = $this->buildClient(
            new MockResponse('{"error":"no free slot","reasonCode":"TOO_MANY_REQUESTS"}', ['http_code' => 429]),
            new MockResponse('{"error":"body too slow","reasonCode":"BODY_TOO_SLOW"}', ['http_code' => 408]),
            new MockResponse('{"ok":true}', ['http_code' => 200])
        );
        $this->assertTrue($driveServiceClient->requestJson('POST', '/uploads/5/complete', [], ['name' => 'a.txt'], 'op-7', DriveCallContext::forSystem('test'))->get('ok'));
        $this->assertCount(3, $this->requests);
        $this->assertSame(['op-7'], array_values(array_unique(array_map(static fn(array $request): string => $request['headers']['x-drive-operation-key'], $this->requests))));
        $this->assertSame(['{"name":"a.txt"}'], array_values(array_unique(array_column($this->requests, 'body'))), 'the same body on every attempt');

        $driveServiceClient = $this->buildClient(new MockResponse('', ['http_code' => 429]), new MockResponse('{"etag":"\\"abc\\""}', ['http_code' => 200]));
        $driveServiceClient->sendBytes('PUT', '/drive-content/uploads/parts/2', 'hello', 'upload-token');
        $this->assertCount(2, $this->requests, 'a PUT of a body in memory is sent again');
        $this->assertSame('hello', $this->requests[1]['body']);
    }

    public function testAGatewayRefusalIsRetriedOnAPostWithoutOperationKeyButNotForAStreamedBody(): void
    {
        // the gateway refused before the service read the call (no free slot): nothing changed, a POST is sent again —
        // the delivery issue E3 of a grid tile must not become a 503 of the host
        $noSlotAnswer = '{"error":"The service has no free slot for this call; retry later.","reasonCode":"TOO_MANY_REQUESTS"}';
        $driveServiceClient = $this->buildClient(
            new MockResponse($noSlotAnswer, ['http_code' => 429, 'response_headers' => ['Retry-After' => '0']]),
            new MockResponse('{"url":"/drive-content/deliveries?token=t"}', ['http_code' => 200])
        );
        $driveServiceResponse = $driveServiceClient->requestJson('POST', '/deliveries', [], ['driveNodeId' => 7, 'derivative' => 'TILE'], null, DriveCallContext::forSystem('test'), [DriveServiceClient::HEADER_CALL_CLASS => DriveServiceClient::CALL_CLASS_PREVIEW]);
        $this->assertSame('/drive-content/deliveries?token=t', $driveServiceResponse->get('url'));
        $this->assertCount(2, $this->requests, 'a POST refused by the gateway is sent again');
        $this->assertSame($this->requests[0]['body'], $this->requests[1]['body']);
        $this->assertSame('preview', $this->requests[1]['headers']['x-drive-call-class'], 'the retry keeps the call class');

        // the admission unavailable (503 GATEWAY_UNAVAILABLE) is a refusal of the gateway too
        $driveServiceClient = $this->buildClient(new MockResponse('{"error":"The admission of the service is not available.","reasonCode":"GATEWAY_UNAVAILABLE"}', ['http_code' => 503]), new MockResponse('{}', ['http_code' => 200]));
        $driveServiceClient->requestJson('POST', '/cards', [], ['references' => []], null, DriveCallContext::forSystem('test'));
        $this->assertCount(2, $this->requests);

        // a 408 (a body too slow) may follow a partly read body: a POST without operation key is not sent again
        $driveServiceClient = $this->buildClient(new MockResponse('', ['http_code' => 408]), new MockResponse('{}', ['http_code' => 200]));
        try {
            $driveServiceClient->requestJson('POST', '/cards', [], ['references' => []], null, DriveCallContext::forSystem('test'));
            $this->fail('408 of a POST without operation key was passed over.');
        } catch (DriveServiceUnavailableException $exception) {
            $this->assertSame(408, $exception->serviceStatus);
        }
        $this->assertCount(1, $this->requests, '408 of a POST without operation key is not sent again');

        foreach ([429, 408] as $statusCode) {
            $driveServiceClient = $this->buildClient(new MockResponse('', ['http_code' => $statusCode]), new MockResponse('{}', ['http_code' => 200]));
            $contentChunks = (static function (): \Generator {
                yield 'hel';
                yield 'lo';
            })();
            try {
                $driveServiceClient->sendBytes('PUT', '/drive-content/uploads/content', $contentChunks, 'upload-token', 5);
                $this->fail($statusCode . ' of a streamed upload was passed over.');
            } catch (DriveServiceUnavailableException $exception) {
                $this->assertSame($statusCode, $exception->serviceStatus);
            }
            $this->assertCount(1, $this->requests, 'an iterable body is read once: ' . $statusCode . ' is not sent again');
        }
    }

    public function testASeekableStreamIsSentAgainFromWhereItStarted(): void
    {
        $sentBodies = [];
        $queue = [new MockResponse('{"error":"The service has no free slot for this call; retry later.","reasonCode":"TOO_MANY_REQUESTS"}', ['http_code' => 429]), new MockResponse('{}', ['http_code' => 200])];
        $driveServiceClient = $this->buildClient();
        $driveServiceClient->setHttpClient(new MockHttpClient(static function (string $method, string $url, array $options) use (&$queue, &$sentBodies): MockResponse {
            $body = $options['body'] ?? '';
            $sentBody = '';
            if (is_callable($body)) {
                while (($chunk = $body(8192)) !== '') {
                    $sentBody .= $chunk;
                }
            } else {
                $sentBody = is_resource($body) ? (string)stream_get_contents($body) : (string)$body;
            }
            $sentBodies[] = $sentBody;
            return array_shift($queue) ?? new MockResponse('{}', ['http_code' => 200]);
        }));
        $contentStream = fopen('php://temp', 'r+');
        fwrite($contentStream, 'skip-hello');
        fseek($contentStream, 5);
        try {
            $driveServiceClient->sendBytes('PUT', '/drive-content/uploads/content', $contentStream, 'upload-token', 5);
        } finally {
            fclose($contentStream);
        }
        $this->assertSame(['hello', 'hello'], $sentBodies, 'the refused PUT is sent again with the whole body from its start');
        $this->assertSame(5, DriveServiceClient::findRewindPositionOfContent((function () {
            $stream = fopen('php://memory', 'r+');
            fwrite($stream, '0123456789');
            fseek($stream, 5);
            return $stream;
        })()));
        $this->assertNull(DriveServiceClient::findRewindPositionOfContent('bytes'));
        $this->assertNull(DriveServiceClient::findRewindPositionOfContent((static fn(): \Generator => yield 'x')()));
    }

    public function testABusyServiceIsWaitedForPastMaxAttemptsWithinTheBudget(): void
    {
        $noSlotAnswer = '{"error":"The service has no free slot for this call; retry later.","reasonCode":"TOO_MANY_REQUESTS"}';
        $driveServiceClient = new WaitRecordingDriveServiceClient();
        $driveServiceClient->setSettings(['url' => 'http://drive.test', 'credential' => 'secret-credential', 'maxAttempts' => 2, 'retryBaseDelayMilliseconds' => 200, 'transientRefusalWaitSeconds' => 3]);
        $queue = array_merge(array_fill(0, 4, new MockResponse($noSlotAnswer, ['http_code' => 429])), [new MockResponse('{"ok":true}', ['http_code' => 200])]);
        $requestCount = 0;
        $driveServiceClient->setHttpClient(new MockHttpClient(static function () use (&$queue, &$requestCount): MockResponse {
            $requestCount++;
            return array_shift($queue);
        }));
        $driveServiceClient->setDriveCallContextSigner(new DriveCallContextSigner('host-1', 'key-1', sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair())));

        $this->assertTrue($driveServiceClient->requestJson('GET', '/spaces/12', [], null, null, DriveCallContext::forSystem('test'))->get('ok'));
        $this->assertSame(5, $requestCount, 'past maxAttempts while the budget lasts');
        $this->assertCount(3, $driveServiceClient->transientRefusalWaits);
        $this->assertLessThanOrEqual(3000, array_sum($driveServiceClient->transientRefusalWaits));
        foreach ($driveServiceClient->transientRefusalWaits as $waitIndex => $waitMilliseconds) {
            $backoffMilliseconds = 200 * (2 ** ($waitIndex + 1));
            $this->assertGreaterThanOrEqual((int)floor($backoffMilliseconds * 0.8), $waitMilliseconds, 'a growing pause with jitter');
            $this->assertLessThanOrEqual((int)ceil($backoffMilliseconds * 1.2), $waitMilliseconds);
        }

        // the budget runs out: the refusal says what happened, that nothing was changed and when to try again
        $driveServiceClient = new WaitRecordingDriveServiceClient();
        $driveServiceClient->setSettings(['url' => 'http://drive.test', 'credential' => 'secret-credential', 'maxAttempts' => 1, 'retryBaseDelayMilliseconds' => 1000, 'transientRefusalWaitSeconds' => 2]);
        $driveServiceClient->setHttpClient(new MockHttpClient(static fn(): MockResponse => new MockResponse($noSlotAnswer, ['http_code' => 429])));
        $driveServiceClient->setDriveCallContextSigner(new DriveCallContextSigner('host-1', 'key-1', sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair())));
        try {
            $driveServiceClient->requestJson('POST', '/uploads/5/complete', [], ['name' => 'a.png'], DriveServiceClient::OPERATION_KEY_AUTO, DriveCallContext::forSystem('test'));
            $this->fail('The refusal must be thrown once the budget is spent.');
        } catch (DriveServiceUnavailableException $exception) {
            $this->assertSame(429, $exception->serviceStatus);
            $this->assertSame(2000, array_sum($driveServiceClient->transientRefusalWaits), 'the last pause is cut to the budget');
            $this->assertSame(DriveServiceClient::DEFAULT_TRANSIENT_REFUSAL_RETRY_AFTER_SECONDS, $exception->retryAfterSeconds, 'a hint when the service sent none');
            $this->assertSame(DriveServiceClient::DEFAULT_TRANSIENT_REFUSAL_RETRY_AFTER_SECONDS, $exception->getRetryAfterSeconds());
            $this->assertStringStartsWith('The drive is busy right now (no free slot for this call, still after waiting 2 s); nothing was changed. Retry this call in about 5 s.', $exception->getMessage());
        }

        // a POST without operation key is not sent again after a service's 503; a tenant out of service is not waited for
        foreach ([[503, '{"error":"The database is restarting."}', 'POST', null], [503, '{"error":"out","reasonCode":"TENANT_UNAVAILABLE"}', 'GET', null]] as [$statusCode, $answer, $method, $operationKey]) {
            $driveServiceClient = new WaitRecordingDriveServiceClient();
            $driveServiceClient->setSettings(['url' => 'http://drive.test', 'credential' => 'secret-credential', 'maxAttempts' => 1, 'transientRefusalWaitSeconds' => 20]);
            $driveServiceClient->setHttpClient(new MockHttpClient(static fn(): MockResponse => new MockResponse($answer, ['http_code' => $statusCode])));
            $driveServiceClient->setDriveCallContextSigner(new DriveCallContextSigner('host-1', 'key-1', sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair())));
            try {
                $driveServiceClient->requestJson($method, '/cards', [], $method === 'POST' ? [] : null, $operationKey, DriveCallContext::forSystem('test'));
                $this->fail($statusCode . ' must be thrown.');
            } catch (DriveServiceUnavailableException) {
            }
            $this->assertSame([], $driveServiceClient->transientRefusalWaits, $statusCode . ' ' . $method . ' is not waited for');
        }
    }

    public function testOnlyABusyOrRestartingServiceCountsAsATransientRefusal(): void
    {
        $driveServiceClient = $this->buildClient();
        foreach ([429, 408, 502, 503, 504] as $statusCode) {
            $this->assertTrue($driveServiceClient->isTransientRefusalAnswer($statusCode, null), (string)$statusCode);
        }
        foreach ([401, 403, 411, 415, 500] as $statusCode) {
            $this->assertFalse($driveServiceClient->isTransientRefusalAnswer($statusCode, null), (string)$statusCode);
        }
        $this->assertFalse($driveServiceClient->isTransientRefusalAnswer(503, 'TENANT_UNAVAILABLE'), 'out for a while: its own exception');
        $this->assertTrue(DriveServiceClient::isGatewayRefusalAnswer(429, 'TOO_MANY_REQUESTS'));
        $this->assertTrue(DriveServiceClient::isGatewayRefusalAnswer(503, 'GATEWAY_UNAVAILABLE'));
        $this->assertFalse(DriveServiceClient::isGatewayRefusalAnswer(503, null), 'a 503 of the service may come after it acted');

        // a refusal that stays the same carries no retry hint
        $driveServiceClient = $this->buildClient(new MockResponse('', ['http_code' => 401]));
        try {
            $driveServiceClient->requestJson('GET', '/spaces/12', [], null, null, DriveCallContext::forSystem('test'));
            $this->fail('401 must be thrown.');
        } catch (DriveServiceUnavailableException $exception) {
            $this->assertNull($exception->getRetryAfterSeconds());
        }
        // a 503 of the service keeps its own text and gets the hint
        $driveServiceClient = new WaitRecordingDriveServiceClient();
        $driveServiceClient->setSettings(['url' => 'http://drive.test', 'credential' => 'secret-credential', 'maxAttempts' => 1, 'transientRefusalWaitSeconds' => 0]);
        $driveServiceClient->setHttpClient(new MockHttpClient(new MockResponse('{"error":"The database is restarting."}', ['http_code' => 503, 'response_headers' => ['Retry-After' => '3']])));
        $driveServiceClient->setDriveCallContextSigner(new DriveCallContextSigner('host-1', 'key-1', sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair())));
        try {
            $driveServiceClient->requestJson('GET', '/spaces/12', [], null, null, DriveCallContext::forSystem('test'));
            $this->fail('503 must be thrown.');
        } catch (DriveServiceUnavailableException $exception) {
            $this->assertSame(3, $exception->getRetryAfterSeconds());
            $this->assertStringStartsWith('The database is restarting. Retry this call in about 3 s.', $exception->getMessage());
        }
    }

    public function testEveryCallNamesItsClassForTheGateway(): void
    {
        $driveServiceClient = $this->buildClient();
        $driveServiceClient->requestJson('GET', '/spaces/12', [], null, null, DriveCallContext::forSystem('test'));
        $driveServiceClient->sendBytes('PUT', '/drive-content/uploads/content', 'hello', 'upload-token');
        $this->assertSame([DriveServiceClient::CALL_CLASS_BACKGROUND, DriveServiceClient::CALL_CLASS_BACKGROUND], array_map(static fn(array $request): string => $request['headers']['x-drive-call-class'], $this->requests), 'a command or worker is background');
        $webRequestDriveServiceClient = new WaitRecordingDriveServiceClient();
        $webRequestDriveServiceClient->isWebRequestForTest = true;
        $this->assertSame(DriveServiceClient::CALL_CLASS_INTERACTIVE, $webRequestDriveServiceClient->findCallClass(), 'a person waits');
        $driveServiceClient->requestJson('GET', '/spaces/12', [], null, null, DriveCallContext::forSystem('test'), [DriveServiceClient::HEADER_CALL_CLASS => DriveServiceClient::CALL_CLASS_INTERACTIVE]);
        $this->assertSame(DriveServiceClient::CALL_CLASS_INTERACTIVE, $this->requests[2]['headers']['x-drive-call-class'], 'a caller\'s own header wins');
    }

    public function testAWebRequestWaitsBrieflyAndAWorkerLonger(): void
    {
        $driveServiceClient = new DriveServiceClient();
        $driveServiceClient->setSettings([]);
        $this->assertSame(DriveServiceClient::DEFAULT_TRANSIENT_REFUSAL_WAIT_SECONDS * 1000, $driveServiceClient->getTransientRefusalWaitBudgetMilliseconds(), 'the CLI is a worker or command');
        $webRequestDriveServiceClient = new WaitRecordingDriveServiceClient();
        $webRequestDriveServiceClient->isWebRequestForTest = true;
        $webRequestDriveServiceClient->setSettings([]);
        $this->assertSame(DriveServiceClient::DEFAULT_TRANSIENT_REFUSAL_WAIT_SECONDS_IN_WEB_REQUEST * 1000, $webRequestDriveServiceClient->getTransientRefusalWaitBudgetMilliseconds());
        $webRequestDriveServiceClient->setSettings(['transientRefusalWaitSecondsInWebRequest' => 0]);
        $this->assertSame(0, $webRequestDriveServiceClient->getTransientRefusalWaitBudgetMilliseconds());
        $driveServiceClient->setSettings(['transientRefusalWaitSeconds' => 9999]);
        $this->assertSame(300000, $driveServiceClient->getTransientRefusalWaitBudgetMilliseconds(), 'capped at five minutes');
    }

    public function testAPermanentClientErrorIsNotRetriedEvenOnARead(): void
    {
        foreach ([401 => DriveServiceUnavailableException::class, 403 => DriveServiceForbiddenException::class, 411 => DriveServiceUnavailableException::class, 413 => DriveServiceBadRequestException::class, 415 => DriveServiceUnavailableException::class] as $statusCode => $exceptionClass) {
            $driveServiceClient = $this->buildClient(new MockResponse('', ['http_code' => $statusCode]), new MockResponse('{}', ['http_code' => 200]));
            try {
                $driveServiceClient->requestJson('GET', '/spaces/12', [], null, 'op-8', DriveCallContext::forSystem('test'));
                $this->fail($statusCode . ' was passed over.');
            } catch (\Exception $exception) {
                $this->assertInstanceOf($exceptionClass, $exception);
                $this->assertSame($statusCode, $exception->serviceStatus);
            }
            $this->assertCount(1, $this->requests, $statusCode . ' does not change by itself');
        }
    }

    public function testAForbiddenAnswerCarryingTheGatewayRefusalIsThatRefusal(): void
    {
        $driveServiceClient = $this->buildClient(
            new MockResponse('', ['http_code' => 403, 'response_headers' => [DriveServiceClient::HEADER_REFUSAL => '429']]),
            new MockResponse('', ['http_code' => 403, 'response_headers' => [DriveServiceClient::HEADER_REFUSAL => '503']]),
            new MockResponse('', ['http_code' => 403, 'response_headers' => [DriveServiceClient::HEADER_REFUSAL => '429']])
        );
        try {
            $driveServiceClient->requestJson('GET', '/spaces/12', [], null, null, DriveCallContext::forSystem('test'));
            $this->fail('The refusal was passed over.');
        } catch (DriveServiceUnavailableException $exception) {
            $this->assertSame(429, $exception->serviceStatus);
        }
        $this->assertCount(3, $this->requests, 'a refusal of the admission is retried like its status');
        $this->assertSame(403, DriveServiceClient::findEffectiveStatusCode(403, ['x-drive-refusal' => ['OTHER']]));
        $this->assertSame(403, DriveServiceClient::findEffectiveStatusCode(403, []));
        $this->assertSame(404, DriveServiceClient::findEffectiveStatusCode(404, ['x-drive-refusal' => ['429']]));
    }

    public function testTheWaitBeforeARetryHonoursRetryAfterUpToItsCap(): void
    {
        $driveServiceClient = $this->buildClient();
        $driveServiceClient->setSettings(['url' => 'http://drive.test', 'credential' => 'secret-credential', 'retryBaseDelayMilliseconds' => 200]);
        $this->assertSame(2000, $driveServiceClient->computeRetryDelayMilliseconds(1, '2'));
        $this->assertSame(500, $driveServiceClient->computeRetryDelayMilliseconds(1, ' 0.5 '));
        $this->assertSame(DriveServiceClient::MAX_RETRY_DELAY_MILLISECONDS, $driveServiceClient->computeRetryDelayMilliseconds(1, '120'), 'capped');
        $this->assertSame(0, $driveServiceClient->computeRetryDelayMilliseconds(1, '-3'));
        $this->assertSame(200, $driveServiceClient->computeRetryDelayMilliseconds(1, null));
        $this->assertSame(400, $driveServiceClient->computeRetryDelayMilliseconds(2, 'Wed, 21 Oct 2015 07:28:00 GMT'), 'a date falls back to the backoff');
        foreach (['1e400', '99999999999999999999', '9223372036854775', '1e30'] as $hugeRetryAfter) {
            $this->assertSame(DriveServiceClient::MAX_RETRY_DELAY_MILLISECONDS, $driveServiceClient->computeRetryDelayMilliseconds(1, $hugeRetryAfter), $hugeRetryAfter . ' waits the cap, never wraps to 0');
        }
        $this->assertSame(0, $driveServiceClient->computeRetryDelayMilliseconds(1, '-1e400'));
        $this->assertSame(DriveServiceClient::MAX_RETRY_DELAY_MILLISECONDS, $driveServiceClient->computeRetryDelayMilliseconds(80, null), 'a long backoff is capped too');
    }

    public function testRefusalsBecomeTheClientsExceptions(): void
    {
        $driveServiceClient = $this->buildClient(
            new MockResponse('{"error":"Only SYSTEM.","reasonCode":"SYSTEM_ONLY"}', ['http_code' => 403]),
            new MockResponse('{"error":"\"b\" was not found.","missingSegment":"b","path":"/a/b","driveSpaceId":4,"deepestFolder":{"id":9,"name":"a"}}', ['http_code' => 404]),
            new MockResponse('{"error":"Locked.","reasonCode":"NODE_LOCKED_BY_TRANSFER"}', ['http_code' => 409])
        );
        $driveCallContext = DriveCallContext::forSystem('test');
        try {
            $driveServiceClient->requestJson('GET', '/system/status', [], null, null, $driveCallContext);
            $this->fail('403 expected');
        } catch (DriveServiceForbiddenException $exception) {
            $this->assertSame('SYSTEM_ONLY', $exception->reasonCode);
            $this->assertSame('Only SYSTEM.', $exception->getMessage());
        }
        try {
            $driveServiceClient->requestJson('GET', '/spaces/4/resolve', ['path' => '/a/b'], null, null, $driveCallContext);
            $this->fail('404 expected');
        } catch (DriveLocationNotFoundException $exception) {
            $this->assertSame('b', $exception->missingSegment);
            $this->assertSame(9, $exception->deepestFolder?->id);
            $this->assertSame(4, $exception->driveSpaceId);
        }
        try {
            $driveServiceClient->requestJson('POST', '/nodes/3/trash', [], null, 'op-x', $driveCallContext);
            $this->fail('409 expected');
        } catch (DriveServiceConflictException $exception) {
            $this->assertSame('NODE_LOCKED_BY_TRANSFER', $exception->reasonCode);
        }
    }

    public function testABadRequestNamesTheFieldsItsValidationRefused(): void
    {
        $validationBody = [
            'error' => 'Request contains invalid data',
            'validationErrors' => ['elements' => [['jsonPath' => '.', 'elements' => [
                ['propertyName' => 'importSourceName', 'errorMessage' => 'The value you selected is not a valid choice.', 'receivedValue' => 'secret-received-value'],
            ]]]],
        ];
        $driveServiceClient = $this->buildClient(
            new MockResponse((string)json_encode($validationBody), ['http_code' => 400, 'response_headers' => ['X-App-Release' => 'dev']]),
            new MockResponse('{"error":"Request contains invalid data"}', ['http_code' => 400])
        );
        try {
            $driveServiceClient->requestJson('POST', '/uploads/5/complete', [], ['name' => 'a.png'], 'op-v', DriveCallContext::forSystem('test'));
            $this->fail('400 expected');
        } catch (DriveServiceBadRequestException $exception) {
            $this->assertSame('Request contains invalid data: importSourceName: The value you selected is not a valid choice. [drive service release dev]', $exception->getMessage());
            $this->assertStringNotContainsString('secret-received-value', $exception->getMessage(), 'the received value is never repeated');
        }
        try {
            $driveServiceClient->requestJson('POST', '/uploads/5/complete', [], ['name' => 'a.png'], 'op-w', DriveCallContext::forSystem('test'));
            $this->fail('400 expected');
        } catch (DriveServiceBadRequestException $exception) {
            $this->assertSame('Request contains invalid data', $exception->getMessage(), 'a body without validation errors keeps its sentence');
        }
    }

    public function testTheNewConflictsComeWithTheirReasonCodes(): void
    {
        $this->assertSame('FOLDER_TRASHED', DriveServiceConflictException::REASON_FOLDER_TRASHED);
        $this->assertSame('BLOB_PURGED', DriveServiceConflictException::REASON_BLOB_PURGED);
        $this->assertSame('NODE_LOCKED_BY_TRANSFER', DriveServiceConflictException::REASON_NODE_LOCKED_BY_TRANSFER);
        $this->assertSame('CURSOR_FROM_OTHER_EPOCH', DriveServiceConflictException::REASON_CURSOR_FROM_OTHER_EPOCH);
        foreach ([DriveServiceConflictException::REASON_FOLDER_TRASHED, DriveServiceConflictException::REASON_BLOB_PURGED, DriveServiceConflictException::REASON_NODE_LOCKED_BY_TRANSFER] as $reasonCode) {
            $driveServiceClient = $this->buildClient(new MockResponse((string)json_encode(['error' => 'Refused.', 'reasonCode' => $reasonCode]), ['http_code' => 409]));
            try {
                $driveServiceClient->requestJson('POST', '/uploads/5/complete', [], ['name' => 'a.txt'], 'op-1', DriveCallContext::forSystem('test'));
                $this->fail($reasonCode . ' was passed over.');
            } catch (DriveServiceConflictException $exception) {
                $this->assertSame($reasonCode, $exception->reasonCode);
                $this->assertSame(409, $exception->serviceStatus);
            }
            $this->assertCount(1, $this->requests, $reasonCode . ' is no reason to retry');
        }
    }

    public function testASinglePutOnACompletedBlobIsAnUploadCompletedConflict(): void
    {
        $this->assertSame('UPLOAD_COMPLETED', DriveServiceConflictException::REASON_UPLOAD_COMPLETED);
        $driveServiceClient = $this->buildClient(new MockResponse((string)json_encode(['error' => 'The blob is no longer uploading.', 'reasonCode' => 'UPLOAD_COMPLETED']), ['http_code' => 409]));
        try {
            $driveServiceClient->sendBytes('PUT', '/drive-content/blobs/5', 'hello', 'upload-token');
            $this->fail('UPLOAD_COMPLETED was passed over.');
        } catch (DriveServiceConflictException $exception) {
            $this->assertSame(DriveServiceConflictException::REASON_UPLOAD_COMPLETED, $exception->reasonCode);
            $this->assertSame(409, $exception->serviceStatus);
        }
        $this->assertCount(1, $this->requests, 'UPLOAD_COMPLETED is no reason to retry');
    }

    public function testAnUnknownRouteOrMethodIsNoNodeNotFound(): void
    {
        $driveServiceClient = $this->buildClient(
            new MockResponse('{"error":"The route does not exist."}', ['http_code' => 404]),
            new MockResponse('{"error":"The route does not take the method PATCH."}', ['http_code' => 405, 'response_headers' => ['Allow' => 'GET, POST']]),
            new MockResponse('<html>Not Found</html>', ['http_code' => 404, 'response_headers' => ['Content-Type' => 'text/html']]),
            new MockResponse('{"error":"Node 3 was not found."}', ['http_code' => 404])
        );
        $driveCallContext = DriveCallContext::forSystem('test');
        foreach ([
            ['GET', '/spaces/4/unknown', DriveServiceProtocolException::REASON_ROUTE_NOT_FOUND, 404],
            ['PATCH', '/nodes/3', DriveServiceProtocolException::REASON_METHOD_NOT_ALLOWED, 405],
            ['GET', '/nodes/3', DriveServiceProtocolException::REASON_ROUTE_NOT_FOUND, 404],
        ] as [$method, $path, $reasonCode, $status]) {
            try {
                $driveServiceClient->requestJson($method, $path, [], null, null, $driveCallContext);
                $this->fail($status . ' expected');
            } catch (DriveServiceProtocolException $exception) {
                $this->assertNotInstanceOf(DriveServiceNotFoundException::class, $exception);
                $this->assertSame($reasonCode, $exception->reasonCode);
                $this->assertSame($status, $exception->serviceStatus);
            }
        }
        $this->expectException(DriveServiceNotFoundException::class);
        $driveServiceClient->requestJson('GET', '/nodes/3', [], null, null, $driveCallContext);
    }

    public function testARefusalNamesTheReleaseOfTheService(): void
    {
        $driveServiceClient = $this->buildClient(new MockResponse('{"error":"Locked.","reasonCode":"NODE_LOCKED_BY_TRANSFER"}', ['http_code' => 409, 'response_headers' => ['X-App-Release' => '2026.12.02-f5be392']]));
        try {
            $driveServiceClient->requestJson('POST', '/nodes/3/trash', [], null, 'op-x', DriveCallContext::forSystem('test'));
            $this->fail('409 expected');
        } catch (DriveServiceConflictException $exception) {
            $this->assertSame('2026.12.02-f5be392', $exception->serviceRelease);
            $this->assertStringContainsString('drive service release 2026.12.02-f5be392', $exception->getMessage());
        }
        $driveServiceClient = $this->buildClient(new MockResponse('{"error":"x"}', ['http_code' => 400, 'response_headers' => ['X-App-Release' => "evil\nvalue <script>?token=abc"]]));
        try {
            $driveServiceClient->requestJson('GET', '/nodes/3', [], null, null, DriveCallContext::forSystem('test'));
            $this->fail('400 expected');
        } catch (DriveServiceBadRequestException $exception) {
            $this->assertNull($exception->serviceRelease, 'a release that is no plain version is not taken');
        }
    }

    public function testALargeContextIsRegisteredFirstAndTheCallSendsItsId(): void
    {
        $driveServiceClient = $this->buildClient(
            new MockResponse('{"contextId":"ctx-1","expiresAt":null}', ['http_code' => 200]),
            new MockResponse('{"ok":true}', ['http_code' => 200])
        );
        $driveCallContext = new DriveCallContext();
        $driveCallContext->principalKey = 'account:1';
        $driveScopeGrant = DriveScopeGrant::create(array_map(static fn(int $index): string => 'worldFiles:' . (1_000_000 + $index), range(1, 400)), ['READ']);
        $driveCallContext->scopeGrants->add($driveScopeGrant);
        $driveServiceClient->requestJson('GET', '/spaces/list', [], null, null, $driveCallContext);
        $this->assertSame('http://drive.test/api/drive/contexts', $this->requests[0]['url']);
        $registeredJws = json_decode($this->requests[0]['body'], true)['context'];
        $this->assertSame(hash('sha256', 'GET /api/drive/spaces/list'), DriveCallContextSigner::decodePayload($registeredJws)['cb']);
        $this->assertSame('ctx-1', $this->requests[1]['headers']['x-drive-context-id']);
        $this->assertArrayNotHasKey('x-drive-context', $this->requests[1]['headers']);
    }

    public function testBytesGoWithTheTokenAndTheCredentialButNoContext(): void
    {
        $driveServiceClient = $this->buildClient(new MockResponse('{"etag":"\"abc\""}', ['http_code' => 200]));
        $driveServiceResponse = $driveServiceClient->sendBytes('PUT', '/drive-content/uploads/parts/2', 'hello', 'upload-token');
        $request = $this->requests[0];
        $this->assertSame('http://drive.test/drive-content/uploads/parts/2', $request['url']);
        $this->assertSame('upload-token', $request['headers']['x-drive-token']);
        $this->assertSame('Bearer secret-credential', $request['headers']['authorization']);
        $this->assertSame('5', $request['headers']['content-length']);
        $this->assertArrayNotHasKey('x-drive-context', $request['headers']);
        $this->assertSame('"abc"', $driveServiceResponse->get('etag'));
    }

    public function testNoExceptionCarriesAUrlOrItsQuery(): void
    {
        $driveServiceClient = $this->buildClient();
        $driveServiceClient->setHttpClient(new MockHttpClient(static function (): never {
            throw new TransportException('Could not resolve host: drive.test for "http://drive.test/drive-content/blobs/5?token=SECRET-TOKEN"');
        }));
        try {
            $driveServiceClient->sendBytes('PUT', '/drive-content/blobs/5?token=SECRET-TOKEN', 'x', 'upload-token');
            $this->fail('An unreachable service was passed over.');
        } catch (DriveServiceUnavailableException $exception) {
            $this->assertSame('SERVICE_UNREACHABLE', $exception->reasonCode);
            $this->assertStringNotContainsString('SECRET-TOKEN', $exception->getMessage());
            $this->assertStringNotContainsString('http://', $exception->getMessage());
            $this->assertStringNotContainsString('?', $exception->getMessage());
            $this->assertNull($exception->getPrevious(), 'the transport exception (URL in its message) is not chained');
        }

        $unavailableAnswer = '{"error":"Upstream https://gw.internal/x?token=SECRET-TOKEN timed out at /drive-content/y?token=SECRET-TOKEN"}';
        $driveServiceClient = $this->buildClient(...array_fill(0, 3, new MockResponse($unavailableAnswer, ['http_code' => 503])));
        try {
            $driveServiceClient->requestJson('GET', '/healthz', [], null, null, DriveCallContext::forSystem('test'));
            $this->fail('A 503 was passed over.');
        } catch (DriveServiceUnavailableException $exception) {
            $this->assertStringNotContainsString('SECRET-TOKEN', $exception->getMessage());
            $this->assertStringNotContainsString('https://', $exception->getMessage());
        }

        $this->assertSame('failed for [url]: reset', DriveServiceClient::removeUrlsFromMessage('failed for "https://a.test/p?token=x": reset'));
        $this->assertSame('PUT /drive-content/blobs/5 refused', DriveServiceClient::removeUrlsFromMessage('PUT /drive-content/blobs/5?token=abc&x=1 refused'));
        $this->assertSame('no url here', DriveServiceClient::removeUrlsFromMessage('no url here'));
    }

    public function testAServiceUrlBelowABasePathGoesBackToTheServiceWithTheBaseOnce(): void
    {
        $driveServiceClient = $this->buildClient(new MockResponse('{}', ['http_code' => 200]), new MockResponse('{}', ['http_code' => 200]), new MockResponse('{}', ['http_code' => 200]));
        $driveServiceClient->setSettings(['url' => 'https://rc.test/drive-svc/', 'credential' => 'secret-credential', 'maxAttempts' => 1, 'transientRefusalWaitSeconds' => 0]);
        $keyPair = sodium_crypto_sign_keypair();
        $driveServiceClient->setDriveCallContextSigner(new DriveCallContextSigner('host-1', 'key-1', sodium_crypto_sign_secretkey($keyPair)));
        $runnerUrl = $driveServiceClient->buildRunnerUrl('/drive-content/workingCopies/blobs/5/content');
        $this->assertSame('https://rc.test/drive-svc/drive-content/workingCopies/blobs/5/content', $runnerUrl, 'without runnerBaseUrl the runner calls the service base');
        $driveServiceClient->sendBytes('PUT', $runnerUrl, 'x', 'wc-token');
        $this->assertSame('https://rc.test/drive-svc/drive-content/workingCopies/blobs/5/content', $this->requests[0]['url'], 'the base path is put before the path exactly once');
        $driveServiceClient->sendBytes('PUT', '/drive-content/workingCopies/blobs/5/parts/1', 'x', 'wc-token');
        $this->assertSame('https://rc.test/drive-svc/drive-content/workingCopies/blobs/5/parts/1', $this->requests[1]['url']);
        $driveServiceClient->requestJson('GET', 'https://rc.test/drive-svc/api/drive/spaces/3', [], null, null, DriveCallContext::forSystem('test'));
        $this->assertSame('https://rc.test/drive-svc/api/drive/spaces/3', $this->requests[2]['url']);
        $payload = DriveCallContextSigner::decodePayload($this->requests[2]['headers']['x-drive-context']);
        $this->assertSame(hash('sha256', 'GET /api/drive/spaces/3'), $payload['cb'], 'the context binds the path relative to the service');
    }

    public function testRunnerUrlsUseTheRunnerBaseAndComeBackToTheServiceBase(): void
    {
        $driveServiceClient = $this->buildClient(new MockResponse('{}', ['http_code' => 200]));
        $driveServiceClient->setSettings(['url' => 'https://rc.test/drive-svc', 'runnerBaseUrl' => 'http://drive-gateway.sandbox.internal/drive', 'credential' => 'secret-credential', 'maxAttempts' => 1, 'transientRefusalWaitSeconds' => 0]);
        $this->assertSame('http://drive-gateway.sandbox.internal/drive', $driveServiceClient->getRunnerBaseUrl());
        $runnerUrl = $driveServiceClient->buildRunnerUrl('/drive-content/workingCopies/blobs/5/complete');
        $this->assertSame('http://drive-gateway.sandbox.internal/drive/drive-content/workingCopies/blobs/5/complete', $runnerUrl);
        $this->assertSame('https://rc.test/drive-svc/drive-content/x', $driveServiceClient->buildServiceUrl('/drive-content/x'));
        $driveServiceClient->sendBytes('POST', $runnerUrl, '{}', 'wc-token');
        $this->assertSame('https://rc.test/drive-svc/drive-content/workingCopies/blobs/5/complete', $this->requests[0]['url'], 'the host itself calls the service base');
        $this->assertSame('CLOUDDRIVE_RUNNER_URL', DriveServiceClient::ENVIRONMENT_VARIABLES['runnerBaseUrl']);
    }

    public function testTheHttpClientCarriesExtraHeadersAndTheClientCertificate(): void
    {
        $driveServiceClient = new DriveServiceClient();
        $this->assertSame([], $driveServiceClient->buildHttpClientOptions(), 'nothing configured: no options');
        $driveServiceClient->setSettings(['extraHeaders' => '{"X-Gateway-Key":"gw-value","X-Tenant":"rc"}', 'clientCertificatePath' => '/etc/drive/client.crt', 'clientKeyPath' => '/etc/drive/client.key']);
        $this->assertSame([
            'headers' => ['X-Gateway-Key' => 'gw-value', 'X-Tenant' => 'rc'],
            'local_cert' => '/etc/drive/client.crt',
            'local_pk' => '/etc/drive/client.key',
        ], $driveServiceClient->buildHttpClientOptions());
        $driveServiceClient->setSettings(['extraHeaders' => ['X-Gateway-Key' => 'gw-value']]);
        $this->assertSame(['headers' => ['X-Gateway-Key' => 'gw-value']], $driveServiceClient->buildHttpClientOptions(), 'an array in the config file works too');
        $driveServiceClient->setSettings(['extraHeaders' => '{"X-Gateway-Key": SECRET-VALUE']);
        try {
            $driveServiceClient->buildHttpClientOptions();
            $this->fail('Broken extra headers were taken.');
        } catch (DriveServiceUnavailableException $exception) {
            $this->assertSame('SERVICE_NOT_CONFIGURED', $exception->reasonCode);
            $this->assertStringNotContainsString('SECRET-VALUE', $exception->getMessage(), 'header values are never logged');
        }
        $this->assertArrayNotHasKey('extraHeaders', DriveServiceClient::ENVIRONMENT_VARIABLES, 'a setting, never read from the environment');
        $this->assertSame('CLOUDDRIVE_SERVER_CLIENT_CERT_FILE', DriveServiceClient::ENVIRONMENT_VARIABLES['clientCertificatePath']);
        $this->assertSame('CLOUDDRIVE_SERVER_CLIENT_KEY_FILE', DriveServiceClient::ENVIRONMENT_VARIABLES['clientKeyPath']);
    }

    public function testASecretHeaderValueComesFromTheEnvironmentVariableItsSettingNames(): void
    {
        $driveServiceClient = new DriveServiceClient();
        $_ENV['TEST_DRIVE_GATEWAY_TOKEN'] = 'gateway-secret';
        try {
            $driveServiceClient->setSettings(['extraHeaders' => ['X-Tenant' => 'example'], 'extraHeaderEnvironmentVariables' => ['X-Gateway-Token' => 'TEST_DRIVE_GATEWAY_TOKEN']]);
            $this->assertSame(['headers' => ['X-Tenant' => 'example', 'X-Gateway-Token' => 'gateway-secret']], $driveServiceClient->buildHttpClientOptions());
            unset($_ENV['TEST_DRIVE_GATEWAY_TOKEN']);
            try {
                $driveServiceClient->buildHttpClientOptions();
                $this->fail('A header without its value was sent.');
            } catch (DriveServiceUnavailableException $exception) {
                $this->assertSame('SERVICE_NOT_CONFIGURED', $exception->reasonCode);
                $this->assertStringContainsString('TEST_DRIVE_GATEWAY_TOKEN', $exception->getMessage());
            }
        } finally {
            unset($_ENV['TEST_DRIVE_GATEWAY_TOKEN']);
        }
    }

    public function testSecretsAndPlatformValuesAreReadFromTheEnvironmentOnly(): void
    {
        $this->assertSame([
            'url' => 'CLOUDDRIVE_SERVER_URL',
            'credential' => 'CLOUDDRIVE_SERVER_API_KEY',
            'contextKeyId' => 'CLOUDDRIVE_CONTEXT_KEY_ID',
            'contextSigningKey' => 'CLOUDDRIVE_CONTEXT_PRIVATE_KEY',
            'runnerBaseUrl' => 'CLOUDDRIVE_RUNNER_URL',
            'clientCertificatePath' => 'CLOUDDRIVE_SERVER_CLIENT_CERT_FILE',
            'clientKeyPath' => 'CLOUDDRIVE_SERVER_CLIENT_KEY_FILE',
        ], DriveServiceClient::ENVIRONMENT_VARIABLES);
        $driveServiceClient = new class extends DriveServiceClient {
            /** @param array<string, mixed> $configuredSettings stands in for `CloudDrive.settings.service` */
            public function useConfiguredSettings(array $configuredSettings): void
            {
                $this->settings = $configuredSettings;
                $this->settingsAreReplaced = false;
            }
        };
        $driveServiceClient->useConfiguredSettings(['url' => 'http://from-the-config-file.test', 'hostId' => 'example-host']);
        $_ENV['CLOUDDRIVE_SERVER_URL'] = 'http://drive.internal:8080';
        try {
            $this->assertSame('http://drive.internal:8080', $driveServiceClient->getSetting('url'));
            $this->assertSame('example-host', $driveServiceClient->getSetting('hostId'), 'a setting comes from the config file');
            $_ENV['CLOUDDRIVE_SERVER_URL'] = '';
            $this->assertNull($driveServiceClient->getSetting('url'), 'an empty variable is no value, and the config file is never read for it');
        } finally {
            unset($_ENV['CLOUDDRIVE_SERVER_URL']);
        }
    }

    public function testTheCurrentContextIsSystemWhenTheRightsAreOffAndInsideRunAsSystem(): void
    {
        $driveCallContextsService = new DriveCallContextsService();
        $previousState = DBEntity::getApplyRightsRestrictions();
        DBEntity::setApplyRightsRestrictions(false);
        try {
            $this->assertSame('system:host', $driveCallContextsService->buildCurrentCallContext()->principalKey);
        } finally {
            DBEntity::setApplyRightsRestrictions($previousState);
        }
        $insideJob = $driveCallContextsService->runAsSystem('customer-files-purge', fn(): DriveCallContext => $driveCallContextsService->buildCurrentCallContext());
        $this->assertSame('SYSTEM', $insideJob->mode);
        $this->assertSame('system:customer-files-purge', $insideJob->principalKey);
        $sharedContext = new DriveCallContext();
        $sharedContext->audience = DriveCallContext::AUDIENCE_SHARED;
        $insideContext = $driveCallContextsService->runWithContext($sharedContext, fn(): DriveCallContext => $driveCallContextsService->buildCurrentCallContext());
        $this->assertSame('SHARED', $insideContext->audience);
        $this->assertNotSame($sharedContext, $insideContext);
        $this->assertSame('INTERNAL', $driveCallContextsService->getCurrentAudience());
        $audienceInside = $driveCallContextsService->runWithAudience('SHARED', fn(): string => $driveCallContextsService->getCurrentAudience());
        $this->assertSame('SHARED', $audienceInside);
        $systemInsideOperator = $driveCallContextsService->runWithContext($sharedContext, fn(): DriveCallContext => $driveCallContextsService->runAsSystem('external-drive', fn(): DriveCallContext => $driveCallContextsService->buildCurrentCallContext()));
        $this->assertSame('system:external-drive', $systemInsideOperator->principalKey);
        $this->assertSame('SHARED', $systemInsideOperator->audience);
        $operatorInsideSystem = $driveCallContextsService->runAsSystem('job', fn(): DriveCallContext => $driveCallContextsService->runWithContext($sharedContext, fn(): DriveCallContext => $driveCallContextsService->buildCurrentCallContext()));
        $this->assertSame('USER', $operatorInsideSystem->mode);
    }
}
