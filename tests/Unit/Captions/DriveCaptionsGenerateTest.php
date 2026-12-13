<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Captions;

use DDD\Domain\CloudDrive\Entities\Captions\DriveCaptionRun;
use DDD\Domain\CloudDrive\Entities\Captions\DriveCaptionRunEntry;
use DDD\Symfony\Commands\CloudDriveClient\Captions\DriveCaptionsGenerate;
use PHPUnit\Framework\TestCase;

/** `--output=json` with the whole caption, `--concurrency` over processes of the command */
class DriveCaptionsGenerateTest extends TestCase
{
    public function testTheJsonRunHoldsTheWholeCaptionAndReadsBack(): void
    {
        $driveCaptionRun = new DriveCaptionRun();
        $driveCaptionRun->model = 'vision-model';
        $driveCaptionRunEntry = new DriveCaptionRunEntry();
        $driveCaptionRunEntry->driveNodeId = 7;
        $driveCaptionRunEntry->name = 'harbour.jpg';
        $driveCaptionRunEntry->outcome = DriveCaptionRunEntry::OUTCOME_CAPTIONED;
        $driveCaptionRunEntry->inputKind = 'PREVIEW';
        $driveCaptionRunEntry->inputTokens = 1200;
        $driveCaptionRunEntry->outputTokens = 90;
        $driveCaptionRunEntry->captionText = str_repeat('Boats in a harbour at dusk, ', 12);
        $driveCaptionRun->entries->add($driveCaptionRunEntry);

        $json = DriveCaptionsGenerate::buildJson($driveCaptionRun);
        $decoded = json_decode($json, true);
        self::assertSame($driveCaptionRunEntry->captionText, $decoded['entries'][0]['captionText'], 'the whole text, not the table\'s 120 characters');
        self::assertSame('vision-model', $decoded['entries'][0]['model'], 'the run\'s model when the entry names none');
        self::assertSame(['PREVIEW', 1200, 90], [$decoded['entries'][0]['inputKind'], $decoded['entries'][0]['inputTokens'], $decoded['entries'][0]['outputTokens']]);
        self::assertSame(['CAPTIONED' => 1], $decoded['countsByOutcome']);

        $readRun = new DriveCaptionRun();
        self::assertTrue(DriveCaptionsGenerate::addEntriesFromJson($readRun, "log line\n" . $json));
        self::assertSame($driveCaptionRunEntry->captionText, $readRun->entries->first()->captionText);
        self::assertFalse(DriveCaptionsGenerate::addEntriesFromJson(new DriveCaptionRun(), 'no run here'));
    }

    public function testTheNodesAreSplitRoundRobin(): void
    {
        self::assertSame([[1, 4, 7], [2, 5], [3, 6]], DriveCaptionsGenerate::splitNodeIdsIntoGroups([1, 2, 3, 4, 5, 6, 7], 3));
        self::assertSame([[1], [2]], DriveCaptionsGenerate::splitNodeIdsIntoGroups([1, 2], 8));
        self::assertSame([], DriveCaptionsGenerate::splitNodeIdsIntoGroups([], 4));
    }

    public function testConcurrencyCaptionsInProcessesAndAFailedProcessFailsItsPictures(): void
    {
        $dryDriveCaptionRun = new DriveCaptionRun();
        $dryDriveCaptionRun->model = 'vision-model';
        foreach ([11, 12, 13, 99] as $driveNodeId) {
            $driveCaptionRunEntry = new DriveCaptionRunEntry();
            $driveCaptionRunEntry->driveNodeId = $driveNodeId;
            $driveCaptionRunEntry->name = 'picture-' . $driveNodeId . '.jpg';
            $driveCaptionRunEntry->outcome = DriveCaptionRunEntry::OUTCOME_WOULD_CAPTION;
            $dryDriveCaptionRun->entries->add($driveCaptionRunEntry);
        }

        $driveCaptionRun = (new TestableDriveCaptionsGenerate())->captionInProcessesForTest($dryDriveCaptionRun, 4);

        self::assertSame(['CAPTIONED' => 3, 'FAILED' => 1], $driveCaptionRun->entries->countByOutcome());
        $failedEntry = $driveCaptionRun->entries->getByUniqueKey(DriveCaptionRunEntry::uniqueKeyStatic('99'));
        self::assertStringContainsString('model gateway refused', (string)$failedEntry->reason);
        self::assertSame('picture-99.jpg', $failedEntry->name);
        self::assertGreaterThan(DriveCaptionsGenerate::TABLE_CAPTION_LENGTH, mb_strlen((string)$driveCaptionRun->entries->getByUniqueKey(DriveCaptionRunEntry::uniqueKeyStatic('12'))->captionText));
    }
}
