<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Services\DriveNodesService;

/**
 * The drive nodes of the tests for organize and trash: the paths come from the given map, a move, a metadata change or
 * a trash is recorded and answered without a drive service.
 */
class OrganizedNodesDriveNodesService extends DriveNodesService
{
    /** @var array<int, string> The path in its space of every node, by id */
    public array $pathsByNodeId = [];

    /** @var string[] `move <node id> into <folder id or -> as <name or ->` of every move, in order */
    public array $recordedMoves = [];

    /** @var int[] The ids of the nodes trashed, in order */
    public array $trashedNodeIds = [];

    public function __construct()
    {
    }

    public function buildPath(DriveNode $driveNode): string
    {
        return $this->pathsByNodeId[(int)$driveNode->id] ?? '';
    }

    public function moveNode(DriveNode $driveNode, ?DriveNode $targetFolderNode, ?string $newName, ?string $workingCopyKey = null): DriveNode
    {
        $this->recordedMoves[] = sprintf('move %d into %s as %s', (int)$driveNode->id, $targetFolderNode !== null ? (string)$targetFolderNode->id : '-', $newName ?? '-');
        $folderPath = $targetFolderNode !== null ? $this->buildPath($targetFolderNode) : dirname($this->buildPath($driveNode));
        $this->pathsByNodeId[(int)$driveNode->id] = ltrim(($folderPath === '.' ? '' : $folderPath) . '/' . ($newName ?? basename($this->buildPath($driveNode))), '/');
        return $driveNode;
    }

    public function updateMetadata(DriveNode $driveNode, ?array $tags, ?string $description): DriveNode
    {
        return $driveNode;
    }

    public function trashNode(DriveNode $driveNode, ?string $workingCopyKey = null): DriveNode
    {
        $this->trashedNodeIds[] = (int)$driveNode->id;
        return $driveNode;
    }
}
