<?php

declare(strict_types=1);

namespace DDD\Symfony\Commands\CloudDriveClient;

use DDD\Domain\AI\Entities\Connections\AgentConnection;
use DDD\Domain\AI\Services\Connections\AgentConnectionsService;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveSpacesService;
use DDD\Infrastructure\Services\AuthService;
use DDD\Infrastructure\Services\DDDService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/**
 * Repairs the bindings of connected drives whose space the drive service no longer holds as theirs (erased, or its id
 * given to another space after the service moved to a new database): each connection with such a binding is synced
 * ({@see ExternalDriveSpacesService::syncSpacesOfConnection()}): the stale binding and its host mirror rows go (no erase
 * in the service), each root still released gets its own space again; the sync also updates the titles of the
 * connection's own spaces and creates spaces for released roots that lack one, as any sync does. A REVOKED connection
 * is not synced (that would erase its own spaces): only its stale bindings lose their host rows. A sync otherwise runs
 * only when the roots of a connection change. Only connections with a stale binding are touched; --dryRun lists them
 * and writes nothing.
 */
#[AsCommand(
    name: 'app:clouddrive:external:repair-stale-bindings',
    description: 'Syncs the connected drives whose binding names a space that is not theirs (erased or reused id); --dryRun writes nothing'
)]
class DriveRepairStaleExternalBindings extends Command
{
    public const string OPTION_CONNECTION = 'connection';

    public const string OPTION_DRY_RUN = 'dryRun';

    protected function configure(): void
    {
        $this
            ->addOption(self::OPTION_CONNECTION, null, InputOption::VALUE_REQUIRED, 'Only this connection id (default: every connection with bindings)')
            ->addOption(self::OPTION_DRY_RUN, null, InputOption::VALUE_NONE, 'List the stale bindings, write nothing');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        ini_set('memory_limit', '1024M');
        set_time_limit(1800);
        $symfonyStyle = new SymfonyStyle($input, $output);
        if (!class_exists(AgentConnectionsService::class)) {
            $symfonyStyle->error('Connected drives need the agent connections of mgamadeus/ddd-agents.');
            return Command::FAILURE;
        }
        $this->setCliAccount();
        $isDryRun = (bool)$input->getOption(self::OPTION_DRY_RUN);
        $externalDriveSpacesService = $this->getExternalDriveSpacesService();
        $agentConnectionsService = $this->getAgentConnectionsService();
        $connectionOption = $input->getOption(self::OPTION_CONNECTION);
        if ($connectionOption !== null && preg_match('/^[1-9][0-9]*$/', (string)$connectionOption) !== 1) {
            $symfonyStyle->error('--connection takes a connection id (digits).');
            return Command::INVALID;
        }
        $agentConnectionIds = $connectionOption !== null ? [(int)$connectionOption] : $externalDriveSpacesService->findConnectionIdsWithBindings();

        $table = new Table($output);
        $table->setHeaders(['Connection', 'Status', 'Stale bindings (space id → root)', 'Outcome']);
        $syncedCount = 0;
        $failedCount = 0;
        foreach ($agentConnectionIds as $agentConnectionId) {
            try {
                $staleBindings = $externalDriveSpacesService->findStaleBindingsOfConnection($agentConnectionId);
            } catch (Throwable $throwable) {
                $table->addRow([$agentConnectionId, '-', '-', 'not checked: ' . mb_substr($throwable->getMessage(), 0, 200)]);
                $failedCount++;
                continue;
            }
            if ($staleBindings->count() === 0) {
                continue;
            }
            $staleTexts = [];
            foreach ($staleBindings->getElements() as $staleBinding) {
                $staleTexts[] = $staleBinding->driveSpaceId . ' → ' . $staleBinding->externalRootItemId;
            }
            $agentConnection = $agentConnectionsService->findIgnoringRights($agentConnectionId);
            if (!$agentConnection instanceof AgentConnection) {
                $table->addRow([$agentConnectionId, '-', implode(', ', $staleTexts), 'connection not found: nothing done']);
                continue;
            }
            // a REVOKED connection: only the stale bindings lose their host rows; its own spaces are left to the revoke
            // (a full sync of it would erase them)
            $isRevoked = $agentConnection->status === AgentConnection::STATUS_REVOKED;
            $outcome = $isRevoked ? 'would delete the stale host rows' : 'would sync';
            if (!$isDryRun) {
                try {
                    if ($isRevoked) {
                        foreach ($staleBindings->getElements() as $staleBinding) {
                            $externalDriveSpacesService->deleteMirrorOfSpace((int)$staleBinding->driveSpaceId);
                        }
                        $outcome = 'stale host rows deleted';
                    } else {
                        $externalDriveSpacesService->syncSpacesOfConnection($agentConnection);
                        $outcome = 'synced';
                    }
                    $syncedCount++;
                } catch (Throwable $throwable) {
                    $outcome = 'failed: ' . mb_substr($throwable->getMessage(), 0, 200);
                    $failedCount++;
                }
            }
            $table->addRow([$agentConnectionId, (string)$agentConnection->status, implode(', ', $staleTexts), $outcome]);
        }
        $table->render();
        $summary = ($isDryRun ? 'Dry run: ' : '') . count($agentConnectionIds) . ' connections checked, '
            . ($isDryRun ? 'nothing written.' : "{$syncedCount} synced, {$failedCount} failed.");
        if ($failedCount > 0) {
            $symfonyStyle->error($summary);
            return Command::FAILURE;
        }
        $symfonyStyle->success($summary);
        return Command::SUCCESS;
    }

    /** The account the command acts as (the default account of CLI operations) */
    protected function setCliAccount(): void
    {
        $defaultAccount = DDDService::instance()->getDefaultAccountForCliOperations();
        if ($defaultAccount) {
            AuthService::instance()->setAccount($defaultAccount);
        }
    }

    protected function getExternalDriveSpacesService(): ExternalDriveSpacesService
    {
        /** @var ExternalDriveSpacesService $externalDriveSpacesService */
        $externalDriveSpacesService = DDDService::instance()->getService(ExternalDriveSpacesService::class);
        return $externalDriveSpacesService;
    }

    protected function getAgentConnectionsService(): AgentConnectionsService
    {
        /** @var AgentConnectionsService $agentConnectionsService */
        $agentConnectionsService = DDDService::instance()->getService(AgentConnectionsService::class);
        return $agentConnectionsService;
    }
}
