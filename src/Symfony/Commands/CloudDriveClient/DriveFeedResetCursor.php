<?php

declare(strict_types=1);

namespace DDD\Symfony\Commands\CloudDriveClient;

use DDD\Domain\CloudDrive\Services\Feed\DriveFeedConsumerService;
use DDD\Infrastructure\Services\DDDService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The host side of the restore drill ({@see DriveFeedConsumerService::resetCursorOfConsumer()}): after the drive
 * service was restored and started a new feed epoch (`app:drive:feed:new-epoch` on the service), a consumer halted with
 * `CURSOR_FROM_OTHER_EPOCH` starts its feed over: cursor and epoch go, halt and error count are cleared, the next run of
 * `app:clouddrive:feed:consume` reads from the start and takes the new epoch (the handlers are idempotent). Without
 * `--to-start` it only shows the consumer's state.
 */
#[AsCommand(
    name: 'app:clouddrive:feed:reset-cursor',
    description: 'Starts a drive feed consumer over from the start (cursor and epoch reset, halt cleared): the restore drill'
)]
class DriveFeedResetCursor extends Command
{
    protected function configure(): void
    {
        $this->addOption('consumer', null, InputOption::VALUE_REQUIRED, 'Consumer name (its own cursor row)', DriveFeedConsumerService::DEFAULT_CONSUMER_NAME);
        $this->addOption('to-start', null, InputOption::VALUE_NONE, 'Reset cursor and epoch: the next run reads the feed from its start');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $symfonyStyle = new SymfonyStyle($input, $output);
        $consumerName = (string)$input->getOption('consumer');
        /** @var DriveFeedConsumerService $driveFeedConsumerService */
        $driveFeedConsumerService = DDDService::instance()->getService(DriveFeedConsumerService::class);
        $cursorRow = $driveFeedConsumerService->findCursorRowOfConsumer($consumerName);
        $stateBefore = sprintf(
            'cursor %s, epoch %s, %s',
            $cursorRow?->cursor ?? 'start',
            $cursorRow?->epoch ?? 'none',
            $cursorRow?->haltReasonCode !== null ? 'halted (' . $cursorRow->haltReasonCode . ')' : 'not halted'
        );
        if (!$input->getOption('to-start')) {
            $symfonyStyle->error(sprintf('Consumer "%s": %s. Pass --to-start to read the feed from its start again.', $consumerName, $stateBefore));
            return Command::INVALID;
        }
        $driveFeedConsumerService->resetCursorOfConsumer($consumerName);
        $symfonyStyle->success(sprintf(
            'Consumer "%s" was at %s; now at the start without epoch. The next app:clouddrive:feed:consume reads from the start.',
            $consumerName,
            $stateBefore
        ));
        return Command::SUCCESS;
    }
}
