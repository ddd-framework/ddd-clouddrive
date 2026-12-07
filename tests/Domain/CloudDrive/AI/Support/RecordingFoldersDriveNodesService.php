<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\DriveNodesService;

/** The drive nodes of the tests: a created folder is recorded and answered without a drive service */
class RecordingFoldersDriveNodesService extends DriveNodesService
{
    /** @var string[] The names of the folders created, in order */
    public array $createdFolderNames = [];

    protected int $nextDriveNodeId = 900;

    public function __construct()
    {
    }

    public function createFolder(DriveSpace $driveSpace, DriveNode $parentNode, string $name, ?string $actorPrincipalKey = null, ?string $workingCopyKey = null): DriveNode
    {
        $this->createdFolderNames[] = $name;
        $folderNode = DriveNode::newInstance();
        $folderNode->id = $this->nextDriveNodeId++;
        $folderNode->driveSpaceId = $driveSpace->id;
        $folderNode->parentNodeId = $parentNode->id;
        $folderNode->nodeType = DriveNode::NODE_TYPE_FOLDER;
        $folderNode->name = $name;
        return $folderNode;
    }

    public function buildPath(DriveNode $driveNode): string
    {
        return $driveNode->isRoot() ? '' : 'Offers/' . $driveNode->name;
    }
}
