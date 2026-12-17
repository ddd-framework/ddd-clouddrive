<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents\Support;

use DDD\Domain\AI\Entities\Browser\Files\BrowserFileSinkContext;
use DDD\Domain\AI\Entities\Browser\Files\BrowserFileToStore;
use DDD\Domain\CloudDrive\Entities\AI\Browser\DriveSinkWriteResult;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;

/**
 * The browser file sink whose write makes version 9 of a node and whose drive answers that version as still in its
 * scan at every read (no service): counts the reads of the version's state
 */
class PendingWriteBrowserFileSinkService extends FixedNodesCloudDriveBrowserFileSinkService
{
    public int $versionStateReads = 0;

    public function __construct(public DriveNode $writtenNode)
    {
    }

    public function findUnscannedSystemFolderReason(string $drivePath): ?string
    {
        return null;
    }

    public function writeUntrustedFile(DriveSpace $driveSpace, string $drivePath, BrowserFileToStore $browserFileToStore, string $contentType, string $comment): DriveSinkWriteResult
    {
        $driveSinkWriteResult = new DriveSinkWriteResult();
        $driveSinkWriteResult->driveNode = $this->writtenNode;
        $driveSinkWriteResult->writtenVersionId = 9;
        return $driveSinkWriteResult;
    }

    public function findBlobOfVersion(int $driveSpaceId, int $driveFileVersionId): ?DriveBlob
    {
        $this->versionStateReads++;
        $pendingBlob = new DriveBlob();
        $pendingBlob->state = DriveBlob::STATE_PENDING;
        return $pendingBlob;
    }

    protected function requestPullOfWorkingCopy(DriveSpace $driveSpace, BrowserFileSinkContext $browserFileSinkContext): void
    {
    }
}
