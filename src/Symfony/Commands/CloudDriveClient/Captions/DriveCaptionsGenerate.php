<?php

declare(strict_types=1);

namespace DDD\Symfony\Commands\CloudDriveClient\Captions;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Services\AI\Captions\DriveCaptionsService;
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
 * Machine captions of pictures without description ({@see DriveCaptionsService::generateCaptions()}): run it as a cron
 * every few minutes for new pictures (the drive service lists each picture once its TILE is READY), or by hand as a
 * backfill or a comparison (`--model`, `--input`, `--nodes`, `--sample`: those pictures again, captioned or not; the
 * new caption replaces the old). Every model call is booked in the AI usage logs under `AI.IMAGE.CAPTION.<INPUT>`.
 * Multi-tenant hosts run it per tenant like their other drive commands.
 */
#[AsCommand(
    name: self::COMMAND_NAME,
    description: 'Captions pictures without description with the host\'s vision model (--dryRun lists them, --model/--input/--nodes/--sample compare models)'
)]
class DriveCaptionsGenerate extends Command
{
    public const string COMMAND_NAME = 'app:clouddrive:captions:generate';

    protected function configure(): void
    {
        $this->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Pictures of this run (default CloudDrive.settings.captions.limit, 100)');
        $this->addOption('dryRun', null, InputOption::VALUE_NONE, 'List the pictures, call no model, write nothing');
        $this->addOption('model', null, InputOption::VALUE_REQUIRED, 'A model of AI.models for this run (default AI.imageCaption.model, else AI.vision.defaultModel)');
        $this->addOption('input', null, InputOption::VALUE_REQUIRED, 'TILE or PREVIEW (default CloudDrive.settings.captions.inputKind)');
        $this->addOption('nodes', null, InputOption::VALUE_REQUIRED, 'Only these files: node ids, comma separated (captioned ones again)');
        $this->addOption('sample', null, InputOption::VALUE_REQUIRED, 'A stable sample of this many pictures, captioned ones again (the same pictures on every run)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $symfonyStyle = new SymfonyStyle($input, $output);
        $defaultAccount = DDDService::instance()->getDefaultAccountForCliOperations();
        if ($defaultAccount) {
            AuthService::instance()->setAccount($defaultAccount);
        }
        $inputKind = $input->getOption('input');
        if ($inputKind !== null && !in_array(strtoupper((string)$inputKind), ['TILE', 'PREVIEW'], true)) {
            $symfonyStyle->error('--input is TILE or PREVIEW.');
            return Command::INVALID;
        }
        $driveNodeIds = array_values(array_filter(array_map('intval', explode(',', (string)$input->getOption('nodes'))), static fn (int $driveNodeId): bool => $driveNodeId > 0));
        $limit = $input->getOption('limit') !== null ? max(1, (int)$input->getOption('limit')) : null;
        $sampleSize = $input->getOption('sample') !== null ? max(1, (int)$input->getOption('sample')) : null;
        /** @var DriveCaptionsService $driveCaptionsService */
        $driveCaptionsService = DDDService::instance()->getService(DriveCaptionsService::class);
        $driveCaptionRun = $driveCaptionsService->generateCaptions(
            $limit,
            (bool)$input->getOption('dryRun'),
            $input->getOption('model') !== null ? (string)$input->getOption('model') : null,
            $inputKind !== null ? strtoupper((string)$inputKind) : null,
            $driveNodeIds,
            $sampleSize
        );
        if ($driveCaptionRun->offReason !== null) {
            $symfonyStyle->warning('No captions: ' . $driveCaptionRun->offReason);
            return Command::SUCCESS;
        }
        $table = new Table($output);
        $table->setHeaders(['Node', 'Name', 'Outcome', 'Input', 'Tokens in/out', 'USD', 'Caption or reason']);
        foreach ($driveCaptionRun->entries->getElements() as $driveCaptionRunEntry) {
            $table->addRow([
                $driveCaptionRunEntry->driveNodeId,
                DriveNode::escapeUnsafeNameCharacters($driveCaptionRunEntry->name),
                $driveCaptionRunEntry->outcome,
                (string)$driveCaptionRunEntry->inputKind . ($driveCaptionRunEntry->isSecondPass ? ' (2nd)' : ''),
                $driveCaptionRunEntry->inputTokens !== null ? $driveCaptionRunEntry->inputTokens . '/' . (int)$driveCaptionRunEntry->outputTokens : '',
                $driveCaptionRunEntry->costInUSD !== null ? number_format($driveCaptionRunEntry->costInUSD, 5) : '',
                DriveNode::escapeUnsafeNameCharacters(mb_substr((string)($driveCaptionRunEntry->captionText ?? $driveCaptionRunEntry->reason), 0, 120)),
            ]);
        }
        $table->render();
        $countsByOutcome = $driveCaptionRun->entries->countByOutcome();
        $symfonyStyle->success(sprintf(
            '%s%d pictures, model %s, input %s; %s; %.4f USD',
            $driveCaptionRun->isDryRun ? 'Dry run: ' : '',
            $driveCaptionRun->entries->count(),
            (string)$driveCaptionRun->model,
            $driveCaptionRun->inputKind,
            implode(', ', array_map(static fn (string $outcome, int $count): string => "$outcome $count", array_keys($countsByOutcome), $countsByOutcome)) ?: 'nothing to do',
            $driveCaptionRun->entries->sumCostInUSD()
        ));
        return Command::SUCCESS;
    }
}
