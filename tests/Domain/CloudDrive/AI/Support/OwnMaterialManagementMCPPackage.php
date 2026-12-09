<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support;

use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;

/**
 * The organizing package whose conversation made the nodes of `ownMaterialNodeIds` itself (the record of file changes
 * stands in as a list).
 */
class OwnMaterialManagementMCPPackage extends OrganizingManagementMCPPackage
{
    /** @var int[] The nodes this conversation added or downloaded */
    public array $ownMaterialNodeIds = [];

    protected function isOwnMaterialOfConversation(AgentToolCallProvenance $callProvenance, DriveNode $driveNode): bool
    {
        return $driveNode->isFile() && in_array((int)$driveNode->id, $this->ownMaterialNodeIds, true);
    }
}
