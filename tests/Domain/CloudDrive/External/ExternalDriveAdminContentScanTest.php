<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\External;

use DDD\Domain\AI\Entities\Connections\AgentConnection;
use DDD\Domain\AI\Services\Connections\AgentConnectionAdaptersService;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\Content\DriveContentGrant;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalContentAnswer;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalRendition;
use DDD\Domain\CloudDrive\Entities\Renditions\DriveOfficeRendition;
use DDD\Domain\CloudDrive\Exceptions\DriveExternalContentNotReleasedException;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveContentService;
use DDD\Domain\CloudDrive\Services\DriveContentTokensService;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Services\DDDService;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveExternalContentResponseDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveRenditionResponseDto;
use DDD\Tests\CloudDrive\Domain\CloudDrive\External\Fakes\DownloadCountingFakeAgentConnectionAdapter;
use DDD\Tests\CloudDrive\Domain\CloudDrive\External\Fakes\InMemoryDriveService;

/**
 * The first open of a connected drive's file while the drive's intake scans the fetched bytes in its queue: the
 * content route answers PENDING (no error), keeps the rendition of the pending blob so a repeated open fetches
 * nothing from the provider again, answers the grant once the scan released the bytes, and refuses blocked bytes
 * with a reason code. Every view goes through our scan here (the setting `connectedDriveViewing.skipMalwareScan` off:
 * a host that switches it off gets these answers back).
 */
