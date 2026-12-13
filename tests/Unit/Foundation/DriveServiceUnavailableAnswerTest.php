<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Foundation;

use DDD\DDDBundle;
use DDD\Domain\CloudDrive\Entities\Contexts\DriveCallContext;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceUnavailableException;
use DDD\Domain\CloudDrive\Exceptions\DriveTenantUnavailableException;
use DDD\Domain\CloudDrive\Services\Remote\DriveCallContextSigner;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceClient;
use DDD\Infrastructure\Exceptions\InternalErrorException;
use DDD\Infrastructure\Exceptions\ServiceUnavailableException;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\IssuesLogService;
use DDD\Symfony\EventListeners\IssuesCaptureSubscriber;
use DDD\Tests\CloudDrive\Unit\Feed\RecordingIssuesLogService;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use ReflectionProperty;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Throwable;

/**
 * The unavailable answers of the client on the host's routes: a 503 (never a 500), `Retry-After` passed on from a
 * service's 429 / 503, and a missing configuration of this host as a setup step (one WARNING line, no CRITICAL issue).
 */
class DriveServiceUnavailableAnswerTest extends TestCase
{
    protected RecordingIssuesLogService $issuesLogService;

    /** @var object[] */
    protected array $containerInstancesBefore = [];

    protected function setUp(): void
    {
        parent::setUp();
        // a recording issues log that, like the real one, logs a throwable only once
        $this->issuesLogService = new class extends RecordingIssuesLogService {
            public function logThrowable(
                Throwable $throwable,
                string $level = LogLevel::ERROR,
                array $additionalContext = [],
                bool $includeFullStackTrace = false,
                string $section = self::LOG_MESSAGE_SECTION_HTTP,
            ): void {
                if (static::wasLogged($throwable)) {
                    return;
                }
                static::markLogged($throwable);
                parent::logThrowable($throwable, $level, $additionalContext, $includeFullStackTrace, $section);
            }
        };
        $container = (new ReflectionProperty(DDDBundle::class, 'defaultContainer'))->getValue();
        $testInstancesProperty = new ReflectionProperty($container, 'testInstances');
        $this->containerInstancesBefore = $testInstancesProperty->getValue($container);
        $instances = [
            IssuesLogService::class => $this->issuesLogService,
            DDDService::instance()->getContainerServiceClassNameForClass(IssuesLogService::class) ?? IssuesLogService::class => $this->issuesLogService,
        ];
        $testInstancesProperty->setValue($container, $instances + $this->containerInstancesBefore);
        (new ReflectionProperty(DriveServiceClient::class, 'loggedNotConfiguredMessages'))->setValue(null, []);
    }

    protected function tearDown(): void
    {
        $container = (new ReflectionProperty(DDDBundle::class, 'defaultContainer'))->getValue();
        (new ReflectionProperty($container, 'testInstances'))->setValue($container, $this->containerInstancesBefore);
        (new ReflectionProperty(DriveServiceClient::class, 'loggedNotConfiguredMessages'))->setValue(null, []);
        parent::tearDown();
    }

