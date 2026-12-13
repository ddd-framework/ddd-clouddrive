<?php

declare(strict_types=1);

namespace DDD\Symfony\Commands\CloudDriveClient;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceUnavailableException;
use DDD\Domain\CloudDrive\Exceptions\DriveTenantUnavailableException;
use DDD\Domain\CloudDrive\Services\Feed\DriveFeedConsumerService;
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
 * Reads the drive service's change feed from the consumer's stored cursor and acts on PURGED, SPACE_ERASED and
 * TRANSFER_PREPARED ({@see DriveFeedConsumerService}); effects and cursor commit together per page. A cron every
 * minute, or `--loopSeconds` for a worker. One run per consumer at a time (a cache lock, refreshed after every page;
 * a run whose lock is lost stops). A halted consumer (cursor from another epoch, issue log CRITICAL once) reads
 * nothing until `app:clouddrive:feed:reset-cursor`: a single run ends with failure; a worker (`--loopSeconds`) stays up,
 * says so once and looks again every `--haltedSleepSeconds` — a reset lets it go on without a restart, and a process
 * manager never sees a crash loop. A multi-tenant service's 503 `TENANT_UNAVAILABLE` (the host's tenant is out there for
 * a while) is the same for a while: a single run ends with failure and says so; a worker says so once, waits
 * (`Retry-After`, at least {@see MIN_TENANT_UNAVAILABLE_SLEEP_SECONDS}) and reads on; the cursor never moves. A busy
 * or restarting service (no free slot, 502/503/504 after the client's own wait,
 * {@see DriveServiceUnavailableException::isTransientRefusal()}) is a warning, never a CRITICAL crash: a single run
 * ends with failure and says so, a worker says so once and waits with a growing pause
 * ({@see computeBusyServicePauseSeconds()}).
 *
 * Shutdown ({@see StopsOnShutdownSignalTrait}): on SIGTERM, SIGQUIT, SIGINT or SIGHUP the run finishes the current page, reads
 * no further page and releases its lock with its own token, so the next pod's run takes over at once. A cache that
 * cannot hold locks in this process (Core 3.61+ `canHoldLocks()`: no Redis group and APCu off on the CLI) ends the
 * run with failure and says why, instead of reporting another run forever.
 */
#[AsCommand(
    name: 'app:clouddrive:feed:consume',
    description: 'Consumes the drive change feed (PURGED, SPACE_ERASED, TRANSFER_PREPARED) from the stored cursor'
)]
class DriveFeedConsume extends Command implements SignalableCommandInterface
{
    use StopsOnShutdownSignalTrait;

    public const string LOCK_KEY_PREFIX = 'clouddrive_feed_consume_';

    public const int LOCK_SECONDS = 300;

    /** @var int A worker (`--loopSeconds`) looks at a halted consumer again after this pause */
    public const int DEFAULT_HALTED_SLEEP_SECONDS = 60;

    /**
     * @var int A worker waits at least this long after a 503 `TENANT_UNAVAILABLE` (longer when the service's
     *     `Retry-After` asks for it, at most {@see getMaxPauseSeconds()})
     */
    public const int MIN_TENANT_UNAVAILABLE_SLEEP_SECONDS = 15;

    /** @var int A worker's first pause after a busy service (doubled per refusal in a row, at most {@see MAX_BUSY_SERVICE_SLEEP_SECONDS}) */
    public const int MIN_BUSY_SERVICE_SLEEP_SECONDS = 2;

    /** @var int A worker's longest pause after a busy service */
    public const int MAX_BUSY_SERVICE_SLEEP_SECONDS = 60;

    protected string $lockKey = '';

    protected ?string $lockToken = null;

