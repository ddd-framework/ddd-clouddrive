<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents\Support;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\DriveNodesService;
use DDD\Infrastructure\Exceptions\NotFoundException;

/** Folder lookups and free names without a service: the folder ids by path, the folders that are gone, the calls counted */
class FolderLookupDriveNodesService extends DriveNodesService
{
    /** @var array<string, int> folder node ids by path */
    public array $folderNodeIdsByPath = [];

    /** @var int[] folder node ids that answer 404 to a free-name call */
    public array $goneFolderNodeIds = [];

    /** @var string[] the paths looked up */
    public array $lookedUpPaths = [];

    /** @var int[] the folder ids a free name was asked in */
    public array $freeNameFolderNodeIds = [];

    public function __construct()
    {
    }

    public function findNodeIdByPath(DriveSpace $driveSpace, string $path): ?int
    {
        $this->lookedUpPaths[] = $path;
        return $this->folderNodeIdsByPath[$path] ?? null;
    }

    public function findFreeName(?DriveNode $folderNode, string $name): string
    {
        $this->freeNameFolderNodeIds[] = (int)$folderNode?->id;
        if (in_array((int)$folderNode?->id, $this->goneFolderNodeIds, true)) {
            throw new NotFoundException('gone');
        }
        return $name;
    }
}
