<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Feed;

use DDD\Symfony\Commands\CloudDriveClient\DriveOutboxSend;
use DDD\Tests\CloudDrive\Unit\Feed\Fakes\EntryByEntryDriveOutboxService;
use DDD\Tests\CloudDrive\Unit\Feed\Fakes\InMemoryLockCache;
use DDD\Tests\CloudDrive\Unit\Feed\Fakes\LockedDriveOutboxSendCommand;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The outbox sender hands its lock over on shutdown: a signal stops it after the current entry and releases the lock,
 * so the next sender takes it at once; an exception releases it; a lock owned by another sender is never released.
 */
class DriveOutboxSendShutdownTest extends TestCase
{
    protected const int SIGNAL_TERM = 15;

    public function testASignalStopsTheSenderAfterTheCurrentEntryAndTheNextSenderTakesTheLockAtOnce(): void
    {
        $inMemoryLockCache = new InMemoryLockCache();
        $entryByEntryDriveOutboxService = new EntryByEntryDriveOutboxService();
        $lockedDriveOutboxSendCommand = new LockedDriveOutboxSendCommand($entryByEntryDriveOutboxService, $inMemoryLockCache);
        $entryByEntryDriveOutboxService->onEntry = function (int $entryNumber) use ($lockedDriveOutboxSendCommand): void {
            if ($entryNumber === 3) {
                $lockedDriveOutboxSendCommand->handleSignal(self::SIGNAL_TERM);
            }
        };

        $commandTester = new CommandTester($lockedDriveOutboxSendCommand);
        $exitCode = $commandTester->execute(['--loopSeconds' => '600']);

        $this->assertSame(128 + self::SIGNAL_TERM, $exitCode);
        $this->assertSame(3, $entryByEntryDriveOutboxService->sentEntries, 'the current entry ends, no further entry is sent');
        $this->assertStringContainsString('stops on signal 15', $commandTester->getDisplay());
        $this->assertSame([], $inMemoryLockCache->lockTokensByKey, 'the lock is released');

        $nextDriveOutboxService = new EntryByEntryDriveOutboxService();
        $nextExitCode = (new CommandTester(new LockedDriveOutboxSendCommand($nextDriveOutboxService, $inMemoryLockCache)))->execute([]);
        $this->assertSame(Command::SUCCESS, $nextExitCode);
        $this->assertSame(5, $nextDriveOutboxService->sentEntries, 'the next sender sends at once');
    }

    public function testAnExceptionReleasesTheLock(): void
    {
        $inMemoryLockCache = new InMemoryLockCache();
        $entryByEntryDriveOutboxService = new EntryByEntryDriveOutboxService();
        $entryByEntryDriveOutboxService->onEntry = function (): void {
            throw new RuntimeException('the outbox table is gone');
        };

        try {
            (new CommandTester(new LockedDriveOutboxSendCommand($entryByEntryDriveOutboxService, $inMemoryLockCache)))->execute([]);
            $this->fail('the exception reaches the caller');
        } catch (RuntimeException $runtimeException) {
            $this->assertSame('the outbox table is gone', $runtimeException->getMessage());
        }
        $this->assertSame([], $inMemoryLockCache->lockTokensByKey);
    }

    public function testALockOwnedByAnotherSenderIsNeverReleased(): void
    {
        $inMemoryLockCache = new InMemoryLockCache();
        $inMemoryLockCache->takeOverLock(DriveOutboxSend::LOCK_KEY);
        $entryByEntryDriveOutboxService = new EntryByEntryDriveOutboxService();
        $commandTester = new CommandTester(new LockedDriveOutboxSendCommand($entryByEntryDriveOutboxService, $inMemoryLockCache));

        $this->assertSame(Command::SUCCESS, $commandTester->execute([]));
        $this->assertStringContainsString('Another sender runs', $commandTester->getDisplay());
        $this->assertSame(0, $entryByEntryDriveOutboxService->sentEntries);
        $this->assertSame([], $inMemoryLockCache->releaseCalls);
        $this->assertSame('foreign-token', $inMemoryLockCache->lockTokensByKey[DriveOutboxSend::LOCK_KEY]);
    }

    public function testALockTakenOverDuringTheRunStaysWithItsNewOwner(): void
    {
        $inMemoryLockCache = new InMemoryLockCache();
        $entryByEntryDriveOutboxService = new EntryByEntryDriveOutboxService();
        $entryByEntryDriveOutboxService->onEntry = function (int $entryNumber) use ($inMemoryLockCache): void {
            if ($entryNumber === 2) {
                $inMemoryLockCache->takeOverLock(DriveOutboxSend::LOCK_KEY);
            }
        };

        (new CommandTester(new LockedDriveOutboxSendCommand($entryByEntryDriveOutboxService, $inMemoryLockCache)))->execute(['--loopSeconds' => '600']);

        $this->assertSame(2, $entryByEntryDriveOutboxService->sentEntries);
        $this->assertSame([DriveOutboxSend::LOCK_KEY . ' token-1'], $inMemoryLockCache->releaseCalls);
        $this->assertSame('foreign-token', $inMemoryLockCache->lockTokensByKey[DriveOutboxSend::LOCK_KEY]);
    }

    public function testTheLockLivesLongerThanOneEntryAndAPauseNeverOutlivesHalfOfIt(): void
    {
        $this->assertSame(120, DriveOutboxSend::LOCK_SECONDS);
        $this->assertSame(60, DriveOutboxSend::getMaxPauseSeconds());
    }
}