    protected function configure(): void
    {
        $this->addOption('consumer', null, InputOption::VALUE_REQUIRED, 'Consumer name (its own cursor row)', DriveFeedConsumerService::DEFAULT_CONSUMER_NAME);
        $this->addOption('pageSize', null, InputOption::VALUE_REQUIRED, 'Events per page (at most ' . DriveFeedConsumerService::MAX_PAGE_SIZE . ')', (string)DriveFeedConsumerService::DEFAULT_PAGE_SIZE);
        $this->addOption('maxPages', null, InputOption::VALUE_REQUIRED, 'Pages per run', '100');
        $this->addOption('loopSeconds', null, InputOption::VALUE_REQUIRED, 'Keep consuming this long (0: one run)', '0');
        $this->addOption('sleepSeconds', null, InputOption::VALUE_REQUIRED, 'Pause after a run that caught up', '2');
        $this->addOption('haltedSleepSeconds', null, InputOption::VALUE_REQUIRED, 'A worker: pause before it looks again at a halted consumer', (string)static::DEFAULT_HALTED_SLEEP_SECONDS);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $symfonyStyle = new SymfonyStyle($input, $output);
        $consumerName = (string)$input->getOption('consumer');
        $this->lockKey = static::buildConsumerLockKey($consumerName);
        if (!$this->canHoldConsumerLock()) {
            $symfonyStyle->error(static::buildLockUnavailableMessage());
            return Command::FAILURE;
        }
        $lockToken = $this->acquireConsumerLock();
        $this->lockToken = $lockToken;
        if ($lockToken === null) {
            $symfonyStyle->note(sprintf('Consumer "%s" runs elsewhere; nothing done.', $consumerName));
            return Command::SUCCESS;
        }
        try {
            $driveFeedConsumerService = $this->getDriveFeedConsumerService();
            $isWorker = (int)$input->getOption('loopSeconds') > 0;
            $loopEndsAt = time() + max(0, (int)$input->getOption('loopSeconds'));
            $isHaltReported = false;
            $isTenantUnavailableReported = false;
            $busyServiceRefusalsInARow = 0;
            do {
                try {
                    $driveFeedConsumeResult = $driveFeedConsumerService->consume($consumerName, (int)$input->getOption('pageSize'), (int)$input->getOption('maxPages'), $this->continueAfterPage(...));
                } catch (DriveTenantUnavailableException $driveTenantUnavailableException) {
                    // the service keeps this host's tenant out for a while: a single run fails and says so, a worker waits
                    if (!$isTenantUnavailableReported) {
                        $symfonyStyle->warning(sprintf(
                            'Consumer "%s": the drive service has the tenant of this host out of service for now (TENANT_UNAVAILABLE); nothing was read, the cursor stays.%s',
                            $consumerName,
                            $isWorker ? ' The worker waits and reads on when the service takes the tenant again.' : ''
                        ));
                        $isTenantUnavailableReported = true;
                    }
                    if (!$isWorker) {
                        return Command::FAILURE;
                    }
                    if (!$this->refreshLock()) {
                        $symfonyStyle->warning(sprintf('The lock of consumer "%s" was lost; this run stops.', $consumerName));
                        return Command::SUCCESS;
                    }
                    $this->sleepWhileTenantUnavailable(static::computeTenantUnavailablePauseSeconds($driveTenantUnavailableException->retryAfterSeconds, $loopEndsAt - time()));
                    continue;
                } catch (DriveServiceUnavailableException $driveServiceUnavailableException) {
                    if (!$driveServiceUnavailableException->isTransientRefusal()) {
                        throw $driveServiceUnavailableException;
                    }
                    // busy or restarting: the cursor stays where the last handled event left it; a warning, no crash
                    $busyServiceRefusalsInARow++;
                    if ($busyServiceRefusalsInARow === 1) {
                        $symfonyStyle->warning(sprintf(
                            'Consumer "%s": the drive service is busy right now (%s); the cursor stays.%s',
                            $consumerName,
                            mb_substr($driveServiceUnavailableException->getMessage(), 0, 300),
                            $isWorker ? ' The worker waits and reads on.' : ''
                        ));
                    }
                    if (!$isWorker) {
                        return Command::FAILURE;
                    }
                    if (!$this->refreshLock()) {
                        $symfonyStyle->warning(sprintf('The lock of consumer "%s" was lost; this run stops.', $consumerName));
                        return Command::SUCCESS;
                    }
                    $this->sleepWhileServiceBusy(static::computeBusyServicePauseSeconds($driveServiceUnavailableException->retryAfterSeconds, $busyServiceRefusalsInARow, $loopEndsAt - time()));
                    continue;
                }
                if ($busyServiceRefusalsInARow > 0) {
                    $symfonyStyle->text(sprintf('Consumer "%s": the drive service answers again; it reads on.', $consumerName));
                    $busyServiceRefusalsInARow = 0;
                }
                if ($isTenantUnavailableReported) {
                    $symfonyStyle->success(sprintf('Consumer "%s": the drive service takes the tenant again; it reads on.', $consumerName));
                    $isTenantUnavailableReported = false;
                }
                if ($this->isShutdownRequested()) {
                    $symfonyStyle->warning(sprintf('Consumer "%s" stops on signal %d after the current page; its lock is released.', $consumerName, (int)$this->receivedShutdownSignal));
                    return $this->getShutdownExitCode();
                }
                if ($driveFeedConsumeResult->isHalted) {
                    if (!$isHaltReported) {
                        $symfonyStyle->error(sprintf(
                            'Consumer "%s" is halted (%s) at cursor %s; see the issue log, then run app:clouddrive:feed:reset-cursor --consumer=%s --to-start.%s',
                            $consumerName,
                            (string)$driveFeedConsumeResult->haltReasonCode,
                            $driveFeedConsumeResult->cursorBefore ?? 'start',
                            $consumerName,
                            $isWorker ? ' The worker waits and goes on after the reset.' : ''
                        ));
                        $isHaltReported = true;
                    }
                    if (!$isWorker) {
                        return Command::FAILURE;
                    }
                    if (!$this->refreshLock()) {
                        $symfonyStyle->warning(sprintf('The lock of consumer "%s" was lost; this run stops.', $consumerName));
                        return Command::SUCCESS;
                    }
                    $this->sleepWhileHalted(min(max(1, (int)$input->getOption('haltedSleepSeconds')), max(1, $loopEndsAt - time()), static::getMaxPauseSeconds()));
                    continue;
                }
                if ($isHaltReported) {
                    $symfonyStyle->success(sprintf('Consumer "%s" is no longer halted; it reads on.', $consumerName));
                    $isHaltReported = false;
                }
                $symfonyStyle->text(sprintf(
                    '%d page(s), %d event(s) read, %d handled, %d dead-lettered, cursor %s → %s%s',
                    $driveFeedConsumeResult->pageCount,
                    $driveFeedConsumeResult->readEvents,
                    $driveFeedConsumeResult->handledEvents,
                    $driveFeedConsumeResult->deadLetteredEvents,
                    $driveFeedConsumeResult->cursorBefore ?? 'start',
                    $driveFeedConsumeResult->cursorAfter ?? 'start',
                    $driveFeedConsumeResult->isCaughtUp ? ' (caught up)' : ''
                ));
                if ($driveFeedConsumeResult->isLockLost || !$this->refreshLock()) {
                    $symfonyStyle->warning(sprintf('The lock of consumer "%s" was lost; this run stops.', $consumerName));
                    return Command::SUCCESS;
                }
                if (time() < $loopEndsAt && $driveFeedConsumeResult->isCaughtUp) {
                    sleep(min(max(1, (int)$input->getOption('sleepSeconds')), static::getMaxPauseSeconds()));
                }
            } while (time() < $loopEndsAt && !$this->isShutdownRequested());
            if ($this->isShutdownRequested()) {
                $symfonyStyle->warning(sprintf('Consumer "%s" stops on signal %d; its lock is released.', $consumerName, (int)$this->receivedShutdownSignal));
                return $this->getShutdownExitCode();
            }
        } finally {
            $this->releaseConsumerLock();
        }
        return Command::SUCCESS;
    }

