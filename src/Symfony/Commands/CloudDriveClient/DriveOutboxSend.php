<?php

declare(strict_types=1);

namespace DDD\Symfony\Commands\CloudDriveClient;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Services\Outbox\DriveOutboxService;
use DDD\Infrastructure\Cache\Cache;
use DDD\Infrastructure\Services\DDDService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\SignalableCommandInterface;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Sends the due calls of the host outbox to the drive service ({@see DriveOutboxService}), each with the operation
 * key fixed at enqueue; failures wait with a backoff and are given up (and reported to the issue log) after 24 h.
 * A cron every minute, or `--loopSeconds` for a worker. One sender at a time (a cache lock, refreshed after every entry; a run whose lock is lost stops).
 *
 * Shutdown ({@see StopsOnShutdownSignalTrait}): on SIGTERM, SIGQUIT, SIGINT or SIGHUP the run finishes the current entry, sends
 * no further one and releases its lock with its own token, so the next pod's sender takes over at once. The lock lives
 * {@see self::LOCK_SECONDS} (120 s): one entry usually ends within `maxAttempts` calls of `timeoutSeconds` each plus the
 * waits between them (up to about 110 s with the defaults and a `Retry-After` of 10 s); `timeoutSeconds` is an idle
 * timeout, so only `maxDurationSeconds` bounds a slow answer. An entry that outlives the lock may be sent once more by
 * the next sender with the same operation key, which the service replays. A sender killed without a signal blocks the
 * next one for at most 120 s. A cache that cannot hold locks in this process (Core 3.61+ `canHoldLocks()`) ends the run with failure.
 */
#[AsCommand(
    name: 'app:clouddrive:outbox:send',
    description: 'Sends the due calls of the drive outbox (retries with the same operation key, gives up after 24 h with an issue report)'
)]
class DriveOutboxSend extends Command implements SignalableCommandInterface
{
    use StopsOnShutdownSignalTrait;

    public const string LOCK_KEY = 'clouddrive_outbox_send';

    /** The lock's lifetime, re-armed after every entry: longer than one entry's attempts (3 × 30 s plus backoff) */
    public const int LOCK_SECONDS = 120;

    protected ?string $lockToken = null;

    protected function configure(): void
    {
        $this->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Calls per run (at most ' . DriveOutboxService::MAX_ENTRIES_PER_RUN . ')', (string)DriveOutboxService::MAX_ENTRIES_PER_RUN);
        $this->addOption('loopSeconds', null, InputOption::VALUE_REQUIRED, 'Keep sending this long (0: one run)', '0');
        $this->addOption('sleepSeconds', null, InputOption::VALUE_REQUIRED, 'Pause between two runs of a loop', '5');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $symfonyStyle = new SymfonyStyle($input, $output);
        if (!$this->canHoldSenderLock()) {
            $symfonyStyle->error(DriveFeedConsume::buildLockUnavailableMessage());
            return Command::FAILURE;
        }
        $lockToken = $this->acquireSenderLock();
        $this->lockToken = $lockToken;
        if ($lockToken === null) {
            $symfonyStyle->note('Another sender runs; nothing done.');
            return Command::SUCCESS;
        }
        try {
            $driveOutboxService = $this->getDriveOutboxService();
            $loopEndsAt = time() + max(0, (int)$input->getOption('loopSeconds'));
            do {
                $driveOutboxSendResult = $driveOutboxService->sendDueEntries((int)$input->getOption('limit'), $this->continueAfterEntry(...));
                $symfonyStyle->text(sprintf(
                    'sent %d (replayed %d), retry later %d, given up %d, held back behind an older call %d',
                    $driveOutboxSendResult->sentCount,
                    $driveOutboxSendResult->replayedCount,
                    $driveOutboxSendResult->retryCount,
                    $driveOutboxSendResult->gaveUpCount,
                    $driveOutboxSendResult->heldBackCount
                ));
                if ($driveOutboxSendResult->isTenantUnavailable) {
                    $symfonyStyle->warning('The drive service has the tenant of this host out of service for now (TENANT_UNAVAILABLE); the run stopped after one call, the entries wait and are sent later.');
                }
                if ($this->isShutdownRequested()) {
                    break;
                }
                if ($driveOutboxSendResult->isLockLost || !$this->refreshLock()) {
                    $symfonyStyle->warning('The outbox lock was lost; this run stops.');
                    return Command::SUCCESS;
                }
                if (time() < $loopEndsAt) {
                    // while the tenant is out, a worker asks again after the outbox's first backoff, not after its short pause
                    $pauseSeconds = max(1, (int)$input->getOption('sleepSeconds'), $driveOutboxSendResult->isTenantUnavailable ? DriveOutboxService::RETRY_BASE_SECONDS : 0);
                    sleep(min($pauseSeconds, static::getMaxPauseSeconds(), max(1, $loopEndsAt - time())));
                }
            } while (time() < $loopEndsAt && !$this->isShutdownRequested());
            if ($this->isShutdownRequested()) {
                $symfonyStyle->warning(sprintf('The sender stops on signal %d after the current entry; its lock is released.', (int)$this->receivedShutdownSignal));
                return $this->getShutdownExitCode();
            }
        } finally {
            $this->releaseSenderLock();
        }
        return Command::SUCCESS;
    }

