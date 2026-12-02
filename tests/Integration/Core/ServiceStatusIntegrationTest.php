<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Integration\Core;

use DDD\Domain\CloudDrive\Services\DriveServiceSettingsService;
use DDD\Domain\CloudDrive\Services\DriveServiceStatusService;
use DDD\Infrastructure\Services\DDDService;

/**
 * L1 and L2 against the real server: the status as SYSTEM, the settings every caller reads, and the working copy's
 * excluded paths taken from them.
 */
class ServiceStatusIntegrationTest extends DriveCoreIntegrationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        static::getDriveServiceSettingsService()->reset();
    }

    protected function tearDown(): void
    {
        static::getDriveServiceSettingsService()->reset();
        parent::tearDown();
    }

    public function testTheStatusIsReachable(): void
    {
        $driveServiceStatus = static::getDriveServiceStatusService()->findStatus();
        $this->assertTrue($driveServiceStatus->isReachable, (string)$driveServiceStatus->problem);
        $this->assertGreaterThanOrEqual(0, $driveServiceStatus->ingestBacklog);
    }

    public function testTheExcludedPathsComeFromTheSettings(): void
    {
        $driveServiceSettings = $this->asUser('account:9001', [], [], fn() => static::getDriveServiceSettingsService()->getSettings());
        $this->assertGreaterThan(0, $driveServiceSettings->partBytes);
        $this->assertNotSame([], $driveServiceSettings->workingCopyExcludedNames);
        $excludedName = $driveServiceSettings->workingCopyExcludedNames[0];
        $this->assertTrue(static::getDriveWorkingCopiesService()->isExcludedPath('project/' . $excludedName . '/file'));
        $this->assertFalse(static::getDriveWorkingCopiesService()->isExcludedPath('project/src/file.php'));
    }

    public static function getDriveServiceStatusService(): DriveServiceStatusService
    {
        /** @var DriveServiceStatusService $driveServiceStatusService */
        $driveServiceStatusService = DDDService::instance()->getService(DriveServiceStatusService::class);
        return $driveServiceStatusService;
    }

    public static function getDriveServiceSettingsService(): DriveServiceSettingsService
    {
        /** @var DriveServiceSettingsService $driveServiceSettingsService */
        $driveServiceSettingsService = DDDService::instance()->getService(DriveServiceSettingsService::class);
        return $driveServiceSettingsService;
    }
}
