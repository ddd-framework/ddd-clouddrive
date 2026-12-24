<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\External;

use DDD\Domain\AI\Services\Connections\Adapters\Fake\FakeAgentConnectionAdapter;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalItemDetails;
use DDD\Domain\CloudDrive\Exceptions\DriveExternalContentNotReleasedException;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Tests\CloudDrive\Domain\CloudDrive\External\Fakes\InMemoryDriveService;

/**
 * A person's upload into a connected drive whose malware scan runs in the drive's queue and has not ended within the
 * wait: the upload is kept and answered PENDING, the same completion sent again continues once the scan has ended,
 * and only a refusing verdict purges it.
 */
class ExternalDriveAdminUploadScanPendingTest extends ExternalDriveAdminTestCase
{
    public function testAQueuedScanThatEndsWithinTheWaitIsWaitedForAndTheUploadIsWrittenInOneCompletion(): void
    {
        // a multi-tenant service: K11 answers PENDING at once, the ingest worker decides a moment later
        $this->driveService->isScanQueued = true;
        $this->driveService->queuedScansDecideAtRead = 2;
        $driveBlobId = $this->uploadBytes(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID, 'Scanned.pdf', 'scanned bytes');

        $written = $this->externalDriveAdminService->completeUpload(
            $this->externalDriveAdminService->requireUpload($driveBlobId, self::MEMBER_ACCOUNT_ID),
            self::MEMBER_ACCOUNT_ID,
            null,
            'Scanned.pdf',
            null,
            false,
            5.0
        );

        self::assertNull($written->uploadState, 'the verdict came within the wait');
        self::assertSame('Scanned.pdf', $written->item->name);
        self::assertSame('scanned bytes', $this->findProviderItemByName('Scanned.pdf', 'root-a')['content'] ?? null);
        self::assertSame(1, $this->driveService->ingestCount, 'the wait reads the blob again, it queues no second scan');
        self::assertGreaterThanOrEqual(2, $this->driveService->pendingBlobReadCount);
        self::assertSame([], $this->driveService->purgedBlobIds);
    }

    public function testTheIntakeForAStepWaitsForAQueuedVerdict(): void
    {
        $this->driveService->isScanQueued = true;
        $this->driveService->queuedScansDecideAtRead = 1;

        $driveBlob = $this->driveService->storeThroughIntakeWaitingForVerdict(self::SPACE_REPORTS, 'copied bytes', 'text/plain', 'Copy.txt', 5.0);

        self::assertSame(DriveBlob::STATE_RELEASED, $driveBlob->state);
    }

    public function testAnUploadWhoseScanStillRunsIsKeptAndTheCompletionSentAgainWritesIt(): void
    {
        $this->driveService->isScanQueued = true;
        $driveBlobId = $this->uploadBytes(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID, 'Queued.pdf', 'queued bytes');

        $pending = $this->completeUploadOf($driveBlobId, 'Queued.pdf');

        self::assertSame(DriveExternalItemDetails::UPLOAD_STATE_PENDING, $pending->uploadState);
        self::assertSame(DriveExternalContentNotReleasedException::REASON_SCAN_PENDING, $pending->reasonCode);
        self::assertGreaterThan(0, $pending->retryAfterSeconds);
        self::assertNull($pending->isConflict);
        self::assertSame('/', $pending->path, 'the answer shows the folder the file goes into');
        self::assertNull($this->findProviderItemByName('Queued.pdf', 'root-a'), 'nothing reaches the provider before the verdict');
        self::assertSame(0, FakeAgentConnectionAdapter::$recordedSteps?->count() ?? 0);
        self::assertSame([], $this->driveService->purgedBlobIds, 'the upload is kept');
        self::assertSame(DriveBlob::STATE_PENDING, $this->driveService->blobsById[$driveBlobId]->state);

        $stillPending = $this->completeUploadOf($driveBlobId, 'Queued.pdf');
        self::assertSame(DriveExternalItemDetails::UPLOAD_STATE_PENDING, $stillPending->uploadState, 'asked again before the verdict: still PENDING');
        self::assertSame(0, $this->driveService->ingestCount, 'asking again queues no second scan');

        $this->driveService->finishQueuedScans();
        $written = $this->completeUploadOf($driveBlobId, 'Queued.pdf');

        self::assertNull($written->uploadState);
        self::assertSame('Queued.pdf', $written->item->name);
        self::assertSame('queued bytes', $this->findProviderItemByName('Queued.pdf', 'root-a')['content'] ?? null);
        self::assertSame(1, $this->driveService->ingestCount, 'one scan for the upload');
        self::assertTrue($this->externalDriveContentService->isBlobHeldByRendition($driveBlobId));
        self::assertSame([], $this->driveService->purgedBlobIds);

        $repeated = $this->completeUploadOf($driveBlobId, 'Queued.pdf');
        self::assertNull($repeated->isConflict, 'a completion whose answer the client never saw is the file, no conflict');
        self::assertSame($written->item->id, $repeated->item->id);
    }

    public function testAReplacementWhoseScanStillRunsAnswersTheFileItReplaces(): void
    {
        $notes = $this->findListItem($this->listRoot(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID), 'Notes.txt');
        $this->driveService->isScanQueued = true;
        $driveBlobId = $this->uploadBytes(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID, 'Notes.txt', 'notes v2');

        $pending = $this->completeUploadOf($driveBlobId, 'Notes.txt', $notes->revision);

        self::assertSame(DriveExternalItemDetails::UPLOAD_STATE_PENDING, $pending->uploadState);
        self::assertSame($notes->id, $pending->item->id);
        self::assertSame('notes', $this->findProviderItemByName('Notes.txt', 'root-a')['content']);

        $this->driveService->finishQueuedScans();
        $replaced = $this->completeUploadOf($driveBlobId, 'Notes.txt', $notes->revision);

        self::assertNull($replaced->uploadState);
        self::assertSame('notes v2', $this->findProviderItemByName('Notes.txt', 'root-a')['content']);
    }

    public function testAVerdictThatBlocksTheBytesRefusesTheCompletionSentAgainAndPurgesTheUpload(): void
    {
        $this->driveService->isScanQueued = true;
        $driveBlobId = $this->uploadBytes(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID, 'Invoice.txt', 'x ' . InMemoryDriveService::MALWARE_MARKER . ' y');
        self::assertSame(DriveExternalItemDetails::UPLOAD_STATE_PENDING, $this->completeUploadOf($driveBlobId, 'Invoice.txt')->uploadState);

        $this->driveService->finishQueuedScans();
        try {
            $this->completeUploadOf($driveBlobId, 'Invoice.txt');
            self::fail('blocked bytes were uploaded');
        } catch (BadRequestException $refusal) {
            self::assertStringContainsString('blocked', $refusal->getMessage());
        }
        self::assertNull($this->findProviderItemByName('Invoice.txt', 'root-a'));
        self::assertSame([$driveBlobId], $this->driveService->purgedBlobIds);
        self::assertSame(0, $this->driveService->reservedBytesBySpaceId[self::SPACE_REPORTS], 'the space\'s quota does not keep the refused bytes');
    }

    protected function completeUploadOf(int $driveBlobId, string $name, ?string $expectedRevision = null): DriveExternalItemDetails
    {
        return $this->externalDriveAdminService->completeUpload(
            $this->externalDriveAdminService->requireUpload($driveBlobId, self::MEMBER_ACCOUNT_ID),
            self::MEMBER_ACCOUNT_ID,
            null,
            $name,
            $expectedRevision,
            false,
            0.0
        );
    }
}
