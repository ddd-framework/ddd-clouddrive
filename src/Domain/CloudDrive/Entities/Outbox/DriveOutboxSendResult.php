<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Outbox;

use DDD\Domain\Base\Entities\ValueObject;

/** What one run of the outbox sender did ({@see \DDD\Domain\CloudDrive\Services\Outbox\DriveOutboxService::sendDueEntries()}) */
class DriveOutboxSendResult extends ValueObject
{
    /** @var int Calls the service took (or replayed) */
    public int $sentCount = 0;

    /** @var int Calls that failed and wait for their next attempt */
    public int $retryCount = 0;

    /** @var int Calls given up (24 h passed, or the service refused them for good) and reported to the issue log */
    public int $gaveUpCount = 0;

    /** @var int Calls the service answered as a replay of an earlier attempt (`X-Drive-Operation-Replayed`) */
    public int $replayedCount = 0;

    /** @var int Due calls not sent this run because an older call of the same path is still pending (their order holds) */
    public int $heldBackCount = 0;

    /** @var bool The run stopped because the service answered 503 `TENANT_UNAVAILABLE`: this host's tenant is out there for a while */
    public bool $isTenantUnavailable = false;

    /** @var bool The run stopped because its lock could not be refreshed (another run may hold it now) */
    public bool $isLockLost = false;

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic(spl_object_id($this) . '');
    }
}
