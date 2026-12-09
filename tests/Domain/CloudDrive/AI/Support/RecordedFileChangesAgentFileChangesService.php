<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support;

use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Conversations\AIConversation;
use DDD\Domain\AI\Entities\Conversations\FileChanges\AIConversationFileChanges;
use DDD\Domain\AI\Services\Conversations\FileChanges\AIConversationFileChangesService;
use DDD\Domain\CloudDrive\Services\AI\FileChanges\CloudDriveAgentFileChangesService;
use ReflectionClass;

/** The file changes service over a fixed record of the conversation tree's file changes, no database */
class RecordedFileChangesAgentFileChangesService extends CloudDriveAgentFileChangesService
{
    public AIConversationFileChanges $recordedFileChanges;

    protected function findRecorderOfCall(AgentToolCallProvenance $callProvenance): ?AIConversationFileChangesService
    {
        $recordedFileChanges = $this->recordedFileChanges;
        /** @var AIConversationFileChangesService $fileChangesService */
        $fileChangesService = (new ReflectionClass(new class extends AIConversationFileChangesService {
            public ?AIConversationFileChanges $fixedFileChanges = null;

            public function __construct()
            {
            }

            public function findOfConversationTree(AIConversation $conversation): AIConversationFileChanges
            {
                return $this->fixedFileChanges ?? AIConversationFileChanges::newInstance();
            }
        }))->newInstanceWithoutConstructor();
        $fileChangesService->fixedFileChanges = $recordedFileChanges;
        return $fileChangesService;
    }
}
