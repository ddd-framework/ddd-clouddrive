<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\External;

use DDD\Domain\AI\Entities\Connections\AgentConnection;
use DDD\Domain\AI\Services\Connections\Adapters\Fake\FakeAgentConnectionAdapter;
use DDD\Domain\AI\Services\Connections\Adapters\Google\GoogleAgentConnectionAdapter;
use DDD\Domain\AI\Services\Connections\AgentConnectionAdaptersService;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveProviderMalwareScansService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\External\Fakes\GoogleAdapterSubclassForTest;
use DDD\Tests\CloudDrive\Domain\CloudDrive\External\Fakes\ProviderScanDeclaringFakeAgentConnectionAdapter;
use DDD\Tests\CloudDrive\Domain\CloudDrive\External\Fakes\RecordingDriveImportsService;
use ReflectionClass;

/**
 * A copy from a connected drive into one of OUR spaces: the bytes come from the provider through the gate and go to
 * the drive's import at once — no intake of the connected drive's space, no wait for a scan (the intake queues its
 * scans here, {@see \DDD\Tests\CloudDrive\Domain\CloudDrive\External\Fakes\InMemoryDriveService::$isScanQueued}, and
 * the copy is still answered at once, its file PENDING). The provider's malware check stands for ours only when the
 * adapter declares one, within its limit and the drive service's, never for an archive, and only towards a service
 * that announces the verdict.
 */
class ExternalDriveAdminCopyIntoDriveScanTest extends ExternalDriveAdminTestCase
{
    public const int GOOGLE_DRIVE_LIMIT_BYTES = 104857600;

