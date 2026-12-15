<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents\Support;

use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Drives\AgentDriveFile;
use DDD\Domain\AI\Entities\Drives\AgentDriveFiles;
use DDD\Domain\AI\Entities\Drives\AgentDriveMount;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveStoreService;

/** The agent drive store building a plain file of a node (name, path, `drive/<id>`), without own material */
class PlainFilesCloudDriveAgentDriveStoreService extends CloudDriveAgentDriveStoreService
{
    public function __construct()
    {
    }

    public function buildAgentDriveFile(AgentDriveMount $agentDriveMount, DriveNode $driveNode, ?string $folderPath = null): AgentDriveFile
    {
        $agentDriveFile = new AgentDriveFile();
        $agentDriveFile->name = (string)$driveNode->name;
        $agentDriveFile->path = (string)$driveNode->name;
        $agentDriveFile->reference = 'drive/' . $driveNode->id;
        return $agentDriveFile;
    }

    public function markOwnMaterialOfCall(AgentToolCallProvenance $callProvenance, AgentDriveFiles $agentDriveFiles): void
    {
    }
}
