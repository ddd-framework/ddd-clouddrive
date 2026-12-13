<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Feed\Fakes;

use DDD\Domain\CloudDrive\Entities\Feed\DriveFeedConsumeResult;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceUnavailableException;
use DDD\Domain\CloudDrive\Exceptions\DriveTenantUnavailableException;
use DDD\Domain\CloudDrive\Services\Feed\DriveFeedConsumerService;

/**
 * A feed consumer that throws 503 `TENANT_UNAVAILABLE` for its first {@see $tenantUnavailableRuns} runs, then answers
 * halted while {@see $isHalted}, else caught up; counts its runs
 */
class ScriptedDriveFeedConsumerService extends DriveFeedConsumerService
{
    public bool $isHalted = true;

    public int $consumeCount = 0;

    public int $tenantUnavailableRuns = 0;

    public ?int $tenantRetryAfterSeconds = null;

    /** Runs that throw a busy service (429 no free slot, with the client's retry hint) before the others */
    public int $busyServiceRuns = 0;

    /** A run that throws a refusal that needs a fix (no retry hint): it is not caught as busy */
    public bool $throwsPermanentRefusal = false;

    public function __construct()
    {
    }

    public function consume(string $consumerName = self::DEFAULT_CONSUMER_NAME, int $pageSize = self::DEFAULT_PAGE_SIZE, int $maxPages = 100, ?callable $heartbeat = null): DriveFeedConsumeResult
    {
        $this->consumeCount++;
        if ($this->throwsPermanentRefusal) {
            throw DriveServiceUnavailableException::fromServiceAnswer(401, 'The credential is unknown.', null);
        }
        if ($this->busyServiceRuns > 0) {
            $this->busyServiceRuns--;
            $busyRefusal = DriveServiceUnavailableException::fromServiceAnswer(429, 'The drive is busy right now (no free slot for this call); nothing was changed. Retry this call in about 5 s.', 'TOO_MANY_REQUESTS');
            $busyRefusal->retryAfterSeconds = 5;
            throw $busyRefusal;
        }
        if ($this->tenantUnavailableRuns > 0) {
            $this->tenantUnavailableRuns--;
            $driveTenantUnavailableException = DriveTenantUnavailableException::fromServiceAnswer(503, 'The tenant is not available right now.', DriveTenantUnavailableException::REASON_TENANT_UNAVAILABLE);
            $driveTenantUnavailableException->retryAfterSeconds = $this->tenantRetryAfterSeconds;
            throw $driveTenantUnavailableException;
        }
        $driveFeedConsumeResult = new DriveFeedConsumeResult();
        $driveFeedConsumeResult->cursorBefore = '42';
        $driveFeedConsumeResult->cursorAfter = '42';
        if ($this->isHalted) {
            $driveFeedConsumeResult->isHalted = true;
            $driveFeedConsumeResult->haltReasonCode = self::REASON_CURSOR_FROM_OTHER_EPOCH;
            return $driveFeedConsumeResult;
        }
        $driveFeedConsumeResult->isCaughtUp = true;
        return $driveFeedConsumeResult;
    }
}
