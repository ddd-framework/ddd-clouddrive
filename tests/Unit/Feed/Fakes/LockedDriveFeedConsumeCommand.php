<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Feed\Fakes;

use DDD\Domain\CloudDrive\Services\Feed\DriveFeedConsumerService;
use DDD\Infrastructure\Cache\Cache;
use DDD\Symfony\Commands\CloudDriveClient\DriveFeedConsume;

/** The feed command with its real lock handling on an in-memory lock cache and a paged consumer */
class LockedDriveFeedConsumeCommand extends DriveFeedConsume
{
    public function __construct(public DriveFeedConsumerService $driveFeedConsumerService, public InMemoryLockCache $inMemoryLockCache)
    {
        parent::__construct();
    }

    protected function getDriveFeedConsumerService(): DriveFeedConsumerService
    {
        return $this->driveFeedConsumerService;
    }

    protected function getLockCache(): Cache
    {
        return $this->inMemoryLockCache;
    }
}
