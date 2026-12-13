<?php

declare(strict_types=1);

namespace DDD\Symfony\Commands\CloudDriveClient\Captions;

use DDD\Domain\CloudDrive\Entities\Captions\DriveCaptionRun;
use DDD\Domain\CloudDrive\Entities\Captions\DriveCaptionRunEntry;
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
 *
 * `--output=json` prints the run as one JSON object (full caption text, model, input kind and tokens per picture: two
 * models compared on the whole text). `--concurrency=N` (1 to {@see MAX_CONCURRENCY}) splits the pictures of the run
 * over N processes of this command (each `--nodes=… --output=json`, the same environment). Every written caption puts
 * its file into the drive service's CHANGE lane of the content index: a large backfill with a high concurrency fills
 * that lane, and fresh uploads wait behind it.
 */
#[AsCommand(
    name: self::COMMAND_NAME,
    description: 'Captions pictures without description with the host\'s vision model (--dryRun lists them, --model/--input/--nodes/--sample compare models, --output=json, --concurrency)'
)]
class DriveCaptionsGenerate extends Command
{
    public const string COMMAND_NAME = 'app:clouddrive:captions:generate';

    public const string OUTPUT_TABLE = 'table';

    public const string OUTPUT_JSON = 'json';

    public const int MAX_CONCURRENCY = 8;

    /** Characters of a caption in the table (`--output=json` prints the whole text) */
    public const int TABLE_CAPTION_LENGTH = 120;

