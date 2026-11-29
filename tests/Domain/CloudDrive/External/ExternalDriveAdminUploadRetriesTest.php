<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\External;

use DDD\Domain\AI\Services\Connections\Adapters\Fake\FakeAgentConnectionAdapter;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalItemDetails;
use DDD\Domain\CloudDrive\Entities\Uploads\DriveUploadRequest;
use DDD\Domain\CloudDrive\Entities\Uploads\DriveUploadReservation;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveAdminService;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\NotFoundException;
use DDD\Tests\CloudDrive\Domain\CloudDrive\Fakes\InMemoryExternalDriveBlobsService;
use ReflectionProperty;

/**
 * A completion or a reserve that is sent again (a client that never saw the answer, a file uploaded a second time):
 * an upload that arrived answers its file as a plain success without a second write at the provider, one completion
 * of an upload runs at a time, and a reserve never hands out an upload that is gone.
 */
class ExternalDriveAdminUploadRetriesTest extends ExternalDriveAdminTestCase
{
    public function testACompletionSentAgainAfterItArrivedAnswersTheSameFileAndWritesNothing(): void
    {
        $driveBlobId = $this->uploadBytes(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID, 'New.txt', 'fresh bytes');
        $first = $this->complete($driveBlobId, 'New.txt');
        $stepsAfterTheFirst = $this->countProviderSteps();

        $again = $this->complete($driveBlobId, 'New.txt');

        self::assertNull($again->isConflict, 'its own upload is no conflict');
        self::assertSame($first->item->id, $again->item->id);
        self::assertSame($first->item->revision, $again->item->revision);
        self::assertSame('/New.txt', $again->path);
        self::assertSame($stepsAfterTheFirst, $this->countProviderSteps(), 'nothing was written at the provider again');
        self::assertSame(1, $this->countProviderItemsNamed('New.txt'));
        self::assertSame([], $this->driveBlobsService->purgedBlobIds);
        self::assertSame([], $this->externalDriveAdminService->heldCompletionLocks, 'the completion lock is given back');
    }

    public function testAReplaceSentAgainWithTheRevisionItReplacedAnswersTheReplacedFile(): void
    {
        $notes = $this->findListItem($this->listRoot(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID), 'Notes.txt');
        $driveBlobId = $this->uploadBytes(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID, 'Notes.txt', 'notes v2');
        $replaced = $this->complete($driveBlobId, 'Notes.txt', $notes->revision);
        self::assertNotSame($notes->revision, $replaced->item->revision);
        $stepsAfterTheReplace = $this->countProviderSteps();

        // the same request again: its `expectedRevision` is the one the first request replaced
        $again = $this->complete($driveBlobId, 'Notes.txt', $notes->revision);

        self::assertNull($again->isConflict, 'not "the file changed since you opened it": the change is this upload');
        self::assertSame($replaced->item->id, $again->item->id);
        self::assertSame($replaced->item->revision, $again->item->revision);
        self::assertSame($stepsAfterTheReplace, $this->countProviderSteps());
        self::assertSame('notes v2', $this->findProviderItemByName('Notes.txt', 'root-a')['content']);
    }

    public function testAnotherUploadOfThatNameStillConflicts(): void
    {
        $this->complete($this->uploadBytes(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID, 'New.txt', 'fresh bytes'), 'New.txt');
        $stepsAfterTheFirst = $this->countProviderSteps();

        foreach (['other bytes', 'fresh bytes'] as $content) {
            $otherBlobId = $this->uploadBytes(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID, 'New.txt', $content);
            $conflict = $this->complete($otherBlobId, 'New.txt');
            self::assertTrue($conflict->isConflict, 'a different upload is asked about, also one with the same bytes');
            self::assertSame('a file of this name exists in the folder', $conflict->conflictReason);
            self::assertSame(DriveBlob::STATE_UPLOADING, $this->driveBlobsService->blobsById[$otherBlobId]->state);
        }
        self::assertSame($stepsAfterTheFirst, $this->countProviderSteps());
    }

