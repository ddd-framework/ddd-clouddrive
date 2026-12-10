<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents\Support;

use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveStoreService;

/**
 * The agent drive store with the conversation's own material given as a fixed map (node id → source of the change)
 * and the number of times the record was read
 */
class OwnMaterialCloudDriveAgentDriveStoreService extends CloudDriveAgentDriveStoreService
{
    public int $recordReadCount = 0;

    /** @param array<int, string|null> $ownMaterialSourcesByNodeId */
    public function __construct(public array $ownMaterialSourcesByNodeId = [])
    {
    }

    protected function findOwnMaterialSourcesOfCall(AgentToolCallProvenance $callProvenance): array
    {
        $this->recordReadCount++;
        return $this->ownMaterialSourcesByNodeId;
    }
}
