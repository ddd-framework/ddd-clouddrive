<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\External;

use DDD\Domain\AI\Entities\Connections\AgentConnection;
use DDD\Domain\AI\Exceptions\Connections\AgentConnectionProviderException;
use DDD\Domain\AI\Services\Connections\AgentConnectionAdaptersService;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalRendition;
use DDD\Domain\CloudDrive\Entities\Renditions\DriveOfficeRendition;
use DDD\Domain\CloudDrive\Exceptions\DriveExternalContentNotReleasedException;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveContentService;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Services\DDDService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\External\Fakes\DownloadCountingFakeAgentConnectionAdapter;

/**
 * The rendition route never waits for the bytes of a large file (setting `connectedDriveViewing.deferFetchAboveBytes`):
 * the first view answers PENDING (`reasonCode` FETCH_PENDING) at once and fetches after the response; a call while the
 * fetch runs starts no second one; the next call after it reads the bytes' state as before (the scan rules unchanged).
 * The limit is lowered to 10 bytes here, so the test's Office file counts as large.
 */
class ExternalDriveAdminDeferredFetchTest extends ExternalDriveAdminTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DownloadCountingFakeAgentConnectionAdapter::$downloadCount = 0;
        DownloadCountingFakeAgentConnectionAdapter::$nextDownloadFailure = null;
        /** @var AgentConnectionAdaptersService $agentConnectionAdaptersService */
        $agentConnectionAdaptersService = DDDService::instance()->getService(AgentConnectionAdaptersService::class);
        $agentConnectionAdaptersService->registerAdapter(AgentConnection::PROVIDER_FAKE, new DownloadCountingFakeAgentConnectionAdapter());
        Config::overrideSettingForTest(ExternalDriveContentService::SETTING_DEFER_VIEW_FETCH_ABOVE_BYTES, 10);
        // the provider names the file's size (the listing's `size`), as Google Drive does for a binary
        $this->worldItemsById['file-budget']['size'] = (string)strlen((string)$this->worldItemsById['file-budget']['content']);
        $this->seedWorldItems();
    }

    protected function tearDown(): void
    {
        DownloadCountingFakeAgentConnectionAdapter::$nextDownloadFailure = null;
        Config::resetSettingOverridesForTest();
        parent::tearDown();
    }

    public function testTheFirstViewOfALargeFileAnswersAtOnceAndFetchesAfterTheResponse(): void
    {
        $budgetId = $this->findListItem($this->listRoot(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID), 'Budget.docx')->id;

        $first = $this->externalDriveAdminService->requestRenditionDeferringFetch($budgetId, self::MEMBER_ACCOUNT_ID);
        self::assertSame(DriveOfficeRendition::STATE_PENDING, $first->state);
        self::assertSame(DriveOfficeRendition::REASON_FETCH_PENDING, $first->reasonCode);
        self::assertSame(ExternalDriveContentService::DEFERRED_VIEW_FETCH_RETRY_AFTER_SECONDS, $first->retryAfterSeconds);
        self::assertSame(0, $this->countProviderDownloads(), 'nothing fetched inside the request');
        self::assertCount(1, $this->externalDriveContentService->callbacksAfterResponse);

        $whileRunning = $this->externalDriveAdminService->requestRenditionDeferringFetch($budgetId, self::MEMBER_ACCOUNT_ID);
        self::assertSame(DriveOfficeRendition::REASON_FETCH_PENDING, $whileRunning->reasonCode, 'still fetching');
        self::assertCount(1, $this->externalDriveContentService->callbacksAfterResponse, 'no second fetch while one runs');

        $this->externalDriveContentService->terminate();
        self::assertSame(1, $this->countProviderDownloads(), 'fetched once, after the response');
        self::assertSame([], $this->externalDriveContentService->cachedValuesByKey, 'the mark is gone');

        $ready = $this->externalDriveAdminService->requestRenditionDeferringFetch($budgetId, self::MEMBER_ACCOUNT_ID);
        self::assertSame(DriveOfficeRendition::STATE_READY, $ready->state);
        self::assertSame('Budget.pdf', $ready->grant?->fileName);
        self::assertSame(1, $this->countProviderDownloads(), 'the fetched bytes are read, not fetched again');
        self::assertCount(1, $this->driveService->renditionRequests);
    }

    public function testASmallFileAndTheSynchronousCallFetchInTheRequest(): void
    {
        $budgetId = $this->findListItem($this->listRoot(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID), 'Budget.docx')->id;
        $synchronous = $this->externalDriveAdminService->requestRendition($budgetId, self::MEMBER_ACCOUNT_ID);
        self::assertSame(DriveOfficeRendition::STATE_READY, $synchronous->state, 'requestRendition() is unchanged');

        Config::overrideSettingForTest(ExternalDriveContentService::SETTING_DEFER_VIEW_FETCH_ABOVE_BYTES, 0);
        $strategyId = $this->findListItem($this->listRoot(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID), 'Strategy')->id;
        $native = $this->externalDriveAdminService->requestRenditionDeferringFetch($strategyId, self::MEMBER_ACCOUNT_ID);
        self::assertSame(DriveOfficeRendition::STATE_READY, $native->state, 'a native export (no size) is fetched in the request');
        self::assertSame([], $this->externalDriveContentService->callbacksAfterResponse);
    }

    public function testAFileAboveTheScanSkipLimitIsStillScannedAfterTheDeferredFetch(): void
    {
        Config::overrideSettingForTest(ExternalDriveContentService::SETTING_SKIP_MALWARE_SCAN_FOR_VIEWING_UP_TO_BYTES, 11);
        $this->driveService->isScanQueued = true;
        $budgetId = $this->findListItem($this->listRoot(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID), 'Budget.docx')->id;

        self::assertSame(DriveOfficeRendition::REASON_FETCH_PENDING, $this->externalDriveAdminService->requestRenditionDeferringFetch($budgetId, self::MEMBER_ACCOUNT_ID)->reasonCode);
        $this->externalDriveContentService->terminate();
        $budgetItem = $this->mirrorItem(self::SPACE_REPORTS, 'file-budget');
        self::assertNotNull($this->externalDriveContentService->findRendition($budgetItem, DriveExternalRendition::FORMAT_ORIGINAL), 'kept as scanned bytes');
        self::assertSame(0, $this->driveService->unscannedIngestCount, 'no view above the limit skipped our scan');

        $scanning = $this->externalDriveAdminService->requestRenditionDeferringFetch($budgetId, self::MEMBER_ACCOUNT_ID);
        self::assertSame(DriveExternalContentNotReleasedException::REASON_SCAN_PENDING, $scanning->reasonCode, 'SCAN_PENDING as before');
        self::assertSame([], $this->driveService->renditionRequests, 'no conversion before the scan released the bytes');
        self::assertSame(1, $this->countProviderDownloads());

        $this->driveService->finishQueuedScans();
        self::assertSame(DriveOfficeRendition::STATE_READY, $this->externalDriveAdminService->requestRenditionDeferringFetch($budgetId, self::MEMBER_ACCOUNT_ID)->state);
        self::assertSame(1, $this->countProviderDownloads());
    }

    public function testAFailedFetchAfterTheResponseIsAnsweredByTheNextCall(): void
    {
        $budgetId = $this->findListItem($this->listRoot(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID), 'Budget.docx')->id;
        DownloadCountingFakeAgentConnectionAdapter::$nextDownloadFailure = 'The provider did not answer.';
        self::assertSame(DriveOfficeRendition::REASON_FETCH_PENDING, $this->externalDriveAdminService->requestRenditionDeferringFetch($budgetId, self::MEMBER_ACCOUNT_ID)->reasonCode);
        $this->externalDriveContentService->terminate();
        self::assertContains(ExternalDriveContentService::DEFERRED_VIEW_FETCH_FAILED, $this->externalDriveContentService->cachedValuesByKey, 'the failure is marked');

        // the next call fetches in its own request: a provider still failing reaches the caller, one that works answers
        DownloadCountingFakeAgentConnectionAdapter::$nextDownloadFailure = 'The provider did not answer.';
        try {
            $this->externalDriveAdminService->requestRenditionDeferringFetch($budgetId, self::MEMBER_ACCOUNT_ID);
            self::fail('the failure was hidden');
        } catch (AgentConnectionProviderException $failure) {
            self::assertStringContainsString('did not answer', $failure->getMessage());
        }
        self::assertSame([], $this->externalDriveContentService->cachedValuesByKey);
        self::assertSame(DriveOfficeRendition::REASON_FETCH_PENDING, $this->externalDriveAdminService->requestRenditionDeferringFetch($budgetId, self::MEMBER_ACCOUNT_ID)->reasonCode, 'deferred again');
        $this->externalDriveContentService->terminate();
        self::assertSame(DriveOfficeRendition::STATE_READY, $this->externalDriveAdminService->requestRenditionDeferringFetch($budgetId, self::MEMBER_ACCOUNT_ID)->state);
    }

    public function testWithoutACacheTheViewFetchesInTheRequest(): void
    {
        $this->externalDriveContentService->cachedValuesByKey = null;
        $budgetId = $this->findListItem($this->listRoot(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID), 'Budget.docx')->id;
        self::assertSame(DriveOfficeRendition::STATE_READY, $this->externalDriveAdminService->requestRenditionDeferringFetch($budgetId, self::MEMBER_ACCOUNT_ID)->state);
        self::assertSame([], $this->externalDriveContentService->callbacksAfterResponse);
    }

    /** The downloads of bytes at the provider during the test */
    protected function countProviderDownloads(): int
    {
        return DownloadCountingFakeAgentConnectionAdapter::$downloadCount;
    }
}
