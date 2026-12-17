<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents\Support;

use DDD\Domain\AI\Entities\Files\AgentFileSinkContext;
use DDD\Domain\AI\Entities\Files\AgentFileToStore;
use DDD\Domain\AI\Entities\Files\AgentStoredFile;
use DDD\Domain\CloudDrive\Entities\AI\FileSink\DriveAgentFileSinkWrite;
use DDD\Domain\CloudDrive\Entities\AI\FileSink\DriveAgentFileSinkWriteSlot;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\AI\FileSink\CloudDriveAgentFileSinkService;

/**
 * The agent file sink whose drive write answers a file still in its scan (no service, no context switch, no slot):
 * records the file it wrote and every pause a wait for the scan would make
 */
class PendingWriteAgentFileSinkService extends CloudDriveAgentFileSinkService
{
    /** @var AgentFileToStore[] the files the write got */
    public array $writtenFiles = [];

    /** @var int[] the pauses of a wait for the scan, in milliseconds */
    public array $scanPauses = [];

    public function __construct()
    {
    }

    public function findDriveSpaceOfContext(AgentFileSinkContext $agentFileSinkContext): ?DriveSpace
    {
        $driveSpace = new DriveSpace();
        $driveSpace->id = 3;
        return $driveSpace;
    }

    public function runInSinkContext(AgentFileSinkContext $agentFileSinkContext, callable $callback, mixed ...$arguments): mixed
    {
        return $callback(...$arguments);
    }

    public function acquireWriteSlot(): ?DriveAgentFileSinkWriteSlot
    {
        return null;
    }

    public function releaseWriteSlot(?DriveAgentFileSinkWriteSlot $driveAgentFileSinkWriteSlot): void
    {
    }

    protected function writeFileInSpace(DriveSpace $driveSpace, string $folderPath, AgentFileToStore $agentFileToStore): DriveAgentFileSinkWrite
    {
        $this->writtenFiles[] = $agentFileToStore;
        $writtenNode = new DriveNode();
        $writtenNode->id = 12;
        $writtenNode->latestVersionId = 7;
        $pendingFile = AgentStoredFile::refused('', AgentStoredFile::STATE_SCAN_PENDING);
        $pendingFile->path = $folderPath . '/' . $agentFileToStore->fileName;
        $pendingFile->reference = 'drive/12';
        return DriveAgentFileSinkWrite::create($pendingFile, $writtenNode);
    }

    protected function requestPullOfWorkingCopy(DriveSpace $driveSpace, AgentFileSinkContext $agentFileSinkContext): void
    {
    }

    protected function waitForScan(int $pauseMilliseconds): void
    {
        $this->scanPauses[] = $pauseMilliseconds;
    }
}
