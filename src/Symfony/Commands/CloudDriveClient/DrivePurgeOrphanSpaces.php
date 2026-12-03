<?php

declare(strict_types=1);

namespace DDD\Symfony\Commands\CloudDriveClient;

use DDD\Domain\CloudDrive\Services\Anchors\DriveOrphanSpacesService;
use DDD\Infrastructure\Services\AuthService;
use DDD\Infrastructure\Services\DDDService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Erases the drive spaces nobody needs any more: empty spaces whose record is gone (the host's anchors,
 * DriveSpaceAnchorsService::resolveAnchor()) and eval scratch spaces older than --evalScratchMinAgeHours (24). A space
 * with files whose record is gone is never touched, only listed (KEEP_HAS_CONTENT). Prints every candidate with its
 * action and reason; rule: {@see DriveOrphanSpacesService}. Run with --dryRun first.
 */
#[AsCommand(
    name: 'app:clouddrive:spaces:purge-orphans',
    description: 'Erases empty drive spaces whose record is gone and old eval scratch spaces; spaces with files are only listed; --dryRun erases nothing'
)]
class DrivePurgeOrphanSpaces extends Command
{
    protected function configure(): void
    {
        $this
            ->addOption('dryRun', null, InputOption::VALUE_NONE, 'List every candidate with action and reason, erase nothing')
            ->addOption('evalScratchMinAgeHours', null, InputOption::VALUE_REQUIRED, 'Erase eval scratch spaces only when older than this', (string)DriveOrphanSpacesService::DEFAULT_EVAL_SCRATCH_MIN_AGE_HOURS);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        ini_set('memory_limit', '1024M');
        set_time_limit(3600);
        $symfonyStyle = new SymfonyStyle($input, $output);
        $defaultAccount = DDDService::instance()->getDefaultAccountForCliOperations();
        if ($defaultAccount) {
            AuthService::instance()->setAccount($defaultAccount);
        }
        $isDryRun = (bool)$input->getOption('dryRun');
        $evalScratchMinAgeHours = max(1, (int)$input->getOption('evalScratchMinAgeHours'));
        /** @var DriveOrphanSpacesService $driveOrphanSpacesService */
        $driveOrphanSpacesService = DDDService::instance()->getService(DriveOrphanSpacesService::class);
        $driveOrphanSpaceDecisions = $driveOrphanSpacesService->purgeOrphanSpaces($isDryRun, $evalScratchMinAgeHours);
        $table = new Table($output);
        $table->setHeaders(['Space', 'Kind', 'Key', 'Title', 'Files', 'Bytes', 'Action', 'Reason']);
        foreach ($driveOrphanSpaceDecisions->getElements() as $driveOrphanSpaceDecision) {
            $table->addRow([
                $driveOrphanSpaceDecision->driveSpaceId,
                $driveOrphanSpaceDecision->spaceKind,
                $driveOrphanSpaceDecision->spaceKey,
                mb_strimwidth($driveOrphanSpaceDecision->title, 0, 48, '…'),
                $driveOrphanSpaceDecision->fileCount,
                $driveOrphanSpaceDecision->usedBytes,
                $driveOrphanSpaceDecision->action,
                $driveOrphanSpaceDecision->reason,
            ]);
        }
        $table->render();
        $countsByAction = $driveOrphanSpaceDecisions->countByAction();
        $summary = ($isDryRun ? 'Dry run: ' : '') . $driveOrphanSpaceDecisions->count() . ' candidates; ' . implode(', ', array_map(
            static fn(string $action, int $count): string => "$action $count",
            array_keys($countsByAction),
            $countsByAction
        ));
        if (($countsByAction[DriveOrphanSpacesService::ACTION_ERROR] ?? 0) > 0) {
            $symfonyStyle->error($summary);
            return Command::FAILURE;
        }
        $symfonyStyle->success($summary);
        return Command::SUCCESS;
    }
}
