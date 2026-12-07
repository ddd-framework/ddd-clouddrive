<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Feed\Fakes;

use Closure;
use DDD\Domain\CloudDrive\Entities\Feed\DriveFeedConsumeResult;
use DDD\Domain\CloudDrive\Services\Feed\DriveFeedConsumerService;

/**
 * A feed consumer with {@see $pagesPerRun} pages of one event each, never caught up: {@see $onPage} runs during every
 * page (a signal arrives, an event throws, another process takes the lock), then the heartbeat as in the real service
 */
class PagedDriveFeedConsumerService extends DriveFeedConsumerService
{
    public int $pagesPerRun = 5;

    public int $handledPages = 0;

    /** @var Closure(int): void|null called with the number of the page being handled */
    public ?Closure $onPage = null;

    public function __construct()
    {
    }

    public function consume(string $consumerName = self::DEFAULT_CONSUMER_NAME, int $pageSize = self::DEFAULT_PAGE_SIZE, int $maxPages = 100, ?callable $heartbeat = null): DriveFeedConsumeResult
    {
        $driveFeedConsumeResult = new DriveFeedConsumeResult();
        for ($pageIndex = 0; $pageIndex < $this->pagesPerRun; $pageIndex++) {
            if ($this->onPage !== null) {
                ($this->onPage)($this->handledPages + 1);
            }
            $this->handledPages++;
            $driveFeedConsumeResult->pageCount++;
            $driveFeedConsumeResult->readEvents++;
            $driveFeedConsumeResult->handledEvents++;
            if ($heartbeat !== null && $heartbeat() === false) {
                $driveFeedConsumeResult->isLockLost = true;
                break;
            }
        }
        return $driveFeedConsumeResult;
    }
}
