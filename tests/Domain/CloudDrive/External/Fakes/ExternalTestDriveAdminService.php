<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\External\Fakes;

use DDD\Domain\AI\Libs\Connections\AgentConnectionDriveReach;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveAdminService;
use DDD\Domain\CloudDrive\Services\DriveImportsService;
use DDD\Infrastructure\Exceptions\NotFoundException;

/** The file manager's service with a clock the test moves and the path cache in memory; every rule is the real one */
class ExternalTestDriveAdminService extends ExternalDriveAdminService
{
    public const int SCAN_RETRY_MICROSECONDS = 1000;

    public int $testTimestamp = 1_800_000_000;

    /** @var DriveImportsService|null the drive's import a copy into our drive hands its bytes to (null: the real one) */
    public ?DriveImportsService $driveImportsServiceForTest = null;

    protected function getDriveImportsService(): DriveImportsService
    {
        return $this->driveImportsServiceForTest ?? parent::getDriveImportsService();
    }

    /** @var array<int, DriveNode> the files of our drive the person may read, by node id (a copy from the drive) */
    public array $readableDriveNodesById = [];

    /** @var array<int, string> their bytes, by node id */
    public array $driveNodeContentsById = [];

    protected function requireReadableDriveNode(int $driveNodeId): DriveNode
    {
        return $this->readableDriveNodesById[$driveNodeId] ?? throw new NotFoundException(sprintf('drive/%d is not a file of the drive you may read.', $driveNodeId));
    }

    protected function readDriveNodeContent(DriveNode $driveNode, int $maxBytes): string
    {
        return $this->driveNodeContentsById[(int)$driveNode->id];
    }

    /** @var array<string, string> the cached paths above a root */
    public array $cachedRootPaths = [];

    public int $rootPathProviderReads = 0;

    public const float COMPLETION_LOCK_WAIT_SECONDS = 0.0;

    public const int COMPLETION_LOCK_RETRY_MICROSECONDS = 1000;

    /** @var array<int, string> the completion locks that are held, by blob id (a test puts another request's lock here) */
    public array $heldCompletionLocks = [];

    protected function acquireCompletionLock(int $driveBlobId): ?string
    {
        if (isset($this->heldCompletionLocks[$driveBlobId])) {
            return null;
        }
        return $this->heldCompletionLocks[$driveBlobId] = 'lock-of-this-request';
    }

    protected function releaseCompletionLock(int $driveBlobId, string $lockToken): void
    {
        if (($this->heldCompletionLocks[$driveBlobId] ?? null) === $lockToken) {
            unset($this->heldCompletionLocks[$driveBlobId]);
        }
    }

    public function readRootPathAtProvider(AgentConnectionDriveReach $driveReach, string $rootItemId): ?string
    {
        $this->rootPathProviderReads++;
        return parent::readRootPathAtProvider($driveReach, $rootItemId);
    }

    protected function getCurrentTimestamp(): int
    {
        return $this->testTimestamp;
    }

    protected function findCachedRootPath(int $driveSpaceId, string $rootItemId): ?string
    {
        return $this->cachedRootPaths[$driveSpaceId . '/' . $rootItemId] ?? null;
    }

    protected function storeCachedRootPath(int $driveSpaceId, string $rootItemId, string $rootPath): void
    {
        $this->cachedRootPaths[$driveSpaceId . '/' . $rootItemId] = $rootPath;
    }

    /** @var array<string, string[]> the cached folders above a root */
    public array $cachedRootAncestorIds = [];

    protected function findCachedRootAncestorIds(int $driveSpaceId, string $rootItemId): ?array
    {
        return $this->cachedRootAncestorIds[$driveSpaceId . '/' . $rootItemId] ?? null;
    }

    protected function storeCachedRootAncestorIds(int $driveSpaceId, string $rootItemId, array $ancestorIds): void
    {
        $this->cachedRootAncestorIds[$driveSpaceId . '/' . $rootItemId] = $ancestorIds;
    }
}
