<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Feed;

use DDD\Domain\CloudDrive\Services\Feed\DriveFeedConsumerService;
use DDD\Symfony\Commands\CloudDriveClient\DriveFeedConsume;
use DDD\Tests\CloudDrive\Unit\Feed\Fakes\InMemoryLockCache;
use DDD\Tests\CloudDrive\Unit\Feed\Fakes\LockedDriveFeedConsumeCommand;
use DDD\Tests\CloudDrive\Unit\Feed\Fakes\PagedDriveFeedConsumerService;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\SignalRegistry\SignalRegistry;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The feed consumer hands its lock over on shutdown: a signal stops the run after the current page and releases the
 * lock, so the next consumer takes it at once; an exception releases it; a lock owned by another run is never released.
 */
class DriveFeedConsumeShutdownTest extends TestCase
{
    protected const int SIGNAL_TERM = 15;

    protected const int SIGNAL_INT = 2;

    protected function getLockKey(): string
    {
        return DriveFeedConsume::LOCK_KEY_PREFIX . DriveFeedConsumerService::DEFAULT_CONSUMER_NAME;
    }

    public function testASignalStopsTheWorkerAfterTheCurrentPageAndTheNextConsumerTakesTheLockAtOnce(): void
    {
        $inMemoryLockCache = new InMemoryLockCache();
        $pagedDriveFeedConsumerService = new PagedDriveFeedConsumerService();
        $lockedDriveFeedConsumeCommand = new LockedDriveFeedConsumeCommand($pagedDriveFeedConsumerService, $inMemoryLockCache);
        $pagedDriveFeedConsumerService->onPage = function (int $pageNumber) use ($lockedDriveFeedConsumeCommand, $inMemoryLockCache): void {
            if ($pageNumber === 2) {
                $this->assertArrayHasKey($this->getLockKey(), $inMemoryLockCache->lockTokensByKey, 'the lock is held while the page runs');
                $this->assertFalse($lockedDriveFeedConsumeCommand->handleSignal(self::SIGNAL_TERM), 'the first signal lets the page finish');
            }
        };

        $exitCode = (new CommandTester($lockedDriveFeedConsumeCommand))->execute(['--loopSeconds' => '600', '--sleepSeconds' => '1']);

        $this->assertSame(128 + self::SIGNAL_TERM, $exitCode);
        $this->assertSame(2, $pagedDriveFeedConsumerService->handledPages, 'the current page ends, no further page is read');
        $this->assertSame([], $inMemoryLockCache->lockTokensByKey, 'the lock is released');

        $nextDriveFeedConsumerService = new PagedDriveFeedConsumerService();
        $nextDriveFeedConsumerService->pagesPerRun = 1;
        $nextExitCode = (new CommandTester(new LockedDriveFeedConsumeCommand($nextDriveFeedConsumerService, $inMemoryLockCache)))->execute([]);
        $this->assertSame(Command::SUCCESS, $nextExitCode);
        $this->assertSame(1, $nextDriveFeedConsumerService->handledPages, 'the next consumer reads at once');
    }

    public function testARealSigtermThroughTheConsoleApplicationReleasesTheLock(): void
    {
        if (!SignalRegistry::isSupported() || !function_exists('posix_kill')) {
            $this->markTestSkipped('pcntl and posix are needed to send a real signal');
        }
        $inMemoryLockCache = new InMemoryLockCache();
        $pagedDriveFeedConsumerService = new PagedDriveFeedConsumerService();
        $pagedDriveFeedConsumerService->onPage = function (int $pageNumber): void {
            if ($pageNumber === 2) {
                posix_kill(getmypid(), SIGTERM);
            }
        };
        $application = new Application();
        $application->setAutoExit(false);
        $application->setCatchExceptions(false);
        $lockedDriveFeedConsumeCommand = new LockedDriveFeedConsumeCommand($pagedDriveFeedConsumerService, $inMemoryLockCache);
        $lockedDriveFeedConsumeCommand->setName('app:clouddrive:feed:consume');
        $application->add($lockedDriveFeedConsumeCommand);

        $exitCode = $application->run(new ArrayInput(['command' => 'app:clouddrive:feed:consume', '--loopSeconds' => '600']), new BufferedOutput());

        $this->assertSame(128 + SIGTERM, $exitCode);
        $this->assertSame(2, $pagedDriveFeedConsumerService->handledPages);
        $this->assertSame([], $inMemoryLockCache->lockTokensByKey);
    }

