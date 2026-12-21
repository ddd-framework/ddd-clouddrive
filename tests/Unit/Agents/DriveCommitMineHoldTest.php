<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents;

use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveCommitResolution;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveCommitResolutions;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveCommitResult;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveWorkingCopyFile;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveWorkingCopyFiles;
use DDD\Infrastructure\Libs\Config;
use DDD\Presentation\Mcp\Client\CloudDrive\CloudDriveManagementMCPPackage;
use PHPUnit\Framework\TestCase;

/**
 * `commitDriveChanges` and a conflict: the answer tells the model to look at the drive's version before `mine`; with
 * `agentCommits.holdMineUntilConfirmed` a `mine` waits until the call confirms its path.
 */
class DriveCommitMineHoldTest extends TestCase
{
    protected function tearDown(): void
    {
        Config::resetSettingOverridesForTest();
        parent::tearDown();
    }

    public function testTheHoldIsOffByDefault(): void
    {
        self::assertFalse(CloudDriveManagementMCPPackage::isMineHeldUntilConfirmed());

        Config::overrideSettingForTest(CloudDriveManagementMCPPackage::SETTING_HOLD_MINE_UNTIL_CONFIRMED, true);
        self::assertTrue(CloudDriveManagementMCPPackage::isMineHeldUntilConfirmed());
    }

    public function testOnlyAnUnconfirmedMineIsHeldBack(): void
    {
        $driveCommitResolutions = new DriveCommitResolutions();
        foreach ([
            ['notes/Plan.md', DriveCommitResolution::RESOLUTION_MINE],
            ['notes/Ort.md', DriveCommitResolution::RESOLUTION_MINE],
            ['notes/Alt.md', DriveCommitResolution::RESOLUTION_THEIRS],
        ] as [$path, $resolution]) {
            $driveCommitResolution = new DriveCommitResolution();
            $driveCommitResolution->path = $path;
            $driveCommitResolution->resolution = $resolution;
            $driveCommitResolutions->add($driveCommitResolution);
        }

        $heldBack = CloudDriveManagementMCPPackage::findUnconfirmedMineResolutions($driveCommitResolutions, [' notes/Ort.md ']);

        self::assertSame(['notes/Plan.md'], array_map(static fn (DriveCommitResolution $resolution): string => $resolution->path, $heldBack->getElements()));
        self::assertSame(0, CloudDriveManagementMCPPackage::findUnconfirmedMineResolutions($driveCommitResolutions, ['notes/Plan.md', 'notes/Ort.md'])->count());

        // what the commit sends: the held-back resolution leaves the set, the others stay
        foreach ($heldBack->getElements() as $heldBackResolution) {
            $driveCommitResolutions->remove($heldBackResolution);
        }
        self::assertSame(['notes/Ort.md', 'notes/Alt.md'], array_map(static fn (DriveCommitResolution $resolution): string => $resolution->path, $driveCommitResolutions->getElements()));
    }

    public function testAConflictTellsTheModelToLookAtTheDrivesVersionBeforeMine(): void
    {
        $conflictedFile = new DriveWorkingCopyFile();
        $conflictedFile->path = 'notes/Plan.md';
        $conflictedFile->conflictReason = 'changed in the drive after your copy';
        $driveCommitResult = new DriveCommitResult();
        $driveCommitResult->conflictedFiles = new DriveWorkingCopyFiles();
        $driveCommitResult->conflictedFiles->add($conflictedFile);

        $summaryLine = $driveCommitResult->buildSummaryLine();

        self::assertStringContainsString('look at `drive diff notes/Plan.md` first', $summaryLine);
        self::assertStringContainsString('mine replaces the drive\'s version', $summaryLine);
        self::assertStringContainsString('notes/Plan.md', sprintf(CloudDriveManagementMCPPackage::MINE_HELD_BACK_LINE, 'notes/Plan.md', 'notes/Plan.md', 'notes/Plan.md'));
    }
}
