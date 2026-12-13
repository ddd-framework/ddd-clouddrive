<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents\Support;

use Closure;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceClient;
use DDD\Infrastructure\Services\DDDService;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * A drive service answered in memory: every request of {@see DriveServiceClient} is recorded (method, path, query,
 * headers, body) and answered by `$responder(method, path, body)` → [status, JSON-able body]. Install it in setUp,
 * {@see uninstall()} it in tearDown.
 */
class RecordingDriveService
{
    /** @var array<int, array{method: string, path: string, query: string, headers: array<string, string>, body: string}> */
    public array $requests = [];

    /** @param Closure(string, string, string): array{0: int, 1: mixed} $responder */
    public function __construct(public Closure $responder)
    {
    }

    public function install(): void
    {
        $signingKeyPair = sodium_crypto_sign_keypair();
        $driveServiceClient = static::getDriveServiceClient();
        $driveServiceClient->setSettings([
            'url' => 'http://drive.test',
            'credential' => 'test-credential',
            'hostId' => 'unit-test',
            'contextKeyId' => 'unit-key',
            'contextSigningKey' => base64_encode(sodium_crypto_sign_secretkey($signingKeyPair)),
            'maxAttempts' => 1, 'transientRefusalWaitSeconds' => 0,
            'timeoutSeconds' => 5,
        ]);
        $driveServiceClient->setHttpClient(new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $urlParts = parse_url($url);
            $body = static::readBody($options['body'] ?? '');
            $headers = [];
            foreach ($options['headers'] ?? [] as $headerLine) {
                [$headerName, $headerValue] = array_pad(explode(':', (string)$headerLine, 2), 2, '');
                $headers[strtolower(trim($headerName))] = trim($headerValue);
            }
            $path = (string)($urlParts['path'] ?? '');
            $this->requests[] = ['method' => $method, 'path' => $path, 'query' => (string)($urlParts['query'] ?? ''), 'headers' => $headers, 'body' => $body];
            [$status, $answer] = ($this->responder)($method, $path, $body);
            return new MockResponse(is_string($answer) ? $answer : (string)json_encode($answer), ['http_code' => $status, 'response_headers' => ['content-type' => 'application/json']]);
        }));
    }

    public function uninstall(): void
    {
        static::getDriveServiceClient()->setHttpClient(null);
        static::getDriveServiceClient()->setSettings([]);
    }

    /** @return string[] `<METHOD> <path>` of every request, in order */
    public function listCalls(): array
    {
        return array_map(static fn(array $request): string => $request['method'] . ' ' . $request['path'], $this->requests);
    }

    public static function readBody(mixed $body): string
    {
        if (is_string($body)) {
            return $body;
        }
        if (is_resource($body)) {
            return (string)stream_get_contents($body);
        }
        if ($body instanceof Closure) {
            $content = '';
            while (($chunk = $body(65536)) !== '') {
                $content .= $chunk;
            }
            return $content;
        }
        if (is_iterable($body)) {
            $content = '';
            foreach ($body as $chunk) {
                $content .= $chunk;
            }
            return $content;
        }
        return '';
    }

    public static function getDriveServiceClient(): DriveServiceClient
    {
        /** @var DriveServiceClient $driveServiceClient */
        $driveServiceClient = DDDService::instance()->getService(DriveServiceClient::class);
        return $driveServiceClient;
    }
}
