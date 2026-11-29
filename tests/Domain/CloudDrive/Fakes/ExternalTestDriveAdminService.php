<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\Fakes;

use DDD\Domain\AI\Libs\Connections\AgentConnectionDriveReach;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveAdminService;

/** The file manager's service with a clock the test moves and the path cache in memory; every rule is the real one */
class ExternalTestDriveAdminService extends ExternalDriveAdminService
{
    public const int SCAN_RETRY_MICROSECONDS = 1000;

    public int $testTimestamp = 1_800_000_000;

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

    /** The blob rows of the test live in memory: the hash is kept on the object */
    protected function keepHashOfSupersededUpload(DriveBlob $uploadedBlob, string $sha256): void
    {
        $uploadedBlob->sha256 = $sha256;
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
}