    public function testAMissingConfigurationAnswers503AndIsLoggedOnceAsWarningNeverAsCriticalIssue(): void
    {
        $driveServiceClient = new DriveServiceClient();
        $driveServiceClient->setSettings(['url' => 'http://drive.test']);
        $exceptions = [];
        for ($attempt = 0; $attempt < 3; $attempt++) {
            try {
                $driveServiceClient->requestJson('GET', '/spaces/5', [], null, null, DriveCallContext::forSystem('test'));
                self::fail('A missing credential must be refused.');
            } catch (DriveServiceUnavailableException $exception) {
                $exceptions[] = $exception;
            }
        }
        $exception = $exceptions[0];
        self::assertSame(DriveServiceUnavailableException::REASON_SERVICE_NOT_CONFIGURED, $exception->reasonCode);
        self::assertTrue($exception->isServiceNotConfigured());
        self::assertInstanceOf(ServiceUnavailableException::class, $exception);
        self::assertNotInstanceOf(InternalErrorException::class, $exception);
        self::assertSame(503, $exception->getCode(), 'the host routes answer 503, not 500');
        self::assertSame([], $exception->getResponseHeaders(), 'a setup step has no Retry-After');

        self::assertCount(1, $this->issuesLogService->recordedThrowables, 'once per process and message, not per request');
        self::assertSame(LogLevel::WARNING, $this->issuesLogService->recordedThrowables[0]['level']);
        self::assertSame($exception, $this->issuesLogService->recordedThrowables[0]['throwable']);

        // the uncaught exception on a host route: the issues capture sees every occurrence as logged
        $issuesCaptureSubscriber = new IssuesCaptureSubscriber($this->issuesLogService);
        foreach ($exceptions as $uncaughtException) {
            self::assertTrue(IssuesLogService::wasLogged($uncaughtException));
            self::assertSame(503, $issuesCaptureSubscriber->getHttpStatus($uncaughtException));
            $issuesCaptureSubscriber->onKernelException(new ExceptionEvent(
                $this->createMock(HttpKernelInterface::class),
                Request::create('/api/admin/common/cloudDrive/spaces/list'),
                HttpKernelInterface::MAIN_REQUEST,
                $uncaughtException
            ));
        }
        self::assertCount(1, $this->issuesLogService->recordedThrowables, 'no CRITICAL line from the capture');
    }

    public function testAServiceRefusalWithRetryAfterAnswers503WithThatRetryAfter(): void
    {
        foreach ([
            [503, '{"error":"The tenant is not available right now.","reasonCode":"TENANT_UNAVAILABLE"}', '30', DriveTenantUnavailableException::class, ['Retry-After' => '30']],
            [503, '', '7', DriveServiceUnavailableException::class, ['Retry-After' => '7']],
            [429, '{"error":"Too many requests.","reasonCode":"TOO_MANY_REQUESTS"}', '12', DriveServiceUnavailableException::class, ['Retry-After' => '12']],
            // a busy or restarting service without its own Retry-After: the client's default hint
            [502, '', 'soon', DriveServiceUnavailableException::class, ['Retry-After' => (string)DriveServiceClient::DEFAULT_TRANSIENT_REFUSAL_RETRY_AFTER_SECONDS]],
            [403, '{"error":"Transfer credential.","reasonCode":"TRANSFER_CREDENTIAL"}', '5', DriveServiceUnavailableException::class, []],
        ] as [$statusCode, $body, $retryAfter, $exceptionClass, $expectedHeaders]) {
            $driveServiceClient = new DriveServiceClient();
            $driveServiceClient->setSettings(['url' => 'http://drive.test', 'credential' => 'secret-credential', 'maxAttempts' => 1, 'transientRefusalWaitSeconds' => 0, 'retryBaseDelayMilliseconds' => 1]);
            $driveServiceClient->setDriveCallContextSigner(new DriveCallContextSigner('host-1', 'key-1', sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair())));
            $driveServiceClient->setHttpClient(new MockHttpClient(new MockResponse($body, ['http_code' => $statusCode, 'response_headers' => ['Retry-After' => $retryAfter, 'Content-Type' => 'application/json']])));
            try {
                $driveServiceClient->requestJson('POST', '/cards', [], [], null, DriveCallContext::forSystem('test'));
                self::fail($statusCode . ' must be refused.');
            } catch (DriveServiceUnavailableException $exception) {
                self::assertInstanceOf($exceptionClass, $exception, (string)$statusCode);
                self::assertSame(503, $exception->getCode(), $statusCode . ' answers 503 on the host routes');
                self::assertSame($expectedHeaders, $exception->getResponseHeaders(), (string)$statusCode);
                self::assertFalse(IssuesLogService::wasLogged($exception), 'a refusal of the service stays for the capture');
            }
        }
        self::assertSame([], $this->issuesLogService->recordedThrowables);
    }
}