    /** The consumer service (a test hands in its own) */
    protected function getDriveFeedConsumerService(): DriveFeedConsumerService
    {
        /** @var DriveFeedConsumerService $driveFeedConsumerService */
        $driveFeedConsumerService = DDDService::instance()->getService(DriveFeedConsumerService::class);
        return $driveFeedConsumerService;
    }

    /** The cache that holds the consumer's lock (a test hands in its own) */
    protected function getLockCache(): Cache
    {
        return Cache::instance(Cache::CACHE_GROUP_REDIS);
    }

    /**
     * Whether the lock cache serves locks in this process: Core 3.61+ `canHoldLocks()`; an older Core cannot tell and
     * answers true
     */
    protected function canHoldConsumerLock(): bool
    {
        $lockCache = $this->getLockCache();
        return !method_exists($lockCache, 'canHoldLocks') || $lockCache->canHoldLocks();
    }

    /** The refusal of a run whose cache cannot hold locks */
    public static function buildLockUnavailableMessage(): string
    {
        return 'The cache cannot hold locks in this process (no cache group "' . Cache::CACHE_GROUP_REDIS . '" configured, and APCu is off on the CLI: apc.enable_cli=0); configure the Redis group so that one run at a time is guaranteed.';
    }

    /** The lock key of a consumer: per database scope (its cursor row lives in the tenant's database) and name */
    protected static function buildConsumerLockKey(string $consumerName): string
    {
        return static::LOCK_KEY_PREFIX . static::buildScopeKeyPart() . $consumerName;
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

    /** One run per consumer: the cache lock of {@see $lockKey}; null = another run holds it */
    protected function acquireConsumerLock(): ?string
    {
        return $this->getLockCache()->acquireLock($this->lockKey, static::LOCK_SECONDS);
    }

    /** Releases the run's lock with its own token (a lock another run took meanwhile stays), once */
    protected function releaseConsumerLock(): void
    {
        if ($this->lockToken !== null) {
            $lockToken = $this->lockToken;
            $this->lockToken = null;
            $this->getLockCache()->releaseLock($this->lockKey, $lockToken);
        }
    }

    protected function releaseHeldLock(): void
    {
        $this->releaseConsumerLock();
    }

    /**
     * The heartbeat after every page: false after a shutdown signal (no further page) or when the lock is lost
     */
    protected function continueAfterPage(): bool
    {
        return !$this->isShutdownRequested() && $this->refreshLock();
    }

    /** The longest pause of a worker: half the lock's lifetime, so the lock never expires while it waits */
    public static function getMaxPauseSeconds(): int
    {
        return max(1, intdiv(static::LOCK_SECONDS, 2));
    }

    /**
     * The pause of a worker after a 503 `TENANT_UNAVAILABLE`: the service's `Retry-After`, at least
     * {@see MIN_TENANT_UNAVAILABLE_SLEEP_SECONDS}, at most the rest of the loop and {@see getMaxPauseSeconds()}
     */
    public static function computeTenantUnavailablePauseSeconds(?int $retryAfterSeconds, int $remainingLoopSeconds): int
    {
        return max(1, min(
            max(static::MIN_TENANT_UNAVAILABLE_SLEEP_SECONDS, (int)$retryAfterSeconds),
            $remainingLoopSeconds,
            static::getMaxPauseSeconds()
        ));
    }

    /**
     * The pause of a worker after a busy service: {@see MIN_BUSY_SERVICE_SLEEP_SECONDS} doubled per refusal in a row,
     * at least the `Retry-After`, at most {@see MAX_BUSY_SERVICE_SLEEP_SECONDS}, the rest of the loop and
     * {@see getMaxPauseSeconds()}
     */
    public static function computeBusyServicePauseSeconds(?int $retryAfterSeconds, int $refusalsInARow, int $remainingLoopSeconds): int
    {
        $backoffSeconds = static::MIN_BUSY_SERVICE_SLEEP_SECONDS * (2 ** min(10, max(0, $refusalsInARow - 1)));
        return max(1, min(
            max($backoffSeconds, (int)$retryAfterSeconds),
            static::MAX_BUSY_SERVICE_SLEEP_SECONDS,
            $remainingLoopSeconds,
            static::getMaxPauseSeconds()
        ));
    }

    /** The pause of a worker while the drive service is busy (a test shortens it) */
    protected function sleepWhileServiceBusy(int $seconds): void
    {
        sleep($seconds);
    }

    /** The pause of a worker while the service answers 503 `TENANT_UNAVAILABLE` (a test shortens it) */
    protected function sleepWhileTenantUnavailable(int $seconds): void
    {
        sleep($seconds);
    }

    /** The pause of a worker before it looks again at a halted consumer (a test shortens it) */
    protected function sleepWhileHalted(int $seconds): void
    {
        sleep($seconds);
    }

    /**
     * Refreshes the run's lock (after every page, {@see DriveFeedConsumerService::consume()}): a long run never
     * outlives it; false = the lock is lost, the run stops
     */
    protected function refreshLock(): bool
    {
        return $this->lockToken !== null && $this->getLockCache()->refreshLock($this->lockKey, $this->lockToken, static::LOCK_SECONDS);
    }
}
