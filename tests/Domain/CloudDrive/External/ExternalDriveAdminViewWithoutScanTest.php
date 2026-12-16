<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\External;

use DDD\Domain\AI\Entities\Connections\AgentConnection;
use DDD\Domain\AI\Services\Connections\AgentConnectionAdaptersService;
use DDD\Domain\CloudDrive\Entities\Content\DriveContentGrant;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalContentAnswer;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalRendition;
use DDD\Domain\CloudDrive\Entities\Renditions\DriveOfficeRendition;
use DDD\Domain\CloudDrive\Exceptions\DriveExternalContentNotReleasedException;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveContentService;
use DDD\Domain\CloudDrive\Services\DriveContentTokensService;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Services\DDDService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\External\Fakes\DownloadCountingFakeAgentConnectionAdapter;
use DDD\Tests\CloudDrive\Domain\CloudDrive\External\Fakes\InMemoryDriveService;

/**
 * Viewing a connected drive's file without our malware scan (setting `connectedDriveViewing.skipMalwareScan`, default
 * on): the preview, the rendition and the download open at once for a file within the limit (100 MB, the size the
 * provider scans), while a larger file, every read of the agent or a copy, and a host that switches the setting off
 * still wait for our scan. The drive service's intake queues its scans here ({@see InMemoryDriveService::$isScanQueued}),
 * so every scanned path answers PENDING.
 */
