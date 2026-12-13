<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Captions;

use DDD\Domain\CloudDrive\Entities\Captions\DriveCaptionCandidate;
use DDD\Domain\CloudDrive\Entities\Captions\DriveCaptionCandidatesPage;
use DDD\Domain\CloudDrive\Entities\Captions\DriveCaptionRunEntry;
use DDD\Domain\CloudDrive\Services\AI\Captions\DriveCaptionsService;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceResponse;
use DDD\Infrastructure\Libs\Config;
use DDD\Modules\CloudDrive\CloudDriveModule;
use PHPUnit\Framework\TestCase;

/**
 * Machine captions on the host: on by default, off by the host's switch, without a vision model or at the service's
 * tenant switch (reason named); K19's pages are captioned and written back for their blob, a changed blob is named,
 * an unready picture fails alone; the second look at the PREVIEW, the dry run, the named files and the stable sample.
 */
class DriveCaptionsServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (!class_exists(CloudDriveModule::AI_IMAGE_CAPTION_SERVICE_CLASS)) {
            self::markTestSkipped('mgamadeus/ddd-ai without image captions is installed');
        }
    }

    protected function tearDown(): void
    {
        Config::resetSettingOverridesForTest();
        parent::tearDown();
    }

    public function testThePicturesOfK19AreCaptionedAndWrittenForTheirBlob(): void
    {
        $driveCaptionsService = new ScriptedDriveCaptionsService();
        $driveCaptionsService->candidatesPages = [static::buildPage([11, 12], 12), static::buildPage([13, 14], null)];
        $driveCaptionsService->changedNodeIds = [14];

        $driveCaptionRun = $driveCaptionsService->generateCaptions();

        self::assertNull($driveCaptionRun->offReason);
        self::assertSame('TILE', $driveCaptionRun->inputKind);
        self::assertSame(['CAPTIONED' => 2, 'CHANGED' => 1, 'FAILED' => 1], $driveCaptionRun->entries->countByOutcome());
        self::assertSame([[200, null, [], false], [200, 12, [], false]], $driveCaptionsService->candidatesQueries, 'K19 paged by node id, uncaptioned only');
        self::assertSame(['driveBlobId' => 1011, 'text' => 'A caption of the tile.', 'inputKind' => 'TILE', 'languageCode' => 'de'], $driveCaptionsService->writtenCaptions[11]);
        self::assertStringContainsString('not ready', (string)$driveCaptionRun->entries->getByUniqueKey(DriveCaptionRunEntry::uniqueKeyStatic('13'))->reason);
        self::assertEqualsWithDelta(0.003, $driveCaptionRun->entries->sumCostInUSD(), 0.00001, 'three model calls');
    }

    public function testCaptionsAreOnByDefaultAndOffByTheHostOrTheService(): void
    {
        $driveCaptionsService = new ScriptedDriveCaptionsService();
        self::assertNull($driveCaptionsService->findCaptionsOffReason());

        $driveCaptionsService->scriptedAIImageCaptionService->scriptedOffReason = 'no vision model is configured: set AI.vision.defaultModel';
        self::assertStringContainsString('AI.vision.defaultModel', (string)$driveCaptionsService->generateCaptions()->offReason);
        self::assertSame([], $driveCaptionsService->candidatesQueries, 'not even K19');

        $driveCaptionsService->scriptedAIImageCaptionService->scriptedOffReason = null;
        Config::overrideSettingForTest(DriveCaptionsService::SETTING_ENABLED, false);
        self::assertStringContainsString(DriveCaptionsService::SETTING_ENABLED, (string)$driveCaptionsService->generateCaptions()->offReason);

        Config::resetSettingOverridesForTest();
        $refusedPage = new DriveCaptionCandidatesPage();
        $refusedPage->captionsOffReason = 'machine captions are off for this tenant (contentIndex.captions.enabled)';
        $driveCaptionsService->candidatesPages = [$refusedPage];
        $driveCaptionRun = $driveCaptionsService->generateCaptions();
        self::assertStringContainsString('contentIndex.captions.enabled', (string)$driveCaptionRun->offReason);
        self::assertSame([], $driveCaptionsService->scriptedAIImageCaptionService->calls);
    }

    public function testATileWithTextIsReadAgainFromThePreviewWhenSwitchedOn(): void
    {
        $driveCaptionsService = new ScriptedDriveCaptionsService();
        $driveCaptionsService->scriptedAIImageCaptionService->isTextVisibleOnTile = true;
        $driveCaptionsService->candidatesPages = [static::buildPage([21], null)];
        $driveCaptionsService->generateCaptions();
        self::assertSame(['TILE:bytes-21'], $driveCaptionsService->scriptedAIImageCaptionService->calls, 'off by default');

        Config::overrideSettingForTest(DriveCaptionsService::SETTING_SECOND_PASS, true);
        $driveCaptionsService = new ScriptedDriveCaptionsService();
        $driveCaptionsService->scriptedAIImageCaptionService->isTextVisibleOnTile = true;
        $driveCaptionsService->candidatesPages = [static::buildPage([21], null)];
        $driveCaptionRunEntry = $driveCaptionsService->generateCaptions()->entries->first();

        self::assertSame(['TILE:bytes-21', 'PREVIEW:bytes-21'], $driveCaptionsService->scriptedAIImageCaptionService->calls);
        self::assertTrue($driveCaptionRunEntry->isSecondPass);
        self::assertSame('PREVIEW', $driveCaptionsService->writtenCaptions[21]['inputKind']);
        self::assertSame(200, $driveCaptionRunEntry->inputTokens, 'both calls counted');
    }

    public function testADryRunNamedFilesAndAStableSample(): void
    {
        $driveCaptionsService = new ScriptedDriveCaptionsService();
        $driveCaptionsService->candidatesPages = [static::buildPage([31, 32, 33], null)];
        $dryRun = $driveCaptionsService->generateCaptions(limit: 2, isDryRun: true, modelName: 'TEST.OTHER', inputKind: 'preview');
        self::assertSame(['WOULD_CAPTION' => 2], $dryRun->entries->countByOutcome());
        self::assertSame('TEST.OTHER', $dryRun->model);
        self::assertSame('PREVIEW', $dryRun->inputKind);
        self::assertSame([], $driveCaptionsService->scriptedAIImageCaptionService->calls);

        $driveCaptionsService->candidatesPages = [static::buildPage([41, 42], null)];
        $driveCaptionsService->candidatesQueries = [];
        $driveCaptionsService->generateCaptions(isDryRun: true, driveNodeIds: [41, 42, 0]);
        self::assertSame([[500, null, [41, 42], true]], $driveCaptionsService->candidatesQueries, 'named files: captioned ones too');

        $sampledNodeIds = [];
        for ($run = 0; $run < 2; $run++) {
            $driveCaptionsService->candidatesPages = [static::buildPage($run === 0 ? [51, 52, 53, 54, 55] : [55, 54, 53, 52, 51], null)];
            $sampledNodeIds[] = array_map(static fn (DriveCaptionRunEntry $entry): int => $entry->driveNodeId, array_values($driveCaptionsService->generateCaptions(isDryRun: true, sampleSize: 3)->entries->getElements()));
        }
        self::assertCount(3, $sampledNodeIds[0]);
        self::assertSame($sampledNodeIds[0], $sampledNodeIds[1], 'the same pictures on every run');
    }

    public function testTheServicesK19AnswerHydratesWithItsCaption(): void
    {
        $answer = json_decode((string)json_encode([
            'captionsEnabled' => true,
            'captionsOffReason' => null,
            'candidates' => ['elements' => [[
                'driveNodeId' => 61, 'driveSpaceId' => 2, 'driveFileVersionId' => 70, 'driveBlobId' => 80,
                'name' => 'IMG_61.webp', 'contentType' => 'image/webp', 'hasPreview' => true,
                'caption' => ['driveBlobId' => 80, 'text' => 'Ein Hund.', 'keywords' => ['dog'], 'visibleText' => null, 'containsText' => false, 'languageCode' => 'de', 'model' => 'TEST.VISION', 'inputKind' => 'TILE', 'generatedAt' => '2026-12-13 10:00:00'],
            ]]],
            'nextAfterNodeId' => 61,
        ]));

        /** @var DriveCaptionCandidatesPage $driveCaptionCandidatesPage */
        $driveCaptionCandidatesPage = DriveServiceResponse::hydrateObject($answer, DriveCaptionCandidatesPage::class);

        self::assertTrue($driveCaptionCandidatesPage->captionsEnabled);
        self::assertSame(61, $driveCaptionCandidatesPage->nextAfterNodeId);
        $driveCaptionCandidate = $driveCaptionCandidatesPage->candidates->first();
        self::assertSame(80, $driveCaptionCandidate->driveBlobId);
        self::assertTrue($driveCaptionCandidate->hasPreview);
        self::assertSame('Ein Hund.', $driveCaptionCandidate->caption->text);
        self::assertSame(['dog'], $driveCaptionCandidate->caption->keywords);
    }

    /** @param int[] $driveNodeIds */
    protected static function buildPage(array $driveNodeIds, ?int $nextAfterNodeId): DriveCaptionCandidatesPage
    {
        $driveCaptionCandidatesPage = new DriveCaptionCandidatesPage();
        $driveCaptionCandidatesPage->captionsEnabled = true;
        $driveCaptionCandidatesPage->nextAfterNodeId = $nextAfterNodeId;
        foreach ($driveNodeIds as $driveNodeId) {
            $driveCaptionCandidate = new DriveCaptionCandidate();
            $driveCaptionCandidate->driveNodeId = $driveNodeId;
            $driveCaptionCandidate->driveBlobId = 1000 + $driveNodeId;
            $driveCaptionCandidate->driveFileVersionId = 500 + $driveNodeId;
            $driveCaptionCandidate->name = 'IMG_' . $driveNodeId . '.jpg';
            $driveCaptionCandidate->hasPreview = true;
            $driveCaptionCandidatesPage->candidates->add($driveCaptionCandidate);
        }
        return $driveCaptionCandidatesPage;
    }
}
