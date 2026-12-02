<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Core;

use DDD\Domain\CloudDrive\Entities\Contexts\DriveCallContext;
use DDD\Domain\CloudDrive\Services\DriveCallContextsService;
use DDD\Domain\CloudDrive\Services\Remote\DriveCallContextSigner;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceClient;
use DDD\Infrastructure\Services\DDDService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Client services without a server: the shared {@see DriveServiceClient} answers from a queue of mock responses and
 * records every request (method, URL, lower-case headers, body). Every call runs as SYSTEM unless a test sets a context.
 */
abstract class DriveClientServicesTestCase extends TestCase
{
    /** @var array<int, array{method: string, url: string, headers: array<string, string>, body: string}> */
    protected array $requests = [];

    /** @var MockResponse[] */
    protected array $responseQueue = [];

    protected function setUp(): void
    {
        parent::setUp();
        $_ENV['LAZYLOAD_DEFAULT_REPO_TYPE'] ??= 'DB';
        $this->requests = [];
        $this->responseQueue = [];
        $driveServiceClient = static::getDriveServiceClient();
        $driveServiceClient->setSettings(['url' => 'http://drive.test', 'credential' => 'secret-credential', 'maxAttempts' => 1, 'retryBaseDelayMilliseconds' => 1]);
        $driveServiceClient->setHttpClient(new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $headers = [];
            foreach ($options['headers'] ?? [] as $headerLine) {
                [$name, $value] = explode(': ', $headerLine, 2);
                $headers[strtolower($name)] = $value;
            }
            $body = $options['body'] ?? '';
            $this->requests[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => is_string($body) ? $body : ''];
            return array_shift($this->responseQueue) ?? new MockResponse('{}', ['http_code' => 200]);
        }));
        $keyPair = sodium_crypto_sign_keypair();
        $driveServiceClient->setDriveCallContextSigner(new DriveCallContextSigner('host-1', 'key-1', sodium_crypto_sign_secretkey($keyPair)));
    }

    protected function tearDown(): void
    {
        static::getDriveServiceClient()->setHttpClient(null);
        static::getDriveServiceClient()->setDriveCallContextSigner(null);
        parent::tearDown();
    }

    /** Queues JSON answers in order */
    protected function queueJson(string ...$jsonBodies): void
    {
        foreach ($jsonBodies as $jsonBody) {
            $this->responseQueue[] = new MockResponse($jsonBody, ['http_code' => 200, 'response_headers' => ['Content-Type' => 'application/json']]);
        }
    }

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    protected function asSystem(callable $callback): mixed
    {
        /** @var DriveCallContextsService $driveCallContextsService */
        $driveCallContextsService = DDDService::instance()->getService(DriveCallContextsService::class);
        return $driveCallContextsService->runWithContext(DriveCallContext::forSystem('unit-test'), $callback);
    }

    /** The path and query of a recorded request, without the host */
    protected function findRequestPath(int $requestIndex): string
    {
        return (string)substr($this->requests[$requestIndex]['url'], strlen('http://drive.test'));
    }

    /** @return array<string, mixed> the JSON body of a recorded request */
    protected function findRequestBody(int $requestIndex): array
    {
        return (array)json_decode($this->requests[$requestIndex]['body'], true);
    }

    public static function getDriveServiceClient(): DriveServiceClient
    {
        /** @var DriveServiceClient $driveServiceClient */
        $driveServiceClient = DDDService::instance()->getService(DriveServiceClient::class);
        return $driveServiceClient;
    }
}
