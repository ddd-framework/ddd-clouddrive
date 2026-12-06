<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\AI\Eval;

use DDD\Domain\CloudDrive\Entities\Contexts\DriveCallContext;
use DDD\Domain\AI\Entities\Evals\AgentEvalScope;
use DDD\Domain\AI\Entities\Evals\AgentEvalScratchFiles;
use DDD\Domain\AI\Interfaces\AIConversationProgressReporterInterface;
use DDD\Domain\AI\Services\Eval\AgentEvalWorkspaceParticipant;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\AI\AgentDriveServiceCallsService;
use DDD\Domain\CloudDrive\Services\AI\DriveSpaceMountResolverService;
use DDD\Domain\CloudDrive\Services\DriveCallContextsService;
use DDD\Domain\CloudDrive\Services\DriveMaintenanceService;
use DDD\Domain\CloudDrive\Services\DriveVersionsService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;
use Throwable;

/**
 * Isolates an eval case's drive: the case's workspace key gets a throwaway own drive space on the drive service (key
 * `evalScratch:<workspaceKey>`, decision 11), seeded with the case's `scratchFiles`; while the case runs the agent's
 * own drive is that space and every further mount is read-only; at the case's end the space is erased (kept with
 * `--keepWorkspace`). Every call runs as SYSTEM `system:eval`: K1/K2, the seed files F1/F3/F5 with origin
 * MIGRATED, K8. The scratch space gets the scope keys of the agent space's own drive and of the eval owner's own
 * drive ({@see buildScratchSpaceScopeKeys()}), so the agent's tools reach it without unrestricted rights.
 */
class CloudDriveEvalWorkspaceParticipantService extends Service implements AgentEvalWorkspaceParticipant
{
    public const string SCRATCH_SPACE_KIND = 'evalScratch';

    /** @var string The system job of every call of this participant */
    public const string SYSTEM_JOB = 'eval';

    public function prepareWorkspaceOfCase(
        AgentEvalScope $agentEvalScope,
        string $workspaceKey,
        AgentEvalScratchFiles $agentEvalScratchFiles,
        AIConversationProgressReporterInterface $progressReporter
    ): array {
        $driveSpace = DriveSpace::newInstance();
        $driveSpace->spaceKind = self::SCRATCH_SPACE_KIND;
        $driveSpace->title = 'eval ' . $workspaceKey;
        $driveSpace->audience = DriveSpace::AUDIENCE_INTERNAL;
        $driveSpace = $this->getAgentDriveServiceCallsService()->findOrCreateSpaceByKey(
            DriveSpaceMountResolverService::buildScratchSpaceKey($workspaceKey),
            $driveSpace,
            $this->buildScratchSpaceScopeKeys($agentEvalScope),
            static::SYSTEM_JOB
        );
        $preparedLines = [sprintf('drive: scratch space %d for %s', (int)$driveSpace->id, $workspaceKey)];
        foreach ($agentEvalScratchFiles->getElements() as $agentEvalScratchFile) {
            try {
                $this->getDriveCallContextsService()->runWithContext(
                    DriveCallContext::forSystem(static::SYSTEM_JOB),
                    $this->getDriveVersionsService()->writeFileContent(...),
                    $driveSpace,
                    $agentEvalScratchFile->path,
                    $agentEvalScratchFile->content,
                    null,
                    'eval seed',
                    DriveNode::ORIGIN_MIGRATED
                );
                $preparedLines[] = 'drive: seeded ' . $agentEvalScratchFile->path;
            } catch (Throwable $throwable) {
                // one seed file the drive refuses is reported in the case's lines; the case runs on with the others
                $preparedLines[] = '[ERROR] drive: ' . $agentEvalScratchFile->path . ': ' . $throwable->getMessage();
            }
        }
        return $preparedLines;
    }

    /**
     * The scope keys of a case's scratch drive: those the own drive of the scope's agent space gets, and the own-drive
     * key of the eval's owner account. The agent's file tools call the drive as the conversation's account, so a
     * caller without unrestricted rights reaches the scratch drive through the same grants as its own drive.
     *
     * @return string[]
     */
    protected function buildScratchSpaceScopeKeys(AgentEvalScope $agentEvalScope): array
    {
        $scopeKeys = [];
        $agentSpace = $agentEvalScope->getAgentSpace();
        if ($agentSpace !== null) {
            /** @var DriveSpaceMountResolverService $driveSpaceMountResolverService */
            $driveSpaceMountResolverService = DDDService::instance()->getService(DriveSpaceMountResolverService::class);
            $scopeKeys = $driveSpaceMountResolverService->findOwnDriveScopeKeysOfAgentSpace($agentSpace);
        }
        $scopeKeys[] = $this->getDriveCallContextsService()->getDriveCallContextProvider()->buildOwnDriveScopeKey($agentEvalScope->getOwnerAccountId());
        return array_values(array_unique($scopeKeys));
    }

    public function cleanUpWorkspaceOfCase(string $workspaceKey, AIConversationProgressReporterInterface $progressReporter): array
    {
        $driveSpace = $this->getAgentDriveServiceCallsService()->findSpaceByKey(DriveSpaceMountResolverService::buildScratchSpaceKey($workspaceKey), static::SYSTEM_JOB);
        if ($driveSpace === null) {
            return [];
        }
        /** @var DriveMaintenanceService $driveMaintenanceService */
        $driveMaintenanceService = DDDService::instance()->getService(DriveMaintenanceService::class);
        $resultLines = $this->getDriveCallContextsService()->runWithContext(
            DriveCallContext::forSystem(static::SYSTEM_JOB),
            $driveMaintenanceService->eraseSpace(...), $driveSpace
        );
        return array_map([$this, 'prefixDriveLine'], $resultLines);
    }

    public function prefixDriveLine(string $line): string
    {
        return 'drive: ' . $line;
    }

    protected function getAgentDriveServiceCallsService(): AgentDriveServiceCallsService
    {
        /** @var AgentDriveServiceCallsService $agentDriveServiceCallsService */
        $agentDriveServiceCallsService = DDDService::instance()->getService(AgentDriveServiceCallsService::class);
        return $agentDriveServiceCallsService;
    }

    protected function getDriveCallContextsService(): DriveCallContextsService
    {
        /** @var DriveCallContextsService $driveCallContextsService */
        $driveCallContextsService = DDDService::instance()->getService(DriveCallContextsService::class);
        return $driveCallContextsService;
    }

    protected function getDriveVersionsService(): DriveVersionsService
    {
        /** @var DriveVersionsService $driveVersionsService */
        $driveVersionsService = DDDService::instance()->getService(DriveVersionsService::class);
        return $driveVersionsService;
    }
}
