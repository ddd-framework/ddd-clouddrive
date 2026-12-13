<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents;

use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveCommitResult;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveWorkingCopyFile;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveWorkingCopyFiles;
use DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveStoreService;
use PHPUnit\Framework\TestCase;

/** One commit of several sources: each source learns only its own conflict or refusal */
class CommitFailureLineOfPathTest extends TestCase
{
    public function testEachPathGetsOnlyItsOwnConflictOrRefusal(): void
    {
        $driveCommitResult = new DriveCommitResult();
        $driveCommitResult->committedFiles = new DriveWorkingCopyFiles();
        $driveCommitResult->conflictedFiles = new DriveWorkingCopyFiles();
        $conflictedFile = new DriveWorkingCopyFile();
        $conflictedFile->path = 'pics/a.png';
        $conflictedFile->conflictReason = 'the file has a newer version in the drive';
        $driveCommitResult->conflictedFiles->add($conflictedFile);
        $driveCommitResult->refusedLines[] = 'pics/b.png: The saved content (blob 7) is gone: save the file again.';

        self::assertSame('pics/a.png: the file has a newer version in the drive', CloudDriveAgentDriveStoreService::findCommitFailureLineOfPath($driveCommitResult, 'pics/a.png'));
        self::assertSame('pics/b.png: The saved content (blob 7) is gone: save the file again.', CloudDriveAgentDriveStoreService::findCommitFailureLineOfPath($driveCommitResult, 'pics/b.png'));
        self::assertNull(CloudDriveAgentDriveStoreService::findCommitFailureLineOfPath($driveCommitResult, 'pics/b'), 'a path that is the start of another is not that one');
        self::assertNull(CloudDriveAgentDriveStoreService::findCommitFailureLineOfPath($driveCommitResult, 'pics/c.png'));
    }
}
