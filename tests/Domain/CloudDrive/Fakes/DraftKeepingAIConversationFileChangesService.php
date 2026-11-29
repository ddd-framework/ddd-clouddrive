<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\Fakes;

use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Conversations\FileChanges\AIConversationFileChange;
use DDD\Domain\AI\Entities\Conversations\FileChanges\AIConversationFileChangeDraft;
use DDD\Domain\AI\Entities\Conversations\FileChanges\AIConversationFileChangeSettings;
use DDD\Domain\AI\Services\Conversations\FileChanges\AIConversationFileChangesService;

/** The agent's record of file changes keeping the drafts it is handed, without a database */
class DraftKeepingAIConversationFileChangesService extends AIConversationFileChangesService
{
    /** @var AIConversationFileChangeDraft[] */
    public array $fileChangeDrafts = [];

    public AIConversationFileChangeSettings $settings;

    public function __construct()
    {
        $this->settings = new AIConversationFileChangeSettings();
    }

    public function getSettings(): AIConversationFileChangeSettings
    {
        return $this->settings;
    }

    public function recordFileChange(AgentToolCallProvenance $callProvenance, AIConversationFileChangeDraft $fileChangeDraft): ?AIConversationFileChange
    {
        $this->fileChangeDrafts[] = $fileChangeDraft;
        return null;
    }
}