    protected function configure(): void
    {
        $this->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Pictures of this run (default CloudDrive.settings.captions.limit, 100)');
        $this->addOption('dryRun', null, InputOption::VALUE_NONE, 'List the pictures, call no model, write nothing');
        $this->addOption('model', null, InputOption::VALUE_REQUIRED, 'A model of AI.models for this run (default AI.imageCaption.model, else AI.vision.defaultModel)');
        $this->addOption('input', null, InputOption::VALUE_REQUIRED, 'TILE or PREVIEW (default CloudDrive.settings.captions.inputKind)');
        $this->addOption('nodes', null, InputOption::VALUE_REQUIRED, 'Only these files: node ids, comma separated (captioned ones again)');
        $this->addOption('sample', null, InputOption::VALUE_REQUIRED, 'A stable sample of this many pictures, captioned ones again (the same pictures on every run)');
        $this->addOption('output', null, InputOption::VALUE_REQUIRED, 'table, or json: the whole run with the full caption, model, input and tokens per picture', self::OUTPUT_TABLE);
        $this->addOption('concurrency', null, InputOption::VALUE_REQUIRED, 'Pictures captioned at once, 1 to ' . self::MAX_CONCURRENCY . ' (processes of this command; a large backfill fills the CHANGE lane of the content index)', '1');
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
        $outputFormat = strtolower((string)$input->getOption('output'));
        if (!in_array($outputFormat, [self::OUTPUT_TABLE, self::OUTPUT_JSON], true)) {
            $symfonyStyle->error('--output is table or json.');
            return Command::INVALID;
        }
        $concurrency = (int)$input->getOption('concurrency');
        if ($concurrency < 1 || $concurrency > self::MAX_CONCURRENCY) {
            $symfonyStyle->error('--concurrency is 1 to ' . self::MAX_CONCURRENCY . '.');
            return Command::INVALID;
        }
        $driveNodeIds = array_values(array_filter(array_map('intval', explode(',', (string)$input->getOption('nodes'))), static fn (int $driveNodeId): bool => $driveNodeId > 0));
        $limit = $input->getOption('limit') !== null ? max(1, (int)$input->getOption('limit')) : null;
        $sampleSize = $input->getOption('sample') !== null ? max(1, (int)$input->getOption('sample')) : null;
        $modelName = $input->getOption('model') !== null ? (string)$input->getOption('model') : null;
        $inputKind = $inputKind !== null ? strtoupper((string)$inputKind) : null;
        $isDryRun = (bool)$input->getOption('dryRun');
        /** @var DriveCaptionsService $driveCaptionsService */
        $driveCaptionsService = DDDService::instance()->getService(DriveCaptionsService::class);
        if ($concurrency > 1 && !$isDryRun) {
            // the pictures of the run first (no model call), then split over the processes
            $driveCaptionRun = $driveCaptionsService->generateCaptions($limit, true, $modelName, $inputKind, $driveNodeIds, $sampleSize);
            if ($driveCaptionRun->offReason === null) {
                $driveCaptionRun = $this->captionInProcesses($driveCaptionRun, $concurrency, $modelName, $inputKind);
            }
        } else {
            $driveCaptionRun = $driveCaptionsService->generateCaptions($limit, $isDryRun, $modelName, $inputKind, $driveNodeIds, $sampleSize);
        }
        if ($outputFormat === self::OUTPUT_JSON) {
            $output->writeln(static::buildJson($driveCaptionRun));
            return Command::SUCCESS;
        }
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
                DriveNode::escapeUnsafeNameCharacters(mb_substr((string)($driveCaptionRunEntry->captionText ?? $driveCaptionRunEntry->reason), 0, self::TABLE_CAPTION_LENGTH)),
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

    /**
     * The run as one JSON object: `isDryRun`, `offReason`, `model`, `inputKind`, `costInUSD`, `countsByOutcome` and
     * `entries` (per picture: node, name, outcome, reason, model, input kind, second pass, tokens, cost, the full
     * caption text)
     */
    public static function buildJson(DriveCaptionRun $driveCaptionRun): string
    {
        $entries = [];
        foreach ($driveCaptionRun->entries->getElements() as $driveCaptionRunEntry) {
            $entries[] = [
                'driveNodeId' => $driveCaptionRunEntry->driveNodeId,
                'name' => $driveCaptionRunEntry->name,
                'outcome' => $driveCaptionRunEntry->outcome,
                'reason' => $driveCaptionRunEntry->reason,
                'model' => $driveCaptionRunEntry->model ?? $driveCaptionRun->model,
                'inputKind' => $driveCaptionRunEntry->inputKind,
                'isSecondPass' => $driveCaptionRunEntry->isSecondPass,
                'inputTokens' => $driveCaptionRunEntry->inputTokens,
                'outputTokens' => $driveCaptionRunEntry->outputTokens,
                'costInUSD' => $driveCaptionRunEntry->costInUSD,
                'captionText' => $driveCaptionRunEntry->captionText,
            ];
        }
        return (string)json_encode([
            'isDryRun' => $driveCaptionRun->isDryRun,
            'offReason' => $driveCaptionRun->offReason,
            'model' => $driveCaptionRun->model,
            'inputKind' => $driveCaptionRun->inputKind,
            'costInUSD' => $driveCaptionRun->entries->sumCostInUSD(),
            'countsByOutcome' => (object)$driveCaptionRun->entries->countByOutcome(),
            'entries' => $entries,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * The entries of a JSON run printed by {@see buildJson()} (a process of {@see captionInProcesses()}), added to
     * `$driveCaptionRun`; false when the text holds no run
     */
    public static function addEntriesFromJson(DriveCaptionRun $driveCaptionRun, string $jsonText): bool
    {
        $jsonLine = '';
        foreach (array_reverse(explode("\n", trim($jsonText))) as $line) {
            if (str_starts_with(trim($line), '{')) {
                $jsonLine = trim($line);
                break;
            }
        }
        $decoded = json_decode($jsonLine, true);
        if (!is_array($decoded) || !is_array($decoded['entries'] ?? null)) {
            return false;
        }
        foreach ($decoded['entries'] as $entryValues) {
            if (!is_array($entryValues)) {
                continue;
            }
            $driveCaptionRunEntry = new DriveCaptionRunEntry();
            $driveCaptionRunEntry->driveNodeId = (int)($entryValues['driveNodeId'] ?? 0);
            $driveCaptionRunEntry->name = (string)($entryValues['name'] ?? '');
            $driveCaptionRunEntry->outcome = (string)($entryValues['outcome'] ?? DriveCaptionRunEntry::OUTCOME_FAILED);
            $driveCaptionRunEntry->reason = isset($entryValues['reason']) ? (string)$entryValues['reason'] : null;
            $driveCaptionRunEntry->model = isset($entryValues['model']) ? (string)$entryValues['model'] : null;
            $driveCaptionRunEntry->inputKind = isset($entryValues['inputKind']) ? (string)$entryValues['inputKind'] : null;
            $driveCaptionRunEntry->isSecondPass = (bool)($entryValues['isSecondPass'] ?? false);
            $driveCaptionRunEntry->inputTokens = isset($entryValues['inputTokens']) ? (int)$entryValues['inputTokens'] : null;
            $driveCaptionRunEntry->outputTokens = isset($entryValues['outputTokens']) ? (int)$entryValues['outputTokens'] : null;
            $driveCaptionRunEntry->costInUSD = isset($entryValues['costInUSD']) ? (float)$entryValues['costInUSD'] : null;
            $driveCaptionRunEntry->captionText = isset($entryValues['captionText']) ? (string)$entryValues['captionText'] : null;
            $driveCaptionRun->entries->add($driveCaptionRunEntry);
        }
        return true;
    }

    /**
     * The node ids of a run split round-robin into at most `$concurrency` groups (the run's order kept per group)
     *
     * @param int[] $driveNodeIds
     * @return int[][] the groups (a flat list of node id lists)
     */
    public static function splitNodeIdsIntoGroups(array $driveNodeIds, int $concurrency): array
    {
        $groups = [];
        foreach (array_values($driveNodeIds) as $position => $driveNodeId) {
            $groups[$position % max(1, $concurrency)][] = $driveNodeId;
        }
        return array_values($groups);
    }

    /**
     * Captions the pictures listed by a dry run in up to `$concurrency` processes of this command (each with its
     * share as `--nodes`, `--output=json`, the same environment and model); a process that fails gives its pictures
     * the outcome FAILED with its error output
     */
    protected function captionInProcesses(DriveCaptionRun $dryDriveCaptionRun, int $concurrency, ?string $modelName, ?string $inputKind): DriveCaptionRun
    {
        $driveCaptionRun = new DriveCaptionRun();
        $driveCaptionRun->model = $dryDriveCaptionRun->model;
        $driveCaptionRun->inputKind = $dryDriveCaptionRun->inputKind;
        $driveNodeIds = array_map(static fn (DriveCaptionRunEntry $driveCaptionRunEntry): int => $driveCaptionRunEntry->driveNodeId, $dryDriveCaptionRun->entries->getElements());
        $namesByNodeId = [];
        foreach ($dryDriveCaptionRun->entries->getElements() as $driveCaptionRunEntry) {
            $namesByNodeId[$driveCaptionRunEntry->driveNodeId] = $driveCaptionRunEntry->name;
        }
        $consolePath = $this->findConsolePath();
        $runningProcesses = [];
        foreach (static::splitNodeIdsIntoGroups($driveNodeIds, $concurrency) as $groupNodeIds) {
            // fixed arguments: this command, integer node ids, the run's own model and input (no shell)
            $commandArguments = [PHP_BINARY, $consolePath, self::COMMAND_NAME, '--nodes=' . implode(',', $groupNodeIds), '--limit=' . count($groupNodeIds), '--output=' . self::OUTPUT_JSON, '--no-interaction'];
            if ($modelName !== null) {
                $commandArguments[] = '--model=' . $modelName;
            }
            if ($inputKind !== null) {
                $commandArguments[] = '--input=' . $inputKind;
            }
            // the error output goes to a file: a process logging much never blocks on a full pipe
            $errorOutputPath = (string)tempnam(sys_get_temp_dir(), 'clouddrive-captions-');
            $pipes = [];
            $process = proc_open($commandArguments, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $errorOutputPath, 'w']], $pipes);
            if (!is_resource($process)) {
                @unlink($errorOutputPath);
                static::addFailedEntries($driveCaptionRun, $groupNodeIds, $namesByNodeId, 'the caption process did not start');
                continue;
            }
            $runningProcesses[] = ['process' => $process, 'pipes' => $pipes, 'nodeIds' => $groupNodeIds, 'errorOutputPath' => $errorOutputPath];
        }
        foreach ($runningProcesses as $runningProcess) {
            $standardOutput = (string)stream_get_contents($runningProcess['pipes'][1]);
            fclose($runningProcess['pipes'][1]);
            $exitCode = proc_close($runningProcess['process']);
            $errorOutput = (string)@file_get_contents($runningProcess['errorOutputPath']);
            @unlink($runningProcess['errorOutputPath']);
            if ($exitCode !== 0 || !static::addEntriesFromJson($driveCaptionRun, $standardOutput)) {
                static::addFailedEntries($driveCaptionRun, $runningProcess['nodeIds'], $namesByNodeId, 'the caption process failed (exit ' . $exitCode . '): ' . mb_substr(trim($errorOutput !== '' ? $errorOutput : $standardOutput), -300));
            }
        }
        return $driveCaptionRun;
    }

    /** The console script the processes of {@see captionInProcesses()} run (this process's own) */
    protected function findConsolePath(): string
    {
        return (string)($_SERVER['argv'][0] ?? 'bin/console');
    }

    /**
     * @param int[] $driveNodeIds
     * @param array<int, string> $namesByNodeId node id => name (method-local lookup)
     */
    protected static function addFailedEntries(DriveCaptionRun $driveCaptionRun, array $driveNodeIds, array $namesByNodeId, string $reason): void
    {
        foreach ($driveNodeIds as $driveNodeId) {
            $driveCaptionRunEntry = new DriveCaptionRunEntry();
            $driveCaptionRunEntry->driveNodeId = $driveNodeId;
            $driveCaptionRunEntry->name = $namesByNodeId[$driveNodeId] ?? '';
            $driveCaptionRunEntry->outcome = DriveCaptionRunEntry::OUTCOME_FAILED;
            $driveCaptionRunEntry->reason = $reason;
            $driveCaptionRun->entries->add($driveCaptionRunEntry);
        }
    }
}
