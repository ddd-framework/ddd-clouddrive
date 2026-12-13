<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Integration\Agents\Support;

use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveCommitResolutions;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveCommitResult;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveWorkingCopy;
use DDD\Domain\CloudDrive\Services\DriveWorkingCopyListener;

/** Counts the sandbox flushes (reads of a working copy) and the commits the drive announces to the host */
class CountingDriveWorkingCopyListener implements DriveWorkingCopyListener
{
    public int $flushCount = 0;

    public int $commitCount = 0;

    /** @var string[] The paths each commit committed, in commit order */
    public array $committedPaths = [];

    public function beforeWorkingCopyRead(DriveWorkingCopy $driveWorkingCopy): void
    {
        $this->flushCount++;
    }

    public function afterWorkingCopyCommitted(DriveWorkingCopy $driveWorkingCopy, DriveCommitResult $driveCommitResult, ?DriveCommitResolutions $driveCommitResolutions): void
    {
        $this->commitCount++;
        foreach ($driveCommitResult->committedFiles?->getElements() ?? [] as $driveWorkingCopyFile) {
            $this->committedPaths[] = (string)$driveWorkingCopyFile->path;
        }
    }
}