    /** The outbox service (a test hands in its own) */
    protected function getDriveOutboxService(): DriveOutboxService
    {
        /** @var DriveOutboxService $driveOutboxService */
        $driveOutboxService = DDDService::instance()->getService(DriveOutboxService::class);
        return $driveOutboxService;
    }

    /** The cache that holds the sender's lock (a test hands in its own) */
    protected function getLockCache(): Cache
    {
        return Cache::instance(Cache::CACHE_GROUP_REDIS);
    }

    /**
     * Whether the lock cache serves locks in this process: Core 3.61+ `canHoldLocks()`; an older Core cannot tell and
     * answers true
     */
    protected function canHoldSenderLock(): bool
    {
        $lockCache = $this->getLockCache();
        return !method_exists($lockCache, 'canHoldLocks') || $lockCache->canHoldLocks();
    }

    /** The sender's lock key: {@see self::LOCK_KEY}, per database scope (one sender per tenant database) */
    protected function getSenderLockKey(): string
    {
        $scopeKeyPart = static::buildScopeKeyPart();
        return $scopeKeyPart === '' ? static::LOCK_KEY : static::LOCK_KEY . '_' . rtrim($scopeKeyPart, '_');
    }

    /**
     * The active database scope in a cache key: `''` without a scope (keys unchanged), else 16 hex characters of the
     * scope ({@see EntityManagerFactory::getActiveScopeCacheKeyPrefix()}, hashed: it holds `@` and `|`) and `_`.
     * Tenants are separated by the key, never by clearing the cache.
     */
    protected static function buildScopeKeyPart(): string
    {
        $activeScopeCacheKeyPrefix = EntityManagerFactory::getActiveScopeCacheKeyPrefix();
        return $activeScopeCacheKeyPrefix === '' ? '' : substr(sha1($activeScopeCacheKeyPrefix), 0, 16) . '_';
    }

    /** One sender at a time: the cache lock {@see self::LOCK_KEY}; null = another sender holds it */
    protected function acquireSenderLock(): ?string
    {
        return $this->getLockCache()->acquireLock($this->getSenderLockKey(), static::LOCK_SECONDS);
    }

    /** Releases the sender's lock with its own token (a lock another sender took meanwhile stays), once */
    protected function releaseSenderLock(): void
    {
        if ($this->lockToken !== null) {
            $lockToken = $this->lockToken;
            $this->lockToken = null;
            $this->getLockCache()->releaseLock($this->getSenderLockKey(), $lockToken);
        }
    }

    protected function releaseHeldLock(): void
    {
        $this->releaseSenderLock();
    }

    /** The heartbeat after every entry: false after a shutdown signal (no further entry) or when the lock is lost */
    protected function continueAfterEntry(): bool
    {
        return !$this->isShutdownRequested() && $this->refreshLock();
    }

    /** The longest pause of a worker: half the lock's lifetime, so the lock never expires while it waits */
    public static function getMaxPauseSeconds(): int
    {
        return max(1, intdiv(static::LOCK_SECONDS, 2));
    }

    /** Refreshes the sender's lock (after every entry): false = the lock is lost, the run stops */
    protected function refreshLock(): bool
    {
        return $this->lockToken !== null && $this->getLockCache()->refreshLock($this->getSenderLockKey(), $this->lockToken, static::LOCK_SECONDS);
    }
}