class ExternalDriveAdminViewWithoutScanTest extends ExternalDriveAdminTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DownloadCountingFakeAgentConnectionAdapter::$downloadCount = 0;
        /** @var AgentConnectionAdaptersService $agentConnectionAdaptersService */
        $agentConnectionAdaptersService = DDDService::instance()->getService(AgentConnectionAdaptersService::class);
        $agentConnectionAdaptersService->registerAdapter(AgentConnection::PROVIDER_FAKE, new DownloadCountingFakeAgentConnectionAdapter());
        $this->driveService->isScanQueued = true;
    }

    protected function tearDown(): void
    {
        Config::resetSettingOverridesForTest();
        parent::tearDown();
    }

    public function testAFileWithinTheLimitOpensAtOnceWithoutOurScan(): void
    {
        $notes = $this->findListItem($this->listRoot(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID), 'Notes.txt');

        $answer = $this->externalDriveAdminService->requestContentGrant($notes->id, self::MEMBER_ACCOUNT_ID, DriveContentGrant::PURPOSE_INLINE);
        self::assertSame(DriveExternalContentAnswer::STATE_READY, $answer->state, 'no wait for a scan');
        self::assertSame('Notes.txt', $answer->grant?->fileName, 'the original under the provider\'s name');
        self::assertSame(1, $this->driveService->unscannedIngestCount, 'the intake ran without the malware scan');
        $notesItem = $this->mirrorItem(self::SPACE_REPORTS, 'file-notes');
        $viewRendition = $this->externalDriveContentService->findRendition($notesItem, DriveExternalRendition::buildUnscannedViewFormat(DriveExternalRendition::FORMAT_ORIGINAL));
        self::assertNotNull($viewRendition, 'kept under the unscanned view format');
        self::assertNull($this->externalDriveContentService->findRendition($notesItem, DriveExternalRendition::FORMAT_ORIGINAL), 'never as the scanned original');
        self::assertContains((int)$viewRendition->driveBlobId, $this->driveService->unscannedBlobIds);

        $contentToken = substr($answer->grant->url, (int)strrpos($answer->grant->url, '/') + 1);
        $driveExternalContentToken = (new DriveContentTokensService())->readExternalToken($contentToken);
        self::assertNotNull($driveExternalContentToken);
        $driveContentDelivery = $this->externalDriveAdminService->resolveContentDelivery($driveExternalContentToken);
        self::assertSame((int)$viewRendition->driveBlobId, $driveContentDelivery->driveBlobId, 'the content route serves the viewed bytes');
        self::assertSame('Notes.txt', $driveContentDelivery->fileName);

        $download = $this->externalDriveAdminService->requestContentGrant($notes->id, self::MEMBER_ACCOUNT_ID, DriveContentGrant::PURPOSE_DOWNLOAD);
        self::assertTrue($download->isReady(), 'the download is a view as well');
        self::assertSame(1, $this->countProviderDownloads(), 'one fetch per revision');
    }

    public function testThePreviewOfAnOfficeFileAndANativeDocumentOpensWithoutOurScan(): void
    {
        $root = $this->listRoot(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID);
        $budgetRendition = $this->externalDriveAdminService->requestRendition($this->findListItem($root, 'Budget.docx')->id, self::MEMBER_ACCOUNT_ID);
        self::assertSame(DriveOfficeRendition::STATE_READY, $budgetRendition->state);
        self::assertSame('Budget.pdf', $budgetRendition->grant?->fileName);
        self::assertCount(1, $this->driveService->renditionRequests, 'the service converts the viewed bytes');
        $convertedBlobId = (int)explode(' ', $this->driveService->renditionRequests[0])[0];
        self::assertContains($convertedBlobId, $this->driveService->unscannedBlobIds);

        $strategyRendition = $this->externalDriveAdminService->requestRendition($this->findListItem($root, 'Strategy')->id, self::MEMBER_ACCOUNT_ID);
        self::assertSame(DriveOfficeRendition::STATE_READY, $strategyRendition->state, 'the provider\'s PDF export opens at once');
        self::assertSame('Strategy.pdf', $strategyRendition->grant?->fileName);
    }

    public function testAFileAboveTheLimitStillWaitsForOurScan(): void
    {
        Config::overrideSettingForTest(ExternalDriveContentService::SETTING_SKIP_MALWARE_SCAN_FOR_VIEWING_UP_TO_BYTES, 3);
        $root = $this->listRoot(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID);

        $answer = $this->externalDriveAdminService->requestContentGrant($this->findListItem($root, 'Notes.txt')->id, self::MEMBER_ACCOUNT_ID, DriveContentGrant::PURPOSE_INLINE);
        self::assertSame(DriveExternalContentAnswer::STATE_PENDING, $answer->state, '5 bytes are above a limit of 3');
        self::assertSame(DriveExternalContentNotReleasedException::REASON_SCAN_PENDING, $answer->reasonCode);
        self::assertSame(ExternalDriveContentService::CONTENT_SCAN_RETRY_AFTER_SECONDS, $answer->retryAfterSeconds);

        // a native document has no size in the listing: its export is measured once fetched
        $strategyRendition = $this->externalDriveAdminService->requestRendition($this->findListItem($root, 'Strategy')->id, self::MEMBER_ACCOUNT_ID);
        self::assertSame(DriveOfficeRendition::STATE_PENDING, $strategyRendition->state);
        self::assertSame(DriveExternalContentNotReleasedException::REASON_SCAN_PENDING, $strategyRendition->reasonCode);
        self::assertNotNull($this->externalDriveContentService->findRendition($this->mirrorItem(self::SPACE_REPORTS, 'doc-strategy'), DriveExternalRendition::FORMAT_PDF), 'kept as the scanned export');
        self::assertSame(0, $this->driveService->unscannedIngestCount, 'nothing above the limit skipped the scan');
    }

    public function testTheAgentTheSandboxZipsAndCopiesStillReadOnlyScannedBytes(): void
    {
        $notes = $this->findListItem($this->listRoot(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID), 'Notes.txt');
        self::assertTrue($this->externalDriveAdminService->requestContentGrant($notes->id, self::MEMBER_ACCOUNT_ID, DriveContentGrant::PURPOSE_INLINE)->isReady());
        $driveSpace = $this->space(self::SPACE_REPORTS);
        $driveReach = $this->externalDriveSpacesService->requireReachOfSpaceForPerson($driveSpace, self::MEMBER_ACCOUNT_ID);
        $notesItem = $this->mirrorItem(self::SPACE_REPORTS, 'file-notes');

        try {
            // the read behind the agent's tools, the sandbox, ZIP downloads and copies into our drive
            $this->externalDriveContentService->materialize($driveSpace, $driveReach, $notesItem, self::MEMBER_ACCOUNT_ID);
            self::fail('the viewed bytes were handed on without our scan');
        } catch (DriveExternalContentNotReleasedException $refusal) {
            self::assertSame(DriveExternalContentNotReleasedException::REASON_SCAN_PENDING, $refusal->reasonCode);
        }
        self::assertSame(2, $this->countProviderDownloads(), 'the scanned read fetches its own bytes');

        $this->driveService->finishQueuedScans();
        $scannedRendition = $this->externalDriveContentService->materialize($driveSpace, $driveReach, $this->mirrorItem(self::SPACE_REPORTS, 'file-notes'), self::MEMBER_ACCOUNT_ID);
        self::assertSame(DriveExternalRendition::FORMAT_ORIGINAL, $scannedRendition->format);
        self::assertNotContains((int)$scannedRendition->driveBlobId, $this->driveService->unscannedBlobIds, 'only bytes our scan released');
        self::assertSame(2, $this->countProviderDownloads());
    }

    public function testBytesOurScanAlreadyBlockedAreNeverShownWithoutIt(): void
    {
        $this->worldItemsById['file-notes']['content'] = 'x ' . InMemoryDriveService::MALWARE_MARKER . ' y';
        $this->seedWorldItems();
        $this->driveService->isScanQueued = false;
        $notes = $this->findListItem($this->listRoot(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID), 'Notes.txt');
        $driveSpace = $this->space(self::SPACE_REPORTS);
        $driveReach = $this->externalDriveSpacesService->requireReachOfSpaceForPerson($driveSpace, self::MEMBER_ACCOUNT_ID);
        try {
            $this->externalDriveContentService->materialize($driveSpace, $driveReach, $this->mirrorItem(self::SPACE_REPORTS, 'file-notes'), self::MEMBER_ACCOUNT_ID);
            self::fail('blocked bytes were read');
        } catch (DriveExternalContentNotReleasedException $refusal) {
            self::assertSame(DriveExternalContentNotReleasedException::REASON_CONTENT_INFECTED, $refusal->reasonCode);
        }

        try {
            $this->externalDriveAdminService->requestContentGrant($notes->id, self::MEMBER_ACCOUNT_ID, DriveContentGrant::PURPOSE_INLINE);
            self::fail('bytes our scan blocked were shown');
        } catch (DriveExternalContentNotReleasedException $refusal) {
            self::assertSame(DriveExternalContentNotReleasedException::REASON_CONTENT_INFECTED, $refusal->reasonCode, 'the scan\'s verdict stands');
        }
        self::assertSame(0, $this->driveService->unscannedIngestCount);
    }

    public function testAHostThatSwitchesTheSettingOffGetsTheScanBack(): void
    {
        Config::overrideSettingForTest(ExternalDriveContentService::SETTING_SKIP_MALWARE_SCAN_FOR_VIEWING, false);
        $root = $this->listRoot(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID);

        $answer = $this->externalDriveAdminService->requestContentGrant($this->findListItem($root, 'Notes.txt')->id, self::MEMBER_ACCOUNT_ID, DriveContentGrant::PURPOSE_INLINE);
        self::assertSame(DriveExternalContentAnswer::STATE_PENDING, $answer->state);
        self::assertSame(DriveExternalContentNotReleasedException::REASON_SCAN_PENDING, $answer->reasonCode);
        $rendition = $this->externalDriveAdminService->requestRendition($this->findListItem($root, 'Budget.docx')->id, self::MEMBER_ACCOUNT_ID);
        self::assertSame(DriveExternalContentNotReleasedException::REASON_SCAN_PENDING, $rendition->reasonCode);
        self::assertSame(0, $this->driveService->unscannedIngestCount);
        self::assertSame([], $this->driveService->renditionRequests);

        $this->driveService->finishQueuedScans();
        self::assertTrue($this->externalDriveAdminService->requestContentGrant($this->findListItem($root, 'Notes.txt')->id, self::MEMBER_ACCOUNT_ID, DriveContentGrant::PURPOSE_INLINE)->isReady());
    }

    /** The downloads of bytes at the provider during the test */
    protected function countProviderDownloads(): int
    {
        return DownloadCountingFakeAgentConnectionAdapter::$downloadCount;
    }
}
