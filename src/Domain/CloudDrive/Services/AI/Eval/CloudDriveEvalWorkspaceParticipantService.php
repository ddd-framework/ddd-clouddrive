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
 * MIGRATED, K8.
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
            [],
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
