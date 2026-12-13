<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\AI\ReadCaches;

use DDD\Domain\AI\Services\Conversations\OutboundCalls\AgentProcessReadCachesInvalidator;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceClient;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;

/**
 * The drive client's read memo is emptied when ddd-agents (2.19.0+) says the drive may have changed outside this
 * process: at the start of every step of a turn and after the parallel tool calls of a step joined from their child
 * processes ({@see DriveServiceClient::forgetReadMemo()}), so the model never reads its own write stale.
 */
class CloudDriveProcessReadCachesInvalidatorService extends Service implements AgentProcessReadCachesInvalidator
{
    public function forgetProcessReadCaches(string $reason): void
    {
        $this->getDriveServiceClient()->forgetReadMemo();
    }

    protected function getDriveServiceClient(): DriveServiceClient
    {
        /** @var DriveServiceClient $driveServiceClient */
        $driveServiceClient = DDDService::instance()->getService(DriveServiceClient::class);
        return $driveServiceClient;
    }
}
