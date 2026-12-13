<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Core;

use DDD\Domain\CloudDrive\Entities\Settings\DriveScanLimitBreach;
use DDD\Domain\CloudDrive\Entities\Settings\DriveServiceSettings;
use DDD\Domain\CloudDrive\Entities\Settings\DriveSystemFolderSettings;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveWorkingCopy;
use DDD\Domain\CloudDrive\Services\DriveServiceSettingsService;
use DDD\Domain\CloudDrive\Services\DriveWorkingCopiesService;
use DDD\Infrastructure\Services\DDDService;

/**
 * A version above the service's scan limit is known to stay locked at once, from its size: the commit says so per
 * path, with what the owner keeps seeing and the repair. Without a known limit (a service before the field) nothing
 * changes; files of a system folder released without a scan (`work/`) are never above it.
 */
class ScanLimitBreachTest extends DriveClientServicesTestCase
{
    protected const int SCAN_LIMIT_BYTES = 26214400;

    protected function setUp(): void
    {
        parent::setUp();
        $driveServiceSettings = new DriveServiceSettings();
        $driveServiceSettings->maxScannableFileBytes = self::SCAN_LIMIT_BYTES;
        $workFolderSettings = new DriveSystemFolderSettings();
        $workFolderSettings->name = 'work';
        $workFolderSettings->scan = false;
        $driveServiceSettings->systemFolders->add($workFolderSettings);
        static::getDriveServiceSettingsService()->setSettings($driveServiceSettings);
    }

    protected function tearDown(): void
    {
        static::getDriveServiceSettingsService()->reset();
        parent::tearDown();
    }

    public function testTheSentenceNamesSizeLimitAndWhatTheOwnerKeeps(): void
    {
        self::assertSame(
            '66.6 MB is above the scan limit of 25 MB: this version stays locked and the owner keeps seeing v1. Make the file smaller (downscale the pictures to their printed size) and save again.',
            DriveScanLimitBreach::of(69836185, self::SCAN_LIMIT_BYTES, 1)->buildText()
        );
        self::assertStringContainsString('the owner does not see the file', DriveScanLimitBreach::of(69836185, self::SCAN_LIMIT_BYTES, null)->buildText());
    }

    public function testOnlyAFileAboveTheLimitOutsideUnscannedFoldersBreachesIt(): void
    {
        $driveServiceSettingsService = static::getDriveServiceSettingsService();

        self::assertNotNull($driveServiceSettingsService->findScanLimitBreach(69836185, 'out/cards.pdf', 1));
        self::assertNull($driveServiceSettingsService->findScanLimitBreach(self::SCAN_LIMIT_BYTES, 'out/cards.pdf', 1), 'at the limit it is scanned');
        self::assertNull($driveServiceSettingsService->findScanLimitBreach(69836185, 'work/cards/cards.pdf', 1), 'work/ is released without a scan');
        self::assertNotNull($driveServiceSettingsService->findScanLimitBreach(69836185, 'work', null), 'a file named like the folder at the root is scanned');
    }

    public function testWithoutAKnownLimitNothingChanges(): void
    {
        static::getDriveServiceSettingsService()->setSettings(new DriveServiceSettings());

        self::assertNull(static::getDriveServiceSettingsService()->findMaxScannableFileBytes());
        self::assertNull(static::getDriveServiceSettingsService()->findScanLimitBreach(69836185, 'out/cards.pdf', 1));
    }

    public function testACommitNamesTheLockedVersionAtOnce(): void
    {
        $driveWorkingCopy = new DriveWorkingCopy();
        $driveWorkingCopy->id = 31;
        $driveWorkingCopy->driveSpaceId = 4;
        $driveWorkingCopy->workingCopyKey = 'sandbox:1';
        $this->queueJson('{"result":{"committedFiles":{"elements":['
            . '{"path":"out/cards.pdf","versionId":7,"versionNumber":2,"sizeBytes":69836185,"changeKind":"MODIFIED","blobState":"PENDING"},'
            . '{"path":"out/small.pdf","versionId":8,"versionNumber":1,"sizeBytes":1200,"changeKind":"ADDED","blobState":"PENDING"},'
            . '{"path":"out/new.pdf","versionId":9,"versionNumber":1,"sizeBytes":30000000,"changeKind":"ADDED","blobState":"PENDING"}'
            . ']},"conflictedFiles":{"elements":[]},"refusedLines":[]}}');

        $driveCommitResult = $this->asSystem(fn() => static::getDriveWorkingCopiesService()->commitChanges($driveWorkingCopy, 'Save', null));

        self::assertSame([
            'out/cards.pdf v2: 66.6 MB is above the scan limit of 25 MB: this version stays locked and the owner keeps seeing v1. Make the file smaller (downscale the pictures to their printed size) and save again.',
            'out/new.pdf v1: 28.6 MB is above the scan limit of 25 MB: this version stays locked and the owner does not see the file. Make the file smaller (downscale the pictures to their printed size) and save again.',
        ], $driveCommitResult->lockedLines);
        self::assertStringContainsString("\nlocked: out/cards.pdf v2: 66.6 MB", $driveCommitResult->buildSummaryLine());
    }

    public static function getDriveServiceSettingsService(): DriveServiceSettingsService
    {
        /** @var DriveServiceSettingsService $driveServiceSettingsService */
        $driveServiceSettingsService = DDDService::instance()->getService(DriveServiceSettingsService::class);
        return $driveServiceSettingsService;
    }

    public static function getDriveWorkingCopiesService(): DriveWorkingCopiesService
    {
        /** @var DriveWorkingCopiesService $driveWorkingCopiesService */
        $driveWorkingCopiesService = DDDService::instance()->getService(DriveWorkingCopiesService::class);
        return $driveWorkingCopiesService;
    }
}
