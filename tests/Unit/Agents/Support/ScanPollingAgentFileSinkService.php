<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents\Support;

use DDD\Domain\AI\Entities\Files\AgentStoredFile;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\AI\FileSink\CloudDriveAgentFileSinkService;
use DDD\Domain\CloudDrive\Services\DriveNodesService;
use Throwable;

/** The sink's scan wait without a service: the blob states (or failures) of its reads are scripted, its pauses recorded */
class ScanPollingAgentFileSinkService extends CloudDriveAgentFileSinkService
{
    /** @var array<int, DriveBlob|Throwable> one per read of the blob state, in order (the last one repeats) */
    public array $scriptedBlobReads = [];

    /** @var int[] the pauses between two reads, in milliseconds */
    public array $scanPauses = [];

    public function __construct(public FixedNodeDriveNodesService $fixedNodeDriveNodesService)
    {
    }

    public function callWaitForScanOfStoredFile(DriveSpace $driveSpace, AgentStoredFile $agentStoredFile, int $scanWaitSeconds, ?DriveNode $writtenNode = null): AgentStoredFile
    {
        return $this->waitForScanOfStoredFile($driveSpace, $agentStoredFile, $scanWaitSeconds, $writtenNode);
    }

    public function findLatestBlobOfNode(DriveNode $driveNode): ?DriveBlob
    {
        $blobRead = count($this->scriptedBlobReads) > 1 ? array_shift($this->scriptedBlobReads) : $this->scriptedBlobReads[0];
        if ($blobRead instanceof Throwable) {
            throw $blobRead;
        }
        return $blobRead;
    }

    protected function getDriveNodesService(): DriveNodesService
    {
        return $this->fixedNodeDriveNodesService;
    }

    protected function waitForScan(int $pauseMilliseconds): void
    {
        $this->scanPauses[] = $pauseMilliseconds;
        usleep(1000);
    }
}
