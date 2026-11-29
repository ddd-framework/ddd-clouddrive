<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\Fakes;

use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Conversations\FileChanges\AIConversationFileChange;
use DDD\Domain\AI\Entities\Drives\AgentDriveMount;
use DDD\Domain\AI\Services\Conversations\FileChanges\AIConversationFileChangesService;
use DDD\Domain\CloudDrive\Services\AI\FileChanges\CloudDriveAgentFileChangesService;
use DDD\Domain\CloudDrive\Services\DriveNodesService;
use DDD\Domain\CloudDrive\Services\DriveVersionsService;

/** The drive tools' record on fakes: versions and their contents in memory, drafts kept instead of written */
class RecordingCloudDriveAgentFileChangesService extends CloudDriveAgentFileChangesService
{
    public ScriptedContentDriveVersionsService $scriptedContentDriveVersionsService;

    public DraftKeepingAIConversationFileChangesService $draftKeepingAIConversationFileChangesService;

    /** @var bool whether the call keeps a record */
    public bool $isCallRecorded = true;

    /** @var bool whether the call runs on a scratch drive */
    public bool $isScratchDriveCall = false;

    public function __construct()
    {
        $this->scriptedContentDriveVersionsService = new ScriptedContentDriveVersionsService();
        $this->draftKeepingAIConversationFileChangesService = new DraftKeepingAIConversationFileChangesService();
    }

    protected function findRecorderOfCall(AgentToolCallProvenance $callProvenance): ?AIConversationFileChangesService
    {
        return $this->isCallRecorded ? $this->draftKeepingAIConversationFileChangesService : null;
    }

    protected function findMountKind(AgentToolCallProvenance $callProvenance, AgentDriveMount $agentDriveMount): string
    {
        if (!$agentDriveMount->isOwnDrive) {
            return AIConversationFileChange::MOUNT_KIND_SHARED_DRIVE;
        }
        return $this->isScratchDriveCall ? AIConversationFileChange::MOUNT_KIND_SCRATCH : AIConversationFileChange::MOUNT_KIND_OWN_DRIVE;
    }

    protected function getDriveVersionsService(): DriveVersionsService
    {
        return $this->scriptedContentDriveVersionsService;
    }

    protected function getDriveNodesService(): DriveNodesService
    {
        return new FixedPathDriveNodesService();
    }
}
