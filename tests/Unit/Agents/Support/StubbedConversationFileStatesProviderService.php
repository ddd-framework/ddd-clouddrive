<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents\Support;

use DDD\Domain\AI\Entities\Conversations\AIConversation;
use DDD\Domain\AI\Entities\Conversations\FileChanges\AgentConversationFileReferences;
use DDD\Domain\CloudDrive\Entities\Contexts\DriveCallContext;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItem;
use DDD\Domain\CloudDrive\Services\AI\ConversationFiles\CloudDriveAgentConversationFileStatesProviderService;
use RuntimeException;

/**
 * The drive's states provider without a drive: the reader, the readable spaces, the spaces of mounts, the nodes of
 * paths and the list items are given; the calls are recorded
 */
class StubbedConversationFileStatesProviderService extends CloudDriveAgentConversationFileStatesProviderService
{
    public bool $hasReader = true;

    public bool $failsOnList = false;

    /** @var int[] */
    public array $readableSpaceIds = [];

    /** @var array<string, int|null> Space ids by mount name ('' = the own drive) */
    public array $spaceIdsByMountKey = [];

    /** @var array<string, int> Node ids by "spaceId|path" */
    public array $nodeIdsByPath = [];

    /** @var array<int, DriveNodeListItem> */
    public array $listItemsByNodeId = [];

    /** @var array<int, int[]> The node ids of each list call by space */
    public array $listCalls = [];

    /** @var int[][] The space ids of each rights call */
    public array $rightsCalls = [];

    protected function buildReaderContext(): ?DriveCallContext
    {
        if (!$this->hasReader) {
            return null;
        }
        $readerContext = new DriveCallContext();
        $readerContext->mode = DriveCallContext::MODE_USER;
        return $readerContext;
    }

    protected function resolveDriveSpaceIds(AIConversation $conversation, AgentConversationFileReferences $agentConversationFileReferences): array
    {
        $driveSpaceIdsByReferenceKey = [];
        foreach ($agentConversationFileReferences->getElements() as $agentConversationFileReference) {
            $driveSpaceId = $agentConversationFileReference->driveSpaceId ?? ($this->spaceIdsByMountKey[$agentConversationFileReference->mountName ?? ''] ?? null);
            if ($driveSpaceId !== null) {
                $driveSpaceIdsByReferenceKey[$agentConversationFileReference->referenceKey] = $driveSpaceId;
            }
        }
        return $driveSpaceIdsByReferenceKey;
    }

    protected function findReadableSpaceIds(array $driveSpaceIds): array
    {
        $this->rightsCalls[] = $driveSpaceIds;
        return array_values(array_intersect($driveSpaceIds, $this->readableSpaceIds));
    }

    protected function findNodeIdOfPath(int $driveSpaceId, string $path): ?int
    {
        return $this->nodeIdsByPath[$driveSpaceId . '|' . $path] ?? null;
    }

    protected function findListItemsByNodeId(int $driveSpaceId, array $driveNodeIds): array
    {
        if ($this->failsOnList) {
            throw new RuntimeException('drive service unavailable');
        }
        $this->listCalls[$driveSpaceId] = $driveNodeIds;
        return array_intersect_key($this->listItemsByNodeId, array_flip($driveNodeIds));
    }
}
