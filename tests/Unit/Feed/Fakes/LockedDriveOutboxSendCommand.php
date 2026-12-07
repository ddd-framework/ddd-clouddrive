<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Feed\Fakes;

use DDD\Domain\CloudDrive\Services\Outbox\DriveOutboxService;
use DDD\Infrastructure\Cache\Cache;
use DDD\Symfony\Commands\CloudDriveClient\DriveOutboxSend;

/** The outbox command with its real lock handling on an in-memory lock cache and an entry-by-entry outbox */
class LockedDriveOutboxSendCommand extends DriveOutboxSend
{
    public function __construct(public DriveOutboxService $driveOutboxService, public InMemoryLockCache $inMemoryLockCache)
    {
        parent::__construct();
    }

    protected function getDriveOutboxService(): DriveOutboxService
    {
        return $this->driveOutboxService;
    }

    protected function getLockCache(): Cache
    {
        return $this->inMemoryLockCache;
    }
}
