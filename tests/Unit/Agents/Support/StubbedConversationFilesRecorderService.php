<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents\Support;

use DDD\Domain\AI\Entities\Conversations\FileChanges\AgentConversationFileOrigin;
use DDD\Domain\AI\Entities\Conversations\FileChanges\AIConversationFileChange;
use DDD\Domain\AI\Entities\Conversations\FileChanges\AIConversationFileChangeDrafts;
use DDD\Domain\AI\Entities\Conversations\FileChanges\AIConversationFileChanges;
use DDD\Domain\AI\Services\Conversations\FileChanges\AIConversationFileChangesService;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\AI\ConversationFiles\CloudDriveAgentConversationFilesRecorderService;

/**
 * The drive's recorder of downloaded files without a drive: spaces by mount name and nodes by path are given, the
 * lookups and the one write are recorded
 */
class StubbedConversationFilesRecorderService extends CloudDriveAgentConversationFilesRecorderService
{
    /** @var array<string, DriveSpace|null> Spaces by mount name ('' = the own drive) */
    public array $driveSpacesByMountKey = [];

    /** @var array<string, DriveNode> Nodes by path */
    public array $driveNodesByPath = [];

    /** @var string[] The mount names looked up ('' = the own drive) */
    public array $mountLookups = [];

    /** @var string[] The paths looked up */
    public array $pathLookups = [];

    /** @var AIConversationFileChangeDrafts[] The drafts of each write */
    public array $writtenDraftSets = [];

    protected function findDriveSpaceOfMount(AgentConversationFileOrigin $agentConversationFileOrigin, ?string $mountName): ?DriveSpace
    {
        $this->mountLookups[] = $mountName ?? '';
        return $this->driveSpacesByMountKey[$mountName ?? ''] ?? null;
    }

    protected function findNodeOfPath(AgentConversationFileOrigin $agentConversationFileOrigin, DriveSpace $driveSpace, string $path): ?DriveNode
    {
        $this->pathLookups[] = $path;
        return $this->driveNodesByPath[$path] ?? null;
    }

    protected function getAIConversationFileChangesService(): AIConversationFileChangesService
    {
        $recorder = $this;
        return new class ($recorder) extends AIConversationFileChangesService {
            public function __construct(protected StubbedConversationFilesRecorderService $recorder)
            {
            }

            public function recordFileChangesOfOrigin(AgentConversationFileOrigin $agentConversationFileOrigin, AIConversationFileChangeDrafts $fileChangeDrafts): AIConversationFileChanges
            {
                $this->recorder->writtenDraftSets[] = $fileChangeDrafts;
                $fileChanges = new AIConversationFileChanges();
                foreach ($fileChangeDrafts->getElements() as $fileChangeDraft) {
                    $fileChange = new AIConversationFileChange();
                    $fileChange->path = $fileChangeDraft->path;
                    $fileChanges->add($fileChange);
                }
                return $fileChanges;
            }
        };
    }
}
