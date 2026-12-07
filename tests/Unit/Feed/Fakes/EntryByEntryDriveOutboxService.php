<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Feed\Fakes;

use Closure;
use DDD\Domain\CloudDrive\Entities\Outbox\DriveOutboxSendResult;
use DDD\Domain\CloudDrive\Services\Outbox\DriveOutboxService;

/**
 * An outbox with {@see $entriesPerRun} due entries: {@see $onEntry} runs while each is sent, then the heartbeat as in
 * the real service
 */
class EntryByEntryDriveOutboxService extends DriveOutboxService
{
    public int $entriesPerRun = 5;

    public int $sentEntries = 0;

    /** @var Closure(int): void|null called with the number of the entry being sent */
    public ?Closure $onEntry = null;

    public function __construct()
    {
    }

    public function sendDueEntries(?int $limit = null, ?callable $heartbeat = null): DriveOutboxSendResult
    {
        $driveOutboxSendResult = new DriveOutboxSendResult();
        for ($entryIndex = 0; $entryIndex < $this->entriesPerRun; $entryIndex++) {
            if ($this->onEntry !== null) {
                ($this->onEntry)($this->sentEntries + 1);
            }
            $this->sentEntries++;
            $driveOutboxSendResult->sentCount++;
            if ($heartbeat !== null && $heartbeat() === false) {
                $driveOutboxSendResult->isLockLost = true;
                break;
            }
        }
        return $driveOutboxSendResult;
    }
}
