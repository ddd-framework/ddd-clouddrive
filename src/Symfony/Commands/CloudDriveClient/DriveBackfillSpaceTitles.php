<?php

declare(strict_types=1);

namespace DDD\Symfony\Commands\CloudDriveClient;

use DDD\Domain\CloudDrive\Services\Anchors\DriveSpaceTitlesService;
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
 * Stores the label of every anchored drive space as its title, in the host's language
 * ({@see DriveSpaceTitlesService::backfillTitles()}; the anchors are the host's DriveSpaceAnchorsService), e.g. after the
 * host connected its anchors or changed a label. A space whose record is gone keeps its title. The spaces of connected
 * drives: a root stored with the generic name "Drive" (a shared drive) or without a kind is read at the provider
 * again, then the titles follow ({@see DriveSpaceTitlesService::backfillExternalDriveTitles()}). Prints every space old
 * → new. With --dryRun nothing is written. The titles then follow renames by themselves (RefreshDriveSpaceTitlesMessage).
 */
#[AsCommand(
    name: 'app:clouddrive:spaces:backfill-titles',
    description: 'Stores the label of every anchored drive space as its title (and heals the root names of connected drives); --dryRun writes nothing'
)]
class DriveBackfillSpaceTitles extends Command
{
    protected function configure(): void
    {
        $this->addOption('dryRun', null, InputOption::VALUE_NONE, 'Show old → new for every space, write nothing');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        ini_set('memory_limit', '1024M');
        set_time_limit(1800);
        $symfonyStyle = new SymfonyStyle($input, $output);
        $defaultAccount = DDDService::instance()->getDefaultAccountForCliOperations();
        if ($defaultAccount) {
            AuthService::instance()->setAccount($defaultAccount);
        }
        $isDryRun = (bool)$input->getOption('dryRun');
        /** @var DriveSpaceTitlesService $driveSpaceTitlesService */
        $driveSpaceTitlesService = DDDService::instance()->getService(DriveSpaceTitlesService::class);
        $driveSpaceTitleChanges = $driveSpaceTitlesService->backfillTitles($isDryRun);
        foreach ($driveSpaceTitlesService->backfillExternalDriveTitles($isDryRun)->getElements() as $driveSpaceTitleChange) {
            $driveSpaceTitleChanges->add($driveSpaceTitleChange);
        }
        $table = new Table($output);
        $table->setHeaders(['Space', 'Kind', 'Title before', 'Title after', 'Outcome']);
        foreach ($driveSpaceTitleChanges->getElements() as $driveSpaceTitleChange) {
            $table->addRow([
                $driveSpaceTitleChange->driveSpaceId,
                $driveSpaceTitleChange->spaceKind,
                (string)$driveSpaceTitleChange->titleBefore,
                (string)$driveSpaceTitleChange->titleAfter,
                $driveSpaceTitleChange->outcome,
            ]);
        }
        $table->render();
        $countsByOutcome = $driveSpaceTitleChanges->countByOutcome();
        $symfonyStyle->success(($isDryRun ? 'Dry run: ' : '') . $driveSpaceTitleChanges->count() . ' spaces; ' . implode(', ', array_map(
            static fn(string $outcome, int $count): string => "$outcome $count",
            array_keys($countsByOutcome),
            $countsByOutcome
        )));
        return Command::SUCCESS;
    }
}
