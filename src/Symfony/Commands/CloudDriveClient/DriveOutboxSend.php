<?php

declare(strict_types=1);

namespace DDD\Symfony\Commands\CloudDriveClient;

use DDD\Domain\CloudDrive\Services\Outbox\DriveOutboxService;
use DDD\Infrastructure\Cache\Cache;
use DDD\Infrastructure\Services\DDDService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Sends the due calls of the host outbox to the drive service ({@see DriveOutboxService}), each with the operation
 * key fixed at enqueue; failures wait with a backoff and are given up (and reported to the issue log) after 24 h.
 * A cron every minute, or `--loopSeconds` for a worker. One sender at a time (a cache lock, refreshed after every entry; a run whose lock is lost stops).
 */
#[AsCommand(
    name: 'app:clouddrive:outbox:send',
    description: 'Sends the due calls of the drive outbox (retries with the same operation key, gives up after 24 h with an issue report)'
)]
class DriveOutboxSend extends Command
{
    public const string LOCK_KEY = 'clouddrive_outbox_send';

    public const int LOCK_SECONDS = 300;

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
        $cache = Cache::instance(Cache::CACHE_GROUP_REDIS);
        $lockToken = $cache->acquireLock(static::LOCK_KEY, static::LOCK_SECONDS);
        $this->lockToken = $lockToken;
        if ($lockToken === null) {
            $symfonyStyle->note('Another sender runs; nothing done.');
            return Command::SUCCESS;
        }
        try {
            /** @var DriveOutboxService $driveOutboxService */
            $driveOutboxService = DDDService::instance()->getService(DriveOutboxService::class);
            $loopEndsAt = time() + max(0, (int)$input->getOption('loopSeconds'));
            do {
                $driveOutboxSendResult = $driveOutboxService->sendDueEntries((int)$input->getOption('limit'), $this->refreshLock(...));
                $symfonyStyle->text(sprintf(
                    'sent %d (replayed %d), retry later %d, given up %d, held back behind an older call %d',
                    $driveOutboxSendResult->sentCount,
                    $driveOutboxSendResult->replayedCount,
                    $driveOutboxSendResult->retryCount,
                    $driveOutboxSendResult->gaveUpCount,
                    $driveOutboxSendResult->heldBackCount
                ));
                if ($driveOutboxSendResult->isLockLost || !$this->refreshLock()) {
                    $symfonyStyle->warning('The outbox lock was lost; this run stops.');
                    return Command::SUCCESS;
                }
                if (time() < $loopEndsAt) {
                    sleep(max(1, (int)$input->getOption('sleepSeconds')));
                }
            } while (time() < $loopEndsAt);
        } finally {
            $cache->releaseLock(static::LOCK_KEY, $lockToken);
        }
        return Command::SUCCESS;
    }

    /** Refreshes the sender's lock (after every entry): false = the lock is lost, the run stops */
    protected function refreshLock(): bool
    {
        return $this->lockToken !== null && Cache::instance(Cache::CACHE_GROUP_REDIS)->refreshLock(static::LOCK_KEY, $this->lockToken, static::LOCK_SECONDS);
    }
}