    public function testAnUploadWhoseFileChangedAgainAtTheProviderIsNotTakenForArrived(): void
    {
        $driveBlobId = $this->uploadBytes(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID, 'New.txt', 'fresh bytes');
        $first = $this->complete($driveBlobId, 'New.txt');
        // someone saves the file at the provider afterwards; the folder is listed again
        $world = new ReflectionProperty(FakeAgentConnectionAdapter::class, 'world');
        $worldValue = $world->getValue();
        foreach ($worldValue['drive']['items'] as $itemIndex => $itemJson) {
            if (($itemJson['name'] ?? null) === 'New.txt') {
                $worldValue['drive']['items'][$itemIndex]['headRevisionId'] = '9';
                $worldValue['drive']['items'][$itemIndex]['content'] = 'bytes of someone else';
            }
        }
        $world->setValue(null, $worldValue);
        $this->externalDriveAdminService->testTimestamp += 3600;

        $again = $this->complete($driveBlobId, 'New.txt');

        self::assertTrue($again->isConflict, 'the current revision is not this upload');
        self::assertSame($first->item->id, $again->item->id);
        self::assertSame('bytes of someone else', $this->findProviderItemByName('New.txt', 'root-a')['content']);
    }

    public function testAnUploadThatLostAgainstEqualContentIsRecognisedUntilTheSweepRemovedIt(): void
    {
        $this->complete($this->uploadBytes(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID, 'First.txt', 'same bytes'), 'First.txt');
        $driveBlobId = $this->uploadBytes(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID, 'Second.txt', 'same bytes');
        $first = $this->complete($driveBlobId, 'Second.txt');
        self::assertSame('same bytes', $this->findProviderItemByName('Second.txt', 'root-a')['content']);
        $uploadedBlob = $this->driveBlobsService->blobsById[$driveBlobId];
        self::assertSame(DriveBlob::STATE_PURGING, $uploadedBlob->state, 'the intake kept the equal blob of the space and marked this one');
        self::assertSame(hash('sha256', 'same bytes'), $uploadedBlob->sha256, 'it keeps the hash the intake computed');
        $stepsAfterTheFirst = $this->countProviderSteps();

        $again = $this->complete($driveBlobId, 'Second.txt');
        self::assertNull($again->isConflict);
        self::assertSame($first->item->id, $again->item->id);
        self::assertSame($stepsAfterTheFirst, $this->countProviderSteps());

        // under another name the closed upload is nothing: the person is sent to the folder first
        try {
            $this->complete($driveBlobId, 'Third.txt');
            self::fail('a closed upload was completed');
        } catch (BadRequestException $refusal) {
            self::assertSame(ExternalDriveAdminService::CLOSED_UPLOAD_MESSAGE, $refusal->getMessage());
            self::assertStringContainsString('Reload the folder', $refusal->getMessage());
        }
        self::assertNull($this->findProviderItemByName('Third.txt', 'root-a'));

        // not recognisable any more once the sweep removed the row: the answer says where to look
        $this->driveBlobsService->purgeBlob($uploadedBlob);
        try {
            $this->externalDriveAdminService->requireUpload($driveBlobId, self::MEMBER_ACCOUNT_ID);
            self::fail('a removed upload was found');
        } catch (NotFoundException $refusal) {
            self::assertStringContainsString('reload the folder', $refusal->getMessage());
        }
    }

    public function testOneCompletionOfAnUploadRunsAtATime(): void
    {
        $driveBlobId = $this->uploadBytes(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID, 'New.txt', 'fresh bytes');
        $this->externalDriveAdminService->heldCompletionLocks[$driveBlobId] = 'lock-of-another-request';

        try {
            $this->complete($driveBlobId, 'New.txt');
            self::fail('two completions of one upload ran');
        } catch (BadRequestException $refusal) {
            self::assertStringContainsString('still being completed', $refusal->getMessage());
            self::assertStringContainsString('Reload the folder', $refusal->getMessage());
        }
        self::assertSame(0, $this->countProviderSteps());
        self::assertSame(DriveBlob::STATE_UPLOADING, $this->driveBlobsService->blobsById[$driveBlobId]->state);
        self::assertSame('lock-of-another-request', $this->externalDriveAdminService->heldCompletionLocks[$driveBlobId], 'the other request keeps its lock');

        // the other request ended (here: without a result); this one completes
        unset($this->externalDriveAdminService->heldCompletionLocks[$driveBlobId]);
        self::assertSame('New.txt', $this->complete($driveBlobId, 'New.txt')->item->name);

        // a refused completion gives its lock back too
        $blockedBlobId = $this->uploadBytes(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID, 'Bad.txt', InMemoryExternalDriveBlobsService::MALWARE_MARKER);
        try {
            $this->complete($blockedBlobId, 'Bad.txt');
            self::fail('blocked bytes were uploaded');
        } catch (BadRequestException) {
        }
        self::assertSame([], $this->externalDriveAdminService->heldCompletionLocks);
    }

