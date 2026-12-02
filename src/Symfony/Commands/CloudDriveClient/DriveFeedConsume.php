<?php

declare(strict_types=1);

namespace DDD\Symfony\Commands\CloudDriveClient;

use DDD\Domain\CloudDrive\Services\Feed\DriveFeedConsumerService;
use DDD\Infrastructure\Cache\Cache;
use DDD\Infrastructure\Services\DDDService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Reads the drive service's change feed from the consumer's stored cursor and acts on PURGED, SPACE_ERASED and
 * TRANSFER_PREPARED ({@see DriveFeedConsumerService}); effects and cursor commit together per page. A cron every
 * minute, or `--loopSeconds` for a worker. One run per consumer at a time (a cache lock, refreshed after every page;
 * a run whose lock is lost stops). A halted consumer (cursor from another epoch) ends with failure until
 * `app:clouddrive:feed:reset-cursor`.
 */
#[AsCommand(
    name: 'app:clouddrive:feed:consume',
    description: 'Consumes the drive change feed (PURGED, SPACE_ERASED, TRANSFER_PREPARED) from the stored cursor'
)]
class DriveFeedConsume extends Command
{
    public const string LOCK_KEY_PREFIX = 'clouddrive_feed_consume_';

    public const int LOCK_SECONDS = 300;

    protected string $lockKey = '';

    protected ?string $lockToken = null;

    protected function configure(): void
    {
        $this->addOption('consumer', null, InputOption::VALUE_REQUIRED, 'Consumer name (its own cursor row)', DriveFeedConsumerService::DEFAULT_CONSUMER_NAME);
        $this->addOption('pageSize', null, InputOption::VALUE_REQUIRED, 'Events per page (at most ' . DriveFeedConsumerService::MAX_PAGE_SIZE . ')', (string)DriveFeedConsumerService::DEFAULT_PAGE_SIZE);
        $this->addOption('maxPages', null, InputOption::VALUE_REQUIRED, 'Pages per run', '100');
        $this->addOption('loopSeconds', null, InputOption::VALUE_REQUIRED, 'Keep consuming this long (0: one run)', '0');
        $this->addOption('sleepSeconds', null, InputOption::VALUE_REQUIRED, 'Pause after a run that caught up', '2');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $symfonyStyle = new SymfonyStyle($input, $output);
        $consumerName = (string)$input->getOption('consumer');
        $cache = Cache::instance(Cache::CACHE_GROUP_REDIS);
        $lockToken = $cache->acquireLock(static::LOCK_KEY_PREFIX . $consumerName, static::LOCK_SECONDS);
        $this->lockKey = static::LOCK_KEY_PREFIX . $consumerName;
        $this->lockToken = $lockToken;
        if ($lockToken === null) {
            $symfonyStyle->note(sprintf('Consumer "%s" runs elsewhere; nothing done.', $consumerName));
            return Command::SUCCESS;
        }
        try {
            /** @var DriveFeedConsumerService $driveFeedConsumerService */
            $driveFeedConsumerService = DDDService::instance()->getService(DriveFeedConsumerService::class);
            $loopEndsAt = time() + max(0, (int)$input->getOption('loopSeconds'));
            do {
                $driveFeedConsumeResult = $driveFeedConsumerService->consume($consumerName, (int)$input->getOption('pageSize'), (int)$input->getOption('maxPages'), $this->refreshLock(...));
                if ($driveFeedConsumeResult->isHalted) {
                    $symfonyStyle->error(sprintf(
                        'Consumer "%s" is halted (%s) at cursor %s; see the issue log, then run app:clouddrive:feed:reset-cursor --consumer=%s --to-start.',
                        $consumerName,
                        (string)$driveFeedConsumeResult->haltReasonCode,
                        $driveFeedConsumeResult->cursorBefore ?? 'start',
                        $consumerName
                    ));
                    return Command::FAILURE;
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
                    sleep(max(1, (int)$input->getOption('sleepSeconds')));
                }
            } while (time() < $loopEndsAt);
        } finally {
            $cache->releaseLock(static::LOCK_KEY_PREFIX . $consumerName, $lockToken);
        }
        return Command::SUCCESS;
    }

    /**
     * Refreshes the run's lock (after every page, {@see DriveFeedConsumerService::consume()}): a long run never
     * outlives it; false = the lock is lost, the run stops
     */
    protected function refreshLock(): bool
    {
        return $this->lockToken !== null && Cache::instance(Cache::CACHE_GROUP_REDIS)->refreshLock($this->lockKey, $this->lockToken, static::LOCK_SECONDS);
    }
}