    protected RecordingDriveImportsService $recordingDriveImportsService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->recordingDriveImportsService = new RecordingDriveImportsService();
        $this->externalDriveAdminService->driveImportsServiceForTest = $this->recordingDriveImportsService;
        $this->driveService->isScanQueued = true;
        $this->announceProviderScanVerdict(true, self::GOOGLE_DRIVE_LIMIT_BYTES);
        ProviderScanDeclaringFakeAgentConnectionAdapter::$declaredMaxFileBytes = self::GOOGLE_DRIVE_LIMIT_BYTES;
        ProviderScanDeclaringFakeAgentConnectionAdapter::$isDownloadedWithoutAbuseAcknowledgement = true;
    }

    public function testACopyReturnsAtOnceWithoutTheIntakeAndWithoutWaitingForAScan(): void
    {
        $notes = $this->findListItem($this->listRoot(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID), 'Notes.txt');

        $driveImportResult = $this->externalDriveAdminService->copyItemToDrive($notes->id, self::MEMBER_ACCOUNT_ID, $this->buildOwnDrive(), '/imports');

        self::assertSame(DriveBlob::STATE_PENDING, $driveImportResult->importedFiles->first()->contentState, 'released later by its ingest');
        self::assertSame(0, $this->driveService->unscannedIngestCount, 'no intake of the connected drive\'s space');
        self::assertCount(1, $this->recordingDriveImportsService->importedFileContents);
        $fileContent = $this->recordingDriveImportsService->importedFileContents[0];
        self::assertSame('notes', $fileContent->getContent(), 'the provider\'s bytes as read');
        self::assertSame('Notes.txt', $fileContent->fileFacts->name);
        self::assertSame(hash('sha256', 'notes'), $fileContent->fileFacts->sha256, 'measured from the bytes');
        self::assertSame('text/plain', $fileContent->fileFacts->contentType);
        self::assertTrue($fileContent->fileFacts->isContentUntrusted);
    }

    public function testAnAdapterWithoutADeclarationGetsNoExemption(): void
    {
        $notes = $this->findListItem($this->listRoot(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID), 'Notes.txt');
        $this->externalDriveAdminService->copyItemToDrive($notes->id, self::MEMBER_ACCOUNT_ID, $this->buildOwnDrive(), '/imports');
        self::assertNull($this->recordingDriveImportsService->importOptions[0]->providerMalwareScanMaxBytes, 'the FAKE adapter of the evaluations declares nothing: our scan');
    }

    public function testACopyWithinTheDeclaredLimitClaimsTheProviderVerdict(): void
    {
        $this->useDeclaringAdapter();
        $notes = $this->findListItem($this->listRoot(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID), 'Notes.txt');
        $this->externalDriveAdminService->copyItemToDrive($notes->id, self::MEMBER_ACCOUNT_ID, $this->buildOwnDrive(), '/imports');
        $driveImportOptions = $this->recordingDriveImportsService->importOptions[0];
        self::assertSame(self::GOOGLE_DRIVE_LIMIT_BYTES, $driveImportOptions->providerMalwareScanMaxBytes);
        self::assertSame(AgentConnection::PROVIDER_FAKE, $driveImportOptions->importProvider);

        // a native document's export by the provider (no size in the listing: the bytes read decide) counts as checked too
        self::assertSame(self::GOOGLE_DRIVE_LIMIT_BYTES, static::getProviderMalwareScansService()->findProviderMalwareScanMaxBytesOfCopy(new ProviderScanDeclaringFakeAgentConnectionAdapter(), null, 1200, 'Strategy.md', 'text/markdown', true));
        self::assertNull(static::getProviderMalwareScansService()->findProviderMalwareScanMaxBytesOfCopy(new ProviderScanDeclaringFakeAgentConnectionAdapter(), null, 0, 'Empty.md', 'text/markdown', true), 'nothing read, nothing released on a verdict');
    }

    public function testAFileAboveTheLimitIsScannedByUs(): void
    {
        $this->useDeclaringAdapter();
        ProviderScanDeclaringFakeAgentConnectionAdapter::$declaredMaxFileBytes = 4;
        $notes = $this->findListItem($this->listRoot(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID), 'Notes.txt');
        $this->externalDriveAdminService->copyItemToDrive($notes->id, self::MEMBER_ACCOUNT_ID, $this->buildOwnDrive(), '/imports');
        self::assertNull($this->recordingDriveImportsService->importOptions[0]->providerMalwareScanMaxBytes, '5 bytes above a limit of 4');

        // the drive service's own limit counts as well
        ProviderScanDeclaringFakeAgentConnectionAdapter::$declaredMaxFileBytes = self::GOOGLE_DRIVE_LIMIT_BYTES;
        $this->announceProviderScanVerdict(true, 4);
        $this->externalDriveAdminService->copyItemToDrive($notes->id, self::MEMBER_ACCOUNT_ID, $this->buildOwnDrive(), '/imports');
        self::assertNull($this->recordingDriveImportsService->importOptions[1]->providerMalwareScanMaxBytes);
    }

    public function testAnArchiveIsScannedByUs(): void
    {
        $this->useDeclaringAdapter();
        $this->worldItemsById['file-backup'] = ['id' => 'file-backup', 'name' => 'Backup.zip', 'mimeType' => 'application/zip', 'parents' => ['root-a'], 'headRevisionId' => '1', 'content' => "PK\x03\x04 packed", 'capabilities' => $this->worldItemsById['file-notes']['capabilities']];
        $this->seedWorldItems();
        $backup = $this->findListItem($this->listRoot(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID), 'Backup.zip');
        $this->externalDriveAdminService->copyItemToDrive($backup->id, self::MEMBER_ACCOUNT_ID, $this->buildOwnDrive(), '/imports');
        self::assertNull($this->recordingDriveImportsService->importOptions[0]->providerMalwareScanMaxBytes, 'the provider cannot check inside an archive');
        self::assertTrue(ExternalDriveProviderMalwareScansService::isArchiveFile('photos.tar.gz', null));
        self::assertTrue(ExternalDriveProviderMalwareScansService::isArchiveFile('photos', 'application/x-7z-compressed'));
        self::assertFalse(ExternalDriveProviderMalwareScansService::isArchiveFile('minutes.pdf', 'application/pdf'));
    }

    public function testAnOlderDriveServiceKeepsScanningEveryCopy(): void
    {
        $this->useDeclaringAdapter();
        $this->announceProviderScanVerdict(false, null);
        $notes = $this->findListItem($this->listRoot(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID), 'Notes.txt');
        $this->externalDriveAdminService->copyItemToDrive($notes->id, self::MEMBER_ACCOUNT_ID, $this->buildOwnDrive(), '/imports');
        self::assertNull($this->recordingDriveImportsService->importOptions[0]->providerMalwareScanMaxBytes, 'no claim towards a service that announces no verdict');
    }

    public function testADeclarationThatMayOverrideTheProvidersRefusalIsNone(): void
    {
        ProviderScanDeclaringFakeAgentConnectionAdapter::$isDownloadedWithoutAbuseAcknowledgement = false;
        $externalDriveProviderMalwareScansService = static::getProviderMalwareScansService();
        self::assertNull($externalDriveProviderMalwareScansService->findProviderMalwareScanOfAdapter(new ProviderScanDeclaringFakeAgentConnectionAdapter()), 'a download with acknowledgeAbuse could fetch a flagged file');
        $this->useDeclaringAdapter();
        $notes = $this->findListItem($this->listRoot(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID), 'Notes.txt');
        $this->externalDriveAdminService->copyItemToDrive($notes->id, self::MEMBER_ACCOUNT_ID, $this->buildOwnDrive(), '/imports');
        self::assertNull($this->recordingDriveImportsService->importOptions[0]->providerMalwareScanMaxBytes);
    }

    public function testTheGoogleDriveAdapterDeclaresOneHundredMegabytesAndNoOtherAdapterInheritsIt(): void
    {
        $externalDriveProviderMalwareScansService = static::getProviderMalwareScansService();
        $googleAdapter = (new ReflectionClass(GoogleAgentConnectionAdapter::class))->newInstanceWithoutConstructor();
        $driveProviderMalwareScan = $externalDriveProviderMalwareScansService->findProviderMalwareScanOfAdapter($googleAdapter);
        self::assertNotNull($driveProviderMalwareScan);
        self::assertSame(self::GOOGLE_DRIVE_LIMIT_BYTES, $driveProviderMalwareScan->maxFileBytes);
        self::assertTrue($driveProviderMalwareScan->isDownloadedWithoutAbuseAcknowledgement);
        self::assertTrue($driveProviderMalwareScan->areNativeDocumentExportsChecked);
        self::assertNull($externalDriveProviderMalwareScansService->findProviderMalwareScanOfAdapter(new FakeAgentConnectionAdapter()), 'FAKE declares nothing');
        $googleSubclassAdapter = (new ReflectionClass(GoogleAdapterSubclassForTest::class))->newInstanceWithoutConstructor();
        self::assertNull($externalDriveProviderMalwareScansService->findProviderMalwareScanOfAdapter($googleSubclassAdapter), 'a subclass declares its own');
    }

    protected function useDeclaringAdapter(): void
    {
        /** @var AgentConnectionAdaptersService $agentConnectionAdaptersService */
        $agentConnectionAdaptersService = DDDService::instance()->getService(AgentConnectionAdaptersService::class);
        $agentConnectionAdaptersService->registerAdapter(AgentConnection::PROVIDER_FAKE, new ProviderScanDeclaringFakeAgentConnectionAdapter());
    }

    protected function announceProviderScanVerdict(bool $isEnabled, ?int $maxFileBytes): void
    {
        $driveServiceSettings = $this->driveServiceSettingsService->getSettings();
        $driveServiceSettings->providerScanVerdictEnabled = $isEnabled;
        $driveServiceSettings->providerScanVerdictMaxFileBytes = $maxFileBytes;
        $this->driveServiceSettingsService->setSettings($driveServiceSettings);
    }

    protected function buildOwnDrive(): DriveSpace
    {
        return $this->driveService->addSpace(1, 'Own drive', DriveSpace::DEFAULT_SPACE_KIND);
    }

    public static function getProviderMalwareScansService(): ExternalDriveProviderMalwareScansService
    {
        /** @var ExternalDriveProviderMalwareScansService $externalDriveProviderMalwareScansService */
        $externalDriveProviderMalwareScansService = DDDService::instance()->getService(ExternalDriveProviderMalwareScansService::class);
        return $externalDriveProviderMalwareScansService;
    }
}
