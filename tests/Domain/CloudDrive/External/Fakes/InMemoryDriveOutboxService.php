<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\External\Fakes;

use DDD\Domain\CloudDrive\Entities\Outbox\DriveOutboxEntries;
use DDD\Domain\CloudDrive\Entities\Outbox\DriveOutboxEntry;
use DDD\Domain\CloudDrive\Services\Outbox\DriveOutboxService;
use Throwable;

/** The host outbox on in-memory rows with a clock the test moves; every rule (keys, backoff, give-up) is the real one */
class InMemoryDriveOutboxService extends DriveOutboxService
{
    /** @var DriveOutboxEntry[] by id */
    public array $entriesById = [];

    public int $testTimestamp = 1_800_000_000;

    /** @var array<int, string> the messages of the reported given-up entries, by entry id */
    public array $reportedEntries = [];

    protected int $nextEntryId = 1;

    public function __construct()
    {
    }

    protected function findDueEntries(int $limit): DriveOutboxEntries
    {
        $driveOutboxEntries = DriveOutboxEntries::newInstance();
        foreach ($this->entriesById as $driveOutboxEntry) {
            if ($driveOutboxEntry->state === DriveOutboxEntry::STATE_PENDING && $driveOutboxEntry->nextAttemptAt->getTimestamp() <= $this->getCurrentTimestamp() && $driveOutboxEntries->count() < $limit) {
                $driveOutboxEntries->add($driveOutboxEntry);
            }
        }
        return $driveOutboxEntries;
    }

    protected function hasOlderPendingEntryOfPath(string $path, int $driveOutboxEntryId): bool
    {
        foreach ($this->entriesById as $entryId => $driveOutboxEntry) {
            if ($entryId < $driveOutboxEntryId && $driveOutboxEntry->path === $path && $driveOutboxEntry->state === DriveOutboxEntry::STATE_PENDING) {
                return true;
            }
        }
        return false;
    }

    protected function findPendingEntryByOperationKey(string $operationKey): ?DriveOutboxEntry
    {
        foreach ($this->entriesById as $driveOutboxEntry) {
            if ($driveOutboxEntry->operationKey === $operationKey && $driveOutboxEntry->state === DriveOutboxEntry::STATE_PENDING) {
                return $driveOutboxEntry;
            }
        }
        return null;
    }

    protected function storeEntry(DriveOutboxEntry $driveOutboxEntry): DriveOutboxEntry
    {
        $driveOutboxEntry->id ??= $this->nextEntryId++;
        return $this->entriesById[(int)$driveOutboxEntry->id] = $driveOutboxEntry;
    }

    protected function getCurrentTimestamp(): int
    {
        return $this->testTimestamp;
    }

    protected function reportGivenUpEntry(DriveOutboxEntry $driveOutboxEntry, Throwable $lastThrowable): void
    {
        $this->reportedEntries[(int)$driveOutboxEntry->id] = $lastThrowable->getMessage();
    }

    /** The real report (the issue log) for a test that checks what it writes */
    public function reportGivenUpEntryForReal(DriveOutboxEntry $driveOutboxEntry, Throwable $lastThrowable): void
    {
        parent::reportGivenUpEntry($driveOutboxEntry, $lastThrowable);
    }
}
