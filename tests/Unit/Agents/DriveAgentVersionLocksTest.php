<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents;

use DDD\Domain\CloudDrive\Entities\AI\Conversations\SignalSources\CloudDriveConversationSignalSource;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\Settings\DriveServiceSettings;
use DDD\Domain\CloudDrive\Services\AI\DriveAgentVersionLocksService;
use DDD\Domain\CloudDrive\Services\DriveServiceSettingsService;
use DDD\Infrastructure\Services\DDDService;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * A version the drive's scan locked becomes work in the conversation that wrote it: the note names the file, the
 * version, why (above the scan limit with both sizes, the type rules, malware), what the owner keeps seeing and the
 * repair, and carries the version's marker (the key of the exactly-once check).
 */
class DriveAgentVersionLocksTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (!DriveAgentVersionLocksService::isAvailable()) {
            self::markTestSkipped('needs mgamadeus/ddd-agents');
        }
        $driveServiceSettings = new DriveServiceSettings();
        $driveServiceSettings->maxScannableFileBytes = 26214400;
        static::getDriveServiceSettingsService()->setSettings($driveServiceSettings);
    }

    protected function tearDown(): void
    {
        static::getDriveServiceSettingsService()->reset();
        parent::tearDown();
    }

    public function testAVersionAboveTheScanLimitIsWorkWithItsRepair(): void
    {
        $noteText = static::getDriveAgentVersionLocksService()->buildLockedVersionNote(
            static::buildBlockedEvent(),
            static::buildVersionState(DriveBlob::STATE_REASON_CODE_SCAN_TOO_LARGE, 2, 69836185)
        );

        self::assertStringContainsString('out/cards.pdf', $noteText);
        self::assertStringContainsString('(drive/12) version 2: 66.6 MB is above the scan limit of 25 MB', $noteText);
        self::assertStringContainsString('The owner keeps seeing version 1.', $noteText);
        self::assertStringContainsString('downscale the pictures to their printed size', $noteText);
        self::assertStringStartsWith(DriveAgentVersionLocksService::buildVersionMarker(77), $noteText);
    }

    public function testOtherReasonsAndAFirstVersionReadPlainly(): void
    {
        $driveAgentVersionLocksService = static::getDriveAgentVersionLocksService();

        $infectedNote = $driveAgentVersionLocksService->buildLockedVersionNote(static::buildBlockedEvent(), static::buildVersionState(DriveBlob::STATE_REASON_CODE_SCAN_INFECTED, 1, 100));
        self::assertStringContainsString('found malware', $infectedNote);
        self::assertStringContainsString('The owner does not see the file.', $infectedNote);

        $unreadNote = $driveAgentVersionLocksService->buildLockedVersionNote(static::buildBlockedEvent(), null);
        self::assertStringContainsString('the drive refused it', $unreadNote);
    }

    public function testTheSignalIsWorkTheRunningTurnTakesOver(): void
    {
        self::assertTrue(CloudDriveConversationSignalSource::DRIVE_VERSION_LOCKED->owesWork());
        self::assertTrue(CloudDriveConversationSignalSource::DRIVE_VERSION_LOCKED->isPickedUpByRunningTurn());
        self::assertTrue(
            CloudDriveConversationSignalSource::DRIVE_VERSION_LOCKED->keepsEachTextWhileWaiting(),
            'a second locked version waits in its own row, never replaces the first one\'s note'
        );
        self::assertFalse(CloudDriveConversationSignalSource::DRIVE_FILE_CHANGED_BY_PERSON->keepsEachTextWhileWaiting());
        self::assertFalse(CloudDriveConversationSignalSource::DRIVE_FILE_CHANGED_BY_PERSON->owesWork(), 'a person\'s edit stays a note');
    }

    protected static function buildBlockedEvent(): stdClass
    {
        $event = new stdClass();
        $event->eventType = 'BLOCKED';
        $event->driveFileVersionId = 77;
        $event->driveNodeId = 12;
        $event->path = '/out/cards.pdf';
        return $event;
    }

    protected static function buildVersionState(string $reasonCode, int $versionNumber, int $sizeBytes): stdClass
    {
        $versionState = new stdClass();
        $versionState->blobState = DriveBlob::STATE_BLOCKED;
        $versionState->blobStateReasonCode = $reasonCode;
        $versionState->driveFileVersion = new stdClass();
        $versionState->driveFileVersion->versionNumber = $versionNumber;
        $versionState->driveFileVersion->sizeBytes = $sizeBytes;
        return $versionState;
    }

    public static function getDriveAgentVersionLocksService(): DriveAgentVersionLocksService
    {
        /** @var DriveAgentVersionLocksService $driveAgentVersionLocksService */
        $driveAgentVersionLocksService = DDDService::instance()->getService(DriveAgentVersionLocksService::class);
        return $driveAgentVersionLocksService;
    }

    public static function getDriveServiceSettingsService(): DriveServiceSettingsService
    {
        /** @var DriveServiceSettingsService $driveServiceSettingsService */
        $driveServiceSettingsService = DDDService::instance()->getService(DriveServiceSettingsService::class);
        return $driveServiceSettingsService;
    }
}
