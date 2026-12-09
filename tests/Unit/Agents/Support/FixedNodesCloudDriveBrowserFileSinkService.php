<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents\Support;

use DDD\Domain\AI\Entities\Browser\Files\BrowserFileSinkContext;
use DDD\Domain\AI\Entities\Browser\Files\BrowserStoredFile;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\AI\Browser\CloudDriveBrowserFileSinkService;

/**
 * The sink on fixed nodes and blob facts instead of the service (C6, D5 and the released-content stand-ins); no
 * context switch. `$withReferenceProperty` answers stored files of browser 0.10.0 and later (with `reference`).
 */
class FixedNodesCloudDriveBrowserFileSinkService extends CloudDriveBrowserFileSinkService
{
    public ?DriveSpace $fixedDriveSpace = null;

    /** @var DriveNode[] by path */
    public array $nodesByPath = [];

    /** @var DriveBlob[] by node id */
    public array $blobsByNodeId = [];

    /** @var DriveNode[] by SHA-256 hex of their released content */
    public array $releasedNodesBySha256 = [];

    /** @var string[] */
    public array $lookedUpPaths = [];

    public bool $withReferenceProperty = false;

    public function findDriveSpaceOfContext(BrowserFileSinkContext $browserFileSinkContext): ?DriveSpace
    {
        return $this->fixedDriveSpace;
    }

    public function runInSinkContext(BrowserFileSinkContext $browserFileSinkContext, callable $callback, mixed ...$arguments): mixed
    {
        return $callback(...$arguments);
    }

    public function findNodeOfPath(DriveSpace $driveSpace, string $drivePath): ?DriveNode
    {
        $this->lookedUpPaths[] = $drivePath;
        return $this->nodesByPath[$drivePath] ?? null;
    }

    public function findLatestBlobOfNode(DriveNode $driveNode): ?DriveBlob
    {
        return $this->blobsByNodeId[(int)$driveNode->id] ?? null;
    }

    protected function findNodeOfReleasedContent(DriveSpace $driveSpace, string $sha256): ?DriveNode
    {
        return $this->releasedNodesBySha256[$sha256] ?? null;
    }

    protected function buildPathOfNode(DriveNode $driveNode): string
    {
        return (string)array_search($driveNode, $this->nodesByPath, true);
    }

    public function buildStateOfBlob(string $drivePath, ?DriveBlob $driveBlob): BrowserStoredFile
    {
        $browserStoredFile = parent::buildStateOfBlob($drivePath, $driveBlob);
        if (!$this->withReferenceProperty) {
            return $browserStoredFile;
        }
        $browserStoredFileWithReference = new BrowserStoredFileWithReference();
        $browserStoredFileWithReference->path = $browserStoredFile->path;
        $browserStoredFileWithReference->state = $browserStoredFile->state;
        $browserStoredFileWithReference->refusalReason = $browserStoredFile->refusalReason;
        return $browserStoredFileWithReference;
    }
}
