<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Foundation;

use DDD\Domain\CloudDrive\Entities\Contexts\DriveCallContext;
use DDD\Domain\CloudDrive\Entities\Remote\DriveServiceCall;
use DDD\Domain\CloudDrive\Entities\Remote\DriveServiceCalls;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceBadRequestException;
use DDD\Domain\CloudDrive\Services\Remote\DriveCallContextSigner;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Calls sent side by side: every first attempt of a window goes out before any answer is read, an answer of 300 and
 * above takes the full way of one call once more under the same operation key, and each call keeps its own answer or
 * failure
 */
class DriveServiceCallsSideBySideTest extends TestCase
{
    /** @var string[] `<method> <path> <operation key>` of every request, in the order they went out */
    protected array $sentRequests = [];

    /** @var array<string, MockResponse[]> the answers of each path, in order */
    protected array $answersByPath = [];

    protected function buildClient(): WaitRecordingDriveServiceClient
    {
        $driveServiceClient = new WaitRecordingDriveServiceClient();
        $driveServiceClient->setSettings(['url' => 'http://drive.test', 'credential' => 'secret-credential', 'maxAttempts' => 2, 'transientRefusalWaitSeconds' => 0, 'retryBaseDelayMilliseconds' => 1]);
        $driveServiceClient->setHttpClient(new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $path = (string)parse_url($url, PHP_URL_PATH);
            $operationKey = '';
            foreach ($options['headers'] ?? [] as $headerLine) {
                if (stripos((string)$headerLine, 'X-Drive-Operation-Key:') === 0) {
                    $operationKey = trim(substr((string)$headerLine, strlen('X-Drive-Operation-Key:')));
                }
            }
            $this->answersByPath[$path] ??= [];
            $this->sentRequests[] = $method . ' ' . $path . ' ' . $operationKey;
            return array_shift($this->answersByPath[$path]) ?? new MockResponse('{"ok":true}', ['http_code' => 200]);
        }));
        $driveServiceClient->setDriveCallContextSigner(new DriveCallContextSigner('host-1', 'key-1', sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair())));
        return $driveServiceClient;
    }

    public function testEachCallKeepsItsAnswerAndARefusedFirstAttemptIsSentAgainUnderItsKey(): void
    {
        $driveServiceClient = $this->buildClient();
        $this->answersByPath = [
            '/api/drive/spaces/1/copies' => [new MockResponse('{"driveNode":null,"isConflict":false,"name":"a"}', ['http_code' => 200])],
            '/api/drive/spaces/2/copies' => [
                new MockResponse('{"error":"busy","reasonCode":"TOO_MANY_REQUESTS"}', ['http_code' => 503, 'response_headers' => ['Retry-After' => '0']]),
                new MockResponse('{"name":"b"}', ['http_code' => 200]),
            ],
            '/api/drive/spaces/3/copies' => [
                new MockResponse('{"error":"no such folder"}', ['http_code' => 400]),
                new MockResponse('{"error":"no such folder"}', ['http_code' => 400]),
            ],
        ];
        $driveServiceCalls = new DriveServiceCalls();
        foreach ([1, 2, 3] as $spaceId) {
            $driveServiceCall = DriveServiceCall::create('POST', '/spaces/' . $spaceId . '/copies', ['name' => 'x']);
            $driveServiceCalls->add($driveServiceCall);
        }

        $driveServiceClient->requestJsonSideBySide($driveServiceCalls, 4, DriveCallContext::forSystem('test'));

        [$firstCall, $secondCall, $thirdCall] = $driveServiceCalls->getElements();
        self::assertSame('a', $firstCall->response?->get('name'));
        self::assertSame('b', $secondCall->response?->get('name'), 'the busy answer took the full way once more');
        self::assertNull($thirdCall->response);
        self::assertInstanceOf(DriveServiceBadRequestException::class, $thirdCall->failure);
        self::assertStringStartsWith('POST /api/drive/spaces/1/copies ', $this->sentRequests[0]);
        self::assertStringStartsWith('POST /api/drive/spaces/2/copies ', $this->sentRequests[1]);
        self::assertStringStartsWith('POST /api/drive/spaces/3/copies ', $this->sentRequests[2], 'the three first attempts went out before any second one');
        $sentAgainForTheSecond = array_values(array_filter($this->sentRequests, static fn(string $sentRequest): bool => str_starts_with($sentRequest, 'POST /api/drive/spaces/2/copies ')));
        self::assertCount(2, $sentAgainForTheSecond);
        self::assertNotSame('POST /api/drive/spaces/2/copies ', $sentAgainForTheSecond[0], 'a mutating call carries an operation key');
        self::assertSame($sentAgainForTheSecond[0], $sentAgainForTheSecond[1], 'sent again under the same operation key');
    }

    public function testAWindowOfOneSendsTheCallsOneAfterTheOther(): void
    {
        $driveServiceClient = $this->buildClient();
        $driveServiceCalls = new DriveServiceCalls();
        foreach ([1, 2] as $spaceId) {
            $driveServiceCall = DriveServiceCall::create('POST', '/spaces/' . $spaceId . '/copies', ['name' => 'x']);
            $driveServiceCalls->add($driveServiceCall);
        }

        $driveServiceClient->requestJsonSideBySide($driveServiceCalls, 1, DriveCallContext::forSystem('test'));

        self::assertCount(2, $this->sentRequests);
        foreach ($driveServiceCalls->getElements() as $driveServiceCall) {
            self::assertTrue($driveServiceCall->response?->get('ok'));
        }
    }

    public function testAFirstAttemptAnswered500SendsTheRestOfTheCallsOneAtATime(): void
    {
        $driveServiceClient = $this->buildClient();
        $this->answersByPath = [
            '/api/drive/spaces/1/copies' => [new MockResponse('{"error":"deadlock"}', ['http_code' => 500]), new MockResponse('{"name":"one"}', ['http_code' => 200])],
            '/api/drive/spaces/5/copies' => [new MockResponse('{"error":"deadlock"}', ['http_code' => 500]), new MockResponse('{"name":"five"}', ['http_code' => 200])],
        ];
        $driveServiceCalls = new DriveServiceCalls();
        foreach ([1, 2, 3, 4, 5, 6] as $spaceId) {
            $driveServiceCall = DriveServiceCall::create('POST', '/spaces/' . $spaceId . '/copies', ['name' => 'x']);
            $driveServiceCalls->add($driveServiceCall);
        }

        $driveServiceClient->requestJsonSideBySide($driveServiceCalls, 4, DriveCallContext::forSystem('test'));

        $sentPaths = array_map(static fn(string $sentRequest): string => explode(' ', $sentRequest)[1], $this->sentRequests);
        self::assertSame([
            '/api/drive/spaces/1/copies', '/api/drive/spaces/2/copies', '/api/drive/spaces/3/copies', '/api/drive/spaces/4/copies',
            '/api/drive/spaces/1/copies',
            // one at a time from here: the second try of 5 before 6 goes out
            '/api/drive/spaces/5/copies', '/api/drive/spaces/5/copies', '/api/drive/spaces/6/copies',
        ], $sentPaths);
        $calls = $driveServiceCalls->getElements();
        self::assertSame('one', $calls[0]->response?->get('name'));
        self::assertSame('five', $calls[4]->response?->get('name'));
    }
}
