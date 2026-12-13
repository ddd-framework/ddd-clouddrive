<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Foundation;

use DDD\Domain\CloudDrive\Entities\Contexts\DriveCallContext;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceUnavailableException;
use DDD\Domain\CloudDrive\Services\Remote\DriveCallContextSigner;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceClient;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The tenant's request budget of the minute (a 429 `REQUEST_RATE_EXCEEDED`, `X-Drive-Refusal: rate`) is told apart from
 * no free slot, and a process cannot burn it in a loop: its own budget per minute and the ceiling of an operation
 * refuse before anything is sent, naming the routes of the loop.
 */
class DriveRequestBudgetTest extends TestCase
{
    protected int $requestCount = 0;

    /** @param array<string, mixed> $settings */
    protected function buildClient(array $settings, MockResponse ...$responses): WaitRecordingDriveServiceClient
    {
        $this->requestCount = 0;
        $queue = $responses;
        $driveServiceClient = new WaitRecordingDriveServiceClient();
        $driveServiceClient->setSettings($settings + ['url' => 'http://drive.test', 'credential' => 'secret-credential', 'maxAttempts' => 3, 'transientRefusalWaitSeconds' => 0, 'retryBaseDelayMilliseconds' => 1]);
        $driveServiceClient->setHttpClient(new MockHttpClient(function () use (&$queue): MockResponse {
            $this->requestCount++;
            return array_shift($queue) ?? new MockResponse('{"ok":true}', ['http_code' => 200]);
        }));
        $driveServiceClient->setDriveCallContextSigner(new DriveCallContextSigner('host-1', 'key-1', sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair())));
        return $driveServiceClient;
    }

    public function testARateRefusalSaysTheMinuteIsUsedUpAndIsNotRetriedWithinTheCall(): void
    {
        foreach ([
            'the gateway\'s 429' => new MockResponse('{"error":"The request budget of this minute is used up; retry in the next minute.","reasonCode":"REQUEST_RATE_EXCEEDED"}', ['http_code' => 429, 'response_headers' => ['Retry-After' => '40', DriveServiceClient::HEADER_REFUSAL => 'rate']]),
            'the admission\'s 403' => new MockResponse('', ['http_code' => 403, 'response_headers' => ['Retry-After' => '40', DriveServiceClient::HEADER_REFUSAL => 'rate']]),
        ] as $case => $rateAnswer) {
            $driveServiceClient = $this->buildClient(['transientRefusalWaitSeconds' => 20], $rateAnswer);
            try {
                $driveServiceClient->requestJson('GET', '/nodes/5', [], null, null, DriveCallContext::forSystem('test'));
                $this->fail($case . ': the rate refusal must be thrown');
            } catch (DriveServiceUnavailableException $exception) {
                $this->assertSame(1, $this->requestCount, $case . ': no retry within the minute');
                $this->assertSame([], $driveServiceClient->transientRefusalWaits, $case);
                $this->assertSame(DriveServiceUnavailableException::REASON_REQUEST_RATE_EXCEEDED, $exception->reasonCode, $case);
                $this->assertTrue($exception->isRequestRateRefusal(), $case);
                $this->assertTrue($exception->isTransientRefusal(), $case);
                $this->assertSame(40, $exception->retryAfterSeconds, $case);
                $this->assertStringStartsWith('The drive\'s request budget for this minute is used up; nothing was changed. Retry in about 40 s', $exception->getMessage(), $case);
            }
        }
    }

    public function testARateRefusalWhoseMinuteEndsWithinTheWaitBudgetIsWaitedForOnce(): void
    {
        $driveServiceClient = $this->buildClient(
            ['transientRefusalWaitSeconds' => 20],
            new MockResponse('{"reasonCode":"REQUEST_RATE_EXCEEDED"}', ['http_code' => 429, 'response_headers' => ['Retry-After' => '3', DriveServiceClient::HEADER_REFUSAL => 'rate']]),
            new MockResponse('{"ok":true}', ['http_code' => 200])
        );

        $this->assertTrue($driveServiceClient->requestJson('GET', '/nodes/5', [], null, null, DriveCallContext::forSystem('test'))->get('ok'));
        $this->assertSame(2, $this->requestCount);
        $this->assertCount(1, $driveServiceClient->transientRefusalWaits);
        $this->assertGreaterThanOrEqual(3000, $driveServiceClient->transientRefusalWaits[0], 'the wait lasts until the next minute');
    }

    public function testNoFreeSlotKeepsItsOwnText(): void
    {
        $driveServiceClient = $this->buildClient(['maxAttempts' => 1], new MockResponse('{"error":"no free slot","reasonCode":"TOO_MANY_REQUESTS"}', ['http_code' => 429, 'response_headers' => ['Retry-After' => '1', DriveServiceClient::HEADER_REFUSAL => 'slots']]));
        try {
            $driveServiceClient->requestJson('GET', '/nodes/5', [], null, null, DriveCallContext::forSystem('test'));
            $this->fail('the refusal must be thrown');
        } catch (DriveServiceUnavailableException $exception) {
            $this->assertFalse($exception->isRequestRateRefusal());
            $this->assertStringStartsWith('The drive is busy right now (no free slot for this call', $exception->getMessage());
        }
    }

    public function testTheProcessBudgetRefusesBeforeSendingAndNamesTheLoop(): void
    {
        $driveServiceClient = $this->buildClient(['requestBudgetPerMinute' => 3]);
        $driveServiceClient->requestJson('GET', '/spaces/7/changeSequence', [], null, null, DriveCallContext::forSystem('test'));
        try {
            for ($nodeId = 1; $nodeId <= 5; $nodeId++) {
                $driveServiceClient->requestJson('GET', '/nodes/' . $nodeId, [], null, null, DriveCallContext::forSystem('test'));
            }
            $this->fail('the budget must refuse');
        } catch (DriveServiceUnavailableException $exception) {
            if (intdiv(time(), 60) !== intdiv(time() - 1, 60)) {
                $this->markTestSkipped('the minute turned during the test');
            }
            $this->assertSame(3, $this->requestCount, 'the call past the budget is never sent');
            $this->assertSame(DriveServiceUnavailableException::REASON_REQUEST_BUDGET_EXCEEDED, $exception->reasonCode);
            $this->assertTrue($exception->isTransientRefusal());
            $this->assertStringContainsString('GET /nodes/{id} ×3', $exception->getMessage());
            $this->assertStringContainsString('GET /spaces/{id}/changeSequence ×1', $exception->getMessage());
            $this->assertStringContainsString('A loop calls the drive once per item', $exception->getMessage());
        }
    }

    public function testACeilingOfAnOperationNamesItsLabelAndEndsWithIt(): void
    {
        $driveServiceClient = $this->buildClient(['requestBudgetPerMinute' => 0]);
        try {
            $driveServiceClient->runWithRequestCeiling(2, 'The claim of workspace space-3', function () use ($driveServiceClient): void {
                for ($blobId = 1; $blobId <= 4; $blobId++) {
                    $driveServiceClient->requestJson('GET', '/system/blobs/' . $blobId, [], null, null, DriveCallContext::forSystem('test'));
                }
            });
            $this->fail('the ceiling must refuse');
        } catch (DriveServiceUnavailableException $exception) {
            $this->assertSame(2, $this->requestCount);
            $this->assertStringStartsWith('The claim of workspace space-3 needs more than 2 drive calls; most of them: GET /system/blobs/{id} ×3.', $exception->getMessage());
        }
        $driveServiceClient->requestJson('GET', '/system/blobs/9', [], null, null, DriveCallContext::forSystem('test'));
        $this->assertSame(3, $this->requestCount, 'outside the ceiling the call goes out');
    }

    public function testRouteTemplates(): void
    {
        $this->assertSame('GET /nodes/{id}', DriveServiceClient::buildRouteTemplate('get', '/api/drive/nodes/12?x=1'));
        $this->assertSame('GET /system/spaces/keys/{key}', DriveServiceClient::buildRouteTemplate('GET', '/api/drive/system/spaces/keys/agentSpace%3A5'));
        $this->assertSame('POST /workingCopies/{id}/restoreGrants/batch', DriveServiceClient::buildRouteTemplate('POST', '/api/drive/workingCopies/4/restoreGrants/batch'));
        $this->assertSame('GET /drive-content/workingCopies/blobs/{id}', DriveServiceClient::buildRouteTemplate('GET', '/drive-content/workingCopies/blobs/77'));
    }
}