    public function testASecondSignalReleasesTheLockAtOnceAndExits(): void
    {
        $inMemoryLockCache = new InMemoryLockCache();
        $pagedDriveFeedConsumerService = new PagedDriveFeedConsumerService();
        $lockedDriveFeedConsumeCommand = new LockedDriveFeedConsumeCommand($pagedDriveFeedConsumerService, $inMemoryLockCache);
        $pagedDriveFeedConsumerService->onPage = function () use ($lockedDriveFeedConsumeCommand, $inMemoryLockCache): void {
            $lockedDriveFeedConsumeCommand->handleSignal(self::SIGNAL_INT);
            $this->assertSame(128 + self::SIGNAL_INT, $lockedDriveFeedConsumeCommand->handleSignal(self::SIGNAL_INT));
            $this->assertSame([], $inMemoryLockCache->lockTokensByKey, 'released before the exit, which skips finally');
        };

        (new CommandTester($lockedDriveFeedConsumeCommand))->execute([]);

        $this->assertCount(1, $inMemoryLockCache->releaseCalls, 'released once, not again in finally');
    }

    public function testAnExceptionReleasesTheLock(): void
    {
        $inMemoryLockCache = new InMemoryLockCache();
        $pagedDriveFeedConsumerService = new PagedDriveFeedConsumerService();
        $pagedDriveFeedConsumerService->onPage = function (): void {
            throw new RuntimeException('an event failed');
        };

        try {
            (new CommandTester(new LockedDriveFeedConsumeCommand($pagedDriveFeedConsumerService, $inMemoryLockCache)))->execute([]);
            $this->fail('the exception reaches the caller');
        } catch (RuntimeException $runtimeException) {
            $this->assertSame('an event failed', $runtimeException->getMessage());
        }
        $this->assertSame([], $inMemoryLockCache->lockTokensByKey);
    }

    public function testALockOwnedByAnotherRunIsNeverReleased(): void
    {
        $inMemoryLockCache = new InMemoryLockCache();
        $foreignToken = $inMemoryLockCache->takeOverLock($this->getLockKey());
        $pagedDriveFeedConsumerService = new PagedDriveFeedConsumerService();
        $commandTester = new CommandTester(new LockedDriveFeedConsumeCommand($pagedDriveFeedConsumerService, $inMemoryLockCache));

        $this->assertSame(Command::SUCCESS, $commandTester->execute([]));
        $this->assertStringContainsString('runs elsewhere', $commandTester->getDisplay());
        $this->assertSame(0, $pagedDriveFeedConsumerService->handledPages);
        $this->assertSame([], $inMemoryLockCache->releaseCalls, 'no release without an own token');
        $this->assertSame($foreignToken, $inMemoryLockCache->lockTokensByKey[$this->getLockKey()]);
    }

    public function testALockTakenOverDuringTheRunStaysWithItsNewOwner(): void
    {
        $inMemoryLockCache = new InMemoryLockCache();
        $pagedDriveFeedConsumerService = new PagedDriveFeedConsumerService();
        $pagedDriveFeedConsumerService->onPage = function (int $pageNumber) use ($inMemoryLockCache): void {
            if ($pageNumber === 1) {
                $inMemoryLockCache->takeOverLock($this->getLockKey());
            }
        };
        $commandTester = new CommandTester(new LockedDriveFeedConsumeCommand($pagedDriveFeedConsumerService, $inMemoryLockCache));

        $this->assertSame(Command::SUCCESS, $commandTester->execute(['--loopSeconds' => '600']));
        $this->assertStringContainsString('was lost', $commandTester->getDisplay());
        $this->assertSame(1, $pagedDriveFeedConsumerService->handledPages);
        $this->assertSame([$this->getLockKey() . ' token-1'], $inMemoryLockCache->releaseCalls, 'released with its own token only');
        $this->assertSame('foreign-token', $inMemoryLockCache->lockTokensByKey[$this->getLockKey()], 'the new owner keeps the lock');
    }

    public function testACacheThatCannotHoldLocksEndsTheRunWithFailure(): void
    {
        $inMemoryLockCache = new InMemoryLockCache();
        $inMemoryLockCache->isLockCapable = false;
        $pagedDriveFeedConsumerService = new PagedDriveFeedConsumerService();
        $commandTester = new CommandTester(new LockedDriveFeedConsumeCommand($pagedDriveFeedConsumerService, $inMemoryLockCache));

        $this->assertSame(Command::FAILURE, $commandTester->execute([]));
        $this->assertStringContainsString('cannot hold locks', $commandTester->getDisplay());
        $this->assertSame(0, $pagedDriveFeedConsumerService->handledPages);
    }

    public function testTheShutdownSignalsAreSubscribed(): void
    {
        $lockedDriveFeedConsumeCommand = new LockedDriveFeedConsumeCommand(new PagedDriveFeedConsumerService(), new InMemoryLockCache());
        if (!SignalRegistry::isSupported()) {
            $this->assertSame([], $lockedDriveFeedConsumeCommand->getSubscribedSignals());
            return;
        }
        $this->assertSame([SIGTERM, SIGINT, SIGHUP, SIGQUIT], $lockedDriveFeedConsumeCommand->getSubscribedSignals());
        $this->assertSame(150, DriveFeedConsume::getMaxPauseSeconds(), 'a pause never outlives half the lock');
    }
}
