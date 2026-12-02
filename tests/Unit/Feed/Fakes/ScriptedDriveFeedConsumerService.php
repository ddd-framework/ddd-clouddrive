<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Feed\Fakes;

use DDD\Domain\CloudDrive\Entities\Feed\DriveFeedConsumeResult;
use DDD\Domain\CloudDrive\Services\Feed\DriveFeedConsumerService;

/** A feed consumer that answers halted while {@see $isHalted}, else caught up; counts its runs */
class ScriptedDriveFeedConsumerService extends DriveFeedConsumerService
{
    public bool $isHalted = true;

    public int $consumeCount = 0;

    public function __construct()
    {
    }

    public function consume(string $consumerName = self::DEFAULT_CONSUMER_NAME, int $pageSize = self::DEFAULT_PAGE_SIZE, int $maxPages = 100, ?callable $heartbeat = null): DriveFeedConsumeResult
    {
        $this->consumeCount++;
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