class ExternalDriveAdminContentScanTest extends ExternalDriveAdminTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DownloadCountingFakeAgentConnectionAdapter::$downloadCount = 0;
        /** @var AgentConnectionAdaptersService $agentConnectionAdaptersService */
        $agentConnectionAdaptersService = DDDService::instance()->getService(AgentConnectionAdaptersService::class);
        $agentConnectionAdaptersService->registerAdapter(AgentConnection::PROVIDER_FAKE, new DownloadCountingFakeAgentConnectionAdapter());
        Config::overrideSettingForTest(ExternalDriveContentService::SETTING_SKIP_MALWARE_SCAN_FOR_VIEWING, false);
    }

    protected function tearDown(): void
    {
        Config::resetSettingOverridesForTest();
        parent::tearDown();
    }

    public function testTheFirstOpenDuringTheScanAnswersPendingAndTheNextOpensFetchNothingAgain(): void
    {
        $notes = $this->findListItem($this->listRoot(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID), 'Notes.txt');
        $this->driveService->isScanQueued = true;

        $firstAnswer = $this->externalDriveAdminService->requestContentGrant($notes->id, self::MEMBER_ACCOUNT_ID, DriveContentGrant::PURPOSE_INLINE);
        self::assertSame(DriveExternalContentAnswer::STATE_PENDING, $firstAnswer->state, 'pending is a state, not an error');
        self::assertSame(DriveExternalContentNotReleasedException::REASON_SCAN_PENDING, $firstAnswer->reasonCode);
        self::assertSame(ExternalDriveContentService::CONTENT_SCAN_RETRY_AFTER_SECONDS, $firstAnswer->retryAfterSeconds);
        self::assertNull($firstAnswer->grant);
        self::assertSame(1, $this->countProviderDownloads(), 'the first open fetched the bytes once');
        $notesItem = $this->mirrorItem(self::SPACE_REPORTS, 'file-notes');
        $pendingRendition = $this->externalDriveContentService->findRendition($notesItem, DriveExternalRendition::FORMAT_ORIGINAL);
        self::assertNotNull($pendingRendition, 'the rendition of the pending blob is kept, keyed by item, revision and format');
        self::assertSame(DriveBlob::STATE_PENDING, $this->driveService->blobsById[(int)$pendingRendition->driveBlobId]->state);
        $blobCount = count($this->driveService->blobsById);

        $secondAnswer = $this->externalDriveAdminService->requestContentGrant($notes->id, self::MEMBER_ACCOUNT_ID, DriveContentGrant::PURPOSE_INLINE);
        self::assertSame(DriveExternalContentAnswer::STATE_PENDING, $secondAnswer->state);
        self::assertSame(1, $this->countProviderDownloads(), 'an open during the scan fetches nothing from the provider again');
        self::assertCount($blobCount, $this->driveService->blobsById, 'and stores no second blob');
        $downloadAnswer = $this->externalDriveAdminService->requestContentGrant($notes->id, self::MEMBER_ACCOUNT_ID, DriveContentGrant::PURPOSE_DOWNLOAD);
        self::assertSame(DriveExternalContentAnswer::STATE_PENDING, $downloadAnswer->state, 'the download waits for the same blob');
        self::assertSame(1, $this->countProviderDownloads());

        $this->driveService->finishQueuedScans();

        $readyAnswer = $this->externalDriveAdminService->requestContentGrant($notes->id, self::MEMBER_ACCOUNT_ID, DriveContentGrant::PURPOSE_INLINE);
        self::assertSame(DriveExternalContentAnswer::STATE_READY, $readyAnswer->state);
        self::assertTrue($readyAnswer->isReady());
        self::assertNull($readyAnswer->reasonCode);
        self::assertSame('Notes.txt', $readyAnswer->grant?->fileName);
        self::assertTrue($readyAnswer->grant->isInline);
        self::assertSame(1, $this->countProviderDownloads(), 'the released blob of the first fetch is served');
        $contentToken = substr($readyAnswer->grant->url, (int)strrpos($readyAnswer->grant->url, '/') + 1);
        $driveExternalContentToken = (new DriveContentTokensService())->readExternalToken($contentToken);
        self::assertNotNull($driveExternalContentToken);
        self::assertSame((int)$pendingRendition->driveBlobId, $this->externalDriveAdminService->resolveContentDelivery($driveExternalContentToken)->driveBlobId, 'the blob of the first fetch is delivered');
    }

    public function testTheContentRouteSendsPendingAsAStateWithRetryAfter(): void
    {
        $responseDto = DriveExternalContentResponseDto::fromAnswer(DriveExternalContentAnswer::scanPending(3));
        self::assertSame(200, $responseDto->getStatusCode());
        self::assertSame('PENDING', $responseDto->state);
        self::assertSame('SCAN_PENDING', $responseDto->reasonCode);
        self::assertSame(3, $responseDto->retryAfterSeconds);
        self::assertNull($responseDto->grant);
        self::assertSame('3', $responseDto->headers->get('Retry-After'));

        $driveContentGrant = new DriveContentGrant();
        $driveContentGrant->fileName = 'Notes.txt';
        $readyDto = DriveExternalContentResponseDto::fromAnswer(DriveExternalContentAnswer::ready($driveContentGrant));
        self::assertSame('READY', $readyDto->state);
        self::assertSame('Notes.txt', $readyDto->grant?->fileName);
        self::assertNull($readyDto->headers->get('Retry-After'));
    }

    public function testCreateContentGrantStillRefusesAPendingScanWithATypedReasonInsteadOfTheRawState(): void
    {
        $notes = $this->findListItem($this->listRoot(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID), 'Notes.txt');
        $this->driveService->isScanQueued = true;
        try {
            $this->externalDriveAdminService->createContentGrant($notes->id, self::MEMBER_ACCOUNT_ID);
            self::fail('a pending blob was granted');
        } catch (DriveExternalContentNotReleasedException $refusal) {
            self::assertSame(DriveExternalContentNotReleasedException::REASON_SCAN_PENDING, $refusal->reasonCode);
            self::assertSame(ExternalDriveContentService::CONTENT_SCAN_RETRY_AFTER_SECONDS, $refusal->retryAfterSeconds);
            self::assertStringNotContainsString('(PENDING)', $refusal->getMessage(), 'never the raw state');
            self::assertStringNotContainsString('was not released by the intake', $refusal->getMessage());
        }
    }

    public function testBlockedBytesAreARefusalWithAReadableReasonCodeAndAreNotFetchedAgain(): void
    {
        $this->worldItemsById['file-notes']['content'] = 'x ' . InMemoryDriveService::MALWARE_MARKER . ' y';
        $this->seedWorldItems();
        $notes = $this->findListItem($this->listRoot(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID), 'Notes.txt');

        foreach ([1, 2] as $attempt) {
            try {
                $this->externalDriveAdminService->requestContentGrant($notes->id, self::MEMBER_ACCOUNT_ID, DriveContentGrant::PURPOSE_INLINE);
                self::fail('blocked bytes were granted');
            } catch (DriveExternalContentNotReleasedException $refusal) {
                self::assertSame(400, $refusal::getErrorCode());
                self::assertSame(DriveExternalContentNotReleasedException::REASON_CONTENT_INFECTED, $refusal->reasonCode, 'attempt ' . $attempt);
                self::assertNull($refusal->retryAfterSeconds);
                self::assertSame($notes->id, $refusal->driveExternalItemId);
                self::assertSame(41, $refusal->agentConnectionId);
                self::assertStringContainsString('Notes.txt', $refusal->getMessage());
                self::assertStringNotContainsString('(BLOCKED)', $refusal->getMessage());
            }
        }
        self::assertSame(1, $this->countProviderDownloads(), 'the same revision is blocked again without a new download');
    }

    public function testAScanThatCouldNotRunIsARefusalOfItsOwnCode(): void
    {
        $notes = $this->findListItem($this->listRoot(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID), 'Notes.txt');
        $this->driveService->scanFailuresBeforeVerdict = 1;
        try {
            $this->externalDriveAdminService->requestContentGrant($notes->id, self::MEMBER_ACCOUNT_ID);
            self::fail('unscanned bytes were granted');
        } catch (DriveExternalContentNotReleasedException $refusal) {
            self::assertSame(DriveExternalContentNotReleasedException::REASON_CONTENT_SCAN_FAILED, $refusal->reasonCode);
        }
    }

    public function testABlobTheServiceNoLongerHasIsFetchedOnceMore(): void
    {
        $notes = $this->findListItem($this->listRoot(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID), 'Notes.txt');
        $this->externalDriveAdminService->requestContentGrant($notes->id, self::MEMBER_ACCOUNT_ID);
        $notesItem = $this->mirrorItem(self::SPACE_REPORTS, 'file-notes');
        $storedRendition = $this->externalDriveContentService->findRendition($notesItem, DriveExternalRendition::FORMAT_ORIGINAL);
        unset($this->driveService->blobsById[(int)$storedRendition?->driveBlobId]);

        $answer = $this->externalDriveAdminService->requestContentGrant($notes->id, self::MEMBER_ACCOUNT_ID);
        self::assertTrue($answer->isReady());
        self::assertSame(2, $this->countProviderDownloads());
    }

    public function testTheRenditionRouteAnswersAPendingScanAsAStateAndOpensOnceReleased(): void
    {
        $budget = $this->findListItem($this->listRoot(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID), 'Budget.docx');
        $this->driveService->isScanQueued = true;

        $firstRendition = $this->externalDriveAdminService->requestRendition($budget->id, self::MEMBER_ACCOUNT_ID);
        self::assertSame(DriveOfficeRendition::STATE_PENDING, $firstRendition->state, 'a pending scan is a state, not a 400');
        self::assertSame(DriveExternalContentNotReleasedException::REASON_SCAN_PENDING, $firstRendition->reasonCode);
        self::assertSame(ExternalDriveContentService::CONTENT_SCAN_RETRY_AFTER_SECONDS, $firstRendition->retryAfterSeconds);
        self::assertNull($firstRendition->grant);
        self::assertNull($firstRendition->reason);
        self::assertSame([], $this->driveService->renditionRequests, 'no conversion is asked for before the scan released the bytes');
        self::assertSame(1, $this->countProviderDownloads());

        $secondRendition = $this->externalDriveAdminService->requestRendition($budget->id, self::MEMBER_ACCOUNT_ID);
        self::assertSame(DriveExternalContentNotReleasedException::REASON_SCAN_PENDING, $secondRendition->reasonCode);
        self::assertSame(1, $this->countProviderDownloads(), 'a poll during the scan fetches nothing from the provider again');

        $this->driveService->finishQueuedScans();

        $readyRendition = $this->externalDriveAdminService->requestRendition($budget->id, self::MEMBER_ACCOUNT_ID);
        self::assertSame(DriveOfficeRendition::STATE_READY, $readyRendition->state);
        self::assertNull($readyRendition->reasonCode);
        self::assertNull($readyRendition->retryAfterSeconds);
        self::assertSame('Budget.pdf', $readyRendition->grant?->fileName);
        self::assertSame(1, $this->countProviderDownloads(), 'the released blob of the first fetch is converted');
        self::assertCount(1, $this->driveService->renditionRequests);
    }

    public function testTheRenditionOfANativeDocumentWaitsForTheScanToo(): void
    {
        $strategy = $this->findListItem($this->listRoot(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID), 'Strategy');
        $this->driveService->isScanQueued = true;

        $pendingRendition = $this->externalDriveAdminService->requestRendition($strategy->id, self::MEMBER_ACCOUNT_ID);
        self::assertSame(DriveOfficeRendition::STATE_PENDING, $pendingRendition->state);
        self::assertSame(DriveExternalContentNotReleasedException::REASON_SCAN_PENDING, $pendingRendition->reasonCode);

        $this->driveService->finishQueuedScans();

        $readyRendition = $this->externalDriveAdminService->requestRendition($strategy->id, self::MEMBER_ACCOUNT_ID);
        self::assertSame(DriveOfficeRendition::STATE_READY, $readyRendition->state);
        self::assertSame('Strategy.pdf', $readyRendition->grant?->fileName);
    }

    public function testTheRenditionOfBlockedBytesStaysARefusalWithItsReasonCode(): void
    {
        $this->worldItemsById['file-budget']['content'] = 'x ' . InMemoryDriveService::MALWARE_MARKER . ' y';
        $this->seedWorldItems();
        $budget = $this->findListItem($this->listRoot(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID), 'Budget.docx');
        try {
            $this->externalDriveAdminService->requestRendition($budget->id, self::MEMBER_ACCOUNT_ID);
            self::fail('blocked bytes were converted');
        } catch (DriveExternalContentNotReleasedException $refusal) {
            self::assertSame(400, $refusal::getErrorCode());
            self::assertContains($refusal->reasonCode, [DriveExternalContentNotReleasedException::REASON_CONTENT_INFECTED, DriveExternalContentNotReleasedException::REASON_CONTENT_BLOCKED]);
            self::assertNull($refusal->retryAfterSeconds);
            self::assertStringContainsString('Budget.docx', $refusal->getMessage());
        }
        self::assertSame([], $this->driveService->renditionRequests);
    }

    public function testTheRenditionRouteSendsPendingAsAStateWithRetryAfter(): void
    {
        $responseDto = DriveRenditionResponseDto::fromRendition(DriveOfficeRendition::scanPending(3));
        self::assertSame(200, $responseDto->getStatusCode());
        self::assertSame('PENDING', $responseDto->state);
        self::assertSame('SCAN_PENDING', $responseDto->reasonCode);
        self::assertSame(3, $responseDto->retryAfterSeconds);
        self::assertNull($responseDto->grant);
        self::assertSame('3', $responseDto->headers->get('Retry-After'));

        $convertingDto = DriveRenditionResponseDto::fromRendition(DriveOfficeRendition::create(DriveOfficeRendition::STATE_PENDING));
        self::assertSame('PENDING', $convertingDto->state);
        self::assertNull($convertingDto->reasonCode, 'a conversion that runs keeps its old shape');
        self::assertNull($convertingDto->headers->get('Retry-After'));
    }

    /** The downloads of bytes at the provider during the test */
    protected function countProviderDownloads(): int
    {
        return DownloadCountingFakeAgentConnectionAdapter::$downloadCount;
    }
}