    public function testAReserveWithTheKeyOfAnUploadThatIsGoneAnswersAFreshUpload(): void
    {
        $idempotencyKey = 'space-101/root/Invoice.txt/14/1764400000';
        $blockedContent = 'x ' . InMemoryExternalDriveBlobsService::MALWARE_MARKER . ' y';
        $blockedBlobId = $this->uploadBytes(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID, 'Invoice.txt', $blockedContent, 'text/plain', $idempotencyKey);
        try {
            $this->complete($blockedBlobId, 'Invoice.txt');
            self::fail('blocked bytes were uploaded');
        } catch (BadRequestException) {
        }
        self::assertSame([$blockedBlobId], $this->driveBlobsService->purgedBlobIds);

        $driveUploadReservation = $this->reserve('Invoice.txt', strlen($blockedContent), $idempotencyKey);
        self::assertNotSame($blockedBlobId, $driveUploadReservation->driveBlobId, 'never the purged upload');
        self::assertFalse($driveUploadReservation->isContentKnown, 'the bytes are sent again');
        self::assertSame(DriveBlob::STATE_UPLOADING, $this->driveBlobsService->blobsById[$driveUploadReservation->driveBlobId]->state);

        // an upload the intake marked for the sweep (equal content of the space won) is not handed out again either
        $this->complete($this->uploadBytes(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID, 'First.txt', 'same bytes'), 'First.txt');
        $otherKey = 'space-101/root/Second.txt/10/1764400001';
        $markedBlobId = $this->uploadBytes(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID, 'Second.txt', 'same bytes', 'text/plain', $otherKey);
        $this->complete($markedBlobId, 'Second.txt');
        self::assertSame(DriveBlob::STATE_PURGING, $this->driveBlobsService->blobsById[$markedBlobId]->state);
        $reservationAfterTheMark = $this->reserve('Second.txt', 10, $otherKey);
        self::assertNotSame($markedBlobId, $reservationAfterTheMark->driveBlobId);
        self::assertFalse($reservationAfterTheMark->isContentKnown);
    }

    public function testAReserveWithTheKeyOfAnUploadThatArrivedDoesNotEndInAConflictWithItself(): void
    {
        $idempotencyKey = 'space-101/root/New.txt/11/1764400002';
        $driveBlobId = $this->uploadBytes(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID, 'New.txt', 'fresh bytes', 'text/plain', $idempotencyKey);
        $first = $this->complete($driveBlobId, 'New.txt');
        $stepsAfterTheFirst = $this->countProviderSteps();

        // the same file is uploaded again: the reserve answers the blob that arrived, the client sends no bytes
        $driveUploadReservation = $this->reserve('New.txt', 11, $idempotencyKey);
        self::assertSame($driveBlobId, $driveUploadReservation->driveBlobId);
        self::assertTrue($driveUploadReservation->isContentKnown);

        $again = $this->complete($driveUploadReservation->driveBlobId, 'New.txt');
        self::assertNull($again->isConflict, 'the file already is this upload');
        self::assertSame($first->item->id, $again->item->id);
        self::assertSame($stepsAfterTheFirst, $this->countProviderSteps());
    }

    protected function complete(int $driveBlobId, string $name, ?string $expectedRevision = null): DriveExternalItemDetails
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

    protected function reserve(string $fileName, int $sizeBytes, string $idempotencyKey): DriveUploadReservation
    {
        $driveUploadRequest = new DriveUploadRequest();
        $driveUploadRequest->sizeBytes = $sizeBytes;
        $driveUploadRequest->contentType = 'text/plain';
        $driveUploadRequest->fileName = $fileName;
        $driveUploadRequest->idempotencyKey = $idempotencyKey;
        return $this->externalDriveAdminService->reserveUpload($this->space(self::SPACE_REPORTS), self::MEMBER_ACCOUNT_ID, $driveUploadRequest);
    }

    protected function countProviderSteps(): int
    {
        return FakeAgentConnectionAdapter::$recordedSteps?->count() ?? 0;
    }

    protected function countProviderItemsNamed(string $name): int
    {
        $count = 0;
        foreach ((array)((new ReflectionProperty(FakeAgentConnectionAdapter::class, 'world'))->getValue()['drive']['items'] ?? []) as $itemJson) {
            $count += ($itemJson['name'] ?? null) === $name && empty($itemJson['trashed']) ? 1 : 0;
        }
        return $count;
    }
}
