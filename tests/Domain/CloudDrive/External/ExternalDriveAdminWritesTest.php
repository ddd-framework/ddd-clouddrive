<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\External;

use DDD\Domain\AI\Entities\Connections\AgentConnectionPermission;
use DDD\Domain\AI\Exceptions\Connections\AgentConnectionRefusedException;
use DDD\Domain\AI\Services\Connections\Adapters\Fake\FakeAgentConnectionAdapter;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalRendition;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\Uploads\DriveUploadRequest;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\ForbiddenException;
use DDD\Infrastructure\Exceptions\NotFoundException;
use DDD\Tests\CloudDrive\Domain\CloudDrive\Fakes\InMemoryExternalDriveBlobsService;
use Throwable;

/**
 * What a person changes in a connected drive from the file manager: new folder, rename, move, trash, upload and
 * replace. Every write runs as a person's step through the connection gate (the level of the release that holds the
 * root, the roots, the audit); the mirror shows the result at once.
 */
class ExternalDriveAdminWritesTest extends ExternalDriveAdminTestCase
{
    public function testAMemberWithTheWriteLevelCreatesAFolderAtTheProvider(): void
    {
        $itemDetails = $this->externalDriveAdminService->createFolder($this->space(self::SPACE_REPORTS), self::MEMBER_ACCOUNT_ID, null, ' Drafts ');

        self::assertSame('Drafts', $itemDetails->item->name);
        self::assertSame('/Drafts', $itemDetails->path);
        self::assertSame((int)$this->mirrorItem(self::SPACE_REPORTS, 'root-a')->id, $itemDetails->item->parentNodeId);
        self::assertNotNull($this->findProviderItemByName('Drafts', 'root-a'), 'the folder exists at the provider');
        self::assertContains('person.drive.createFolder', $this->agentConnectionActionsService->findRecordedToolNames(), 'the write ran through the gate and is audited as a person\'s');
        self::assertContains('Drafts', $this->namesOf($this->externalDriveAdminService->listKnownFolders($this->space(self::SPACE_REPORTS), self::MEMBER_ACCOUNT_ID)->items));

        $nestedDetails = $this->externalDriveAdminService->createFolder($this->space(self::SPACE_REPORTS), self::MEMBER_ACCOUNT_ID, $itemDetails->item->id, 'Q1');
        self::assertSame('/Drafts/Q1', $nestedDetails->path);
    }

    public function testAWriteIsRefusedWithoutTheLevelWithoutAReachAndForARootTheReleaseDoesNotHold(): void
    {
        try {
            $this->externalDriveAdminService->createFolder($this->space(self::SPACE_TEAM_B), self::MEMBER_ACCOUNT_ID, null, 'Drafts');
            self::fail('level READ wrote');
        } catch (ForbiddenException $refusal) {
            self::assertStringContainsString(AgentConnectionPermission::LEVEL_READ, $refusal->getMessage());
            self::assertStringContainsString(AgentConnectionPermission::LEVEL_WRITE_WITH_APPROVAL, $refusal->getMessage(), 'the refusal names the level it needs');
        }
        foreach ([
            'a stranger' => [self::SPACE_REPORTS, self::STRANGER_ACCOUNT_ID],
            'a root no release of the member holds' => [self::SPACE_TEAM_C, self::MEMBER_ACCOUNT_ID],
            'a drive of another owner' => [self::SPACE_MARKETING, self::OWNER_ACCOUNT_ID],
        ] as $case => [$driveSpaceId, $accountId]) {
            try {
                $this->externalDriveAdminService->createFolder($this->space($driveSpaceId), $accountId, null, 'Drafts');
                self::fail($case . ' wrote');
            } catch (ForbiddenException) {
            }
            $driveUploadRequest = new DriveUploadRequest();
            $driveUploadRequest->sizeBytes = 3;
            try {
                $this->externalDriveAdminService->reserveUpload($this->space($driveSpaceId), $accountId, $driveUploadRequest);
                self::fail($case . ' reserved an upload');
            } catch (ForbiddenException) {
            }
        }
        self::assertSame(0, FakeAgentConnectionAdapter::$recordedSteps?->count() ?? 0, 'nothing reached the provider');
        self::assertSame([], $this->driveBlobsService->blobsById);

        $this->expectException(BadRequestException::class);
        $this->externalDriveAdminService->createFolder($this->space(self::SPACE_REPORTS), self::MEMBER_ACCOUNT_ID, null, 'a/b');
    }

    public function testAnItemIsRenamedAndMovedInsideItsOwnSpace(): void
    {
        $rootItems = $this->listRoot(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID);
        $notes = $this->findListItem($rootItems, 'Notes.txt');
        $folder = $this->findListItem($rootItems, '2026');

        $renamed = $this->externalDriveAdminService->moveItem($notes->id, self::MEMBER_ACCOUNT_ID, null, 'Notes old.txt');
        self::assertSame('/Notes old.txt', $renamed->path);
        self::assertSame($notes->id, $renamed->item->id, 'the item keeps its id');

        $moved = $this->externalDriveAdminService->moveItem($notes->id, self::MEMBER_ACCOUNT_ID, $folder->id, 'Notes 2026.txt');
        self::assertSame('/2026/Notes 2026.txt', $moved->path);
        self::assertSame($folder->id, $moved->item->parentNodeId);
        self::assertNotNull($this->findProviderItemByName('Notes 2026.txt', 'sub-a'));
        self::assertNull($this->findProviderItemByName('Notes.txt', 'root-a'));
        $recordedToolNames = $this->agentConnectionActionsService->findRecordedToolNames();
        self::assertContains('person.drive.rename', $recordedToolNames);
        self::assertContains('person.drive.move', $recordedToolNames);
        self::assertNotContains('Notes old.txt', $this->namesOf($this->listRoot(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID)));
    }

    public function testAMoveIntoAnotherSpaceIntoItselfOrOfTheRootIsRefused(): void
    {
        $rootItems = $this->listRoot(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID);
        $notes = $this->findListItem($rootItems, 'Notes.txt');
        $folder = $this->findListItem($rootItems, '2026');
        $this->listRoot(self::SPACE_TEAM_B, self::MEMBER_ACCOUNT_ID);
        $rootOfOtherSpace = $this->mirrorItem(self::SPACE_TEAM_B, 'root-b');
        $stepsBefore = FakeAgentConnectionAdapter::$recordedSteps?->count() ?? 0;

        try {
            $this->externalDriveAdminService->moveItem($notes->id, self::OWNER_ACCOUNT_ID, (int)$rootOfOtherSpace->id, null);
            self::fail('an item moved into another space');
        } catch (BadRequestException $refusal) {
            self::assertStringContainsString('another space', $refusal->getMessage());
        }
        foreach ([
            'a folder into itself' => [$folder->id, $folder->id, null],
            'the root' => [(int)$this->mirrorItem(self::SPACE_REPORTS, 'root-a')->id, null, 'Other'],
            'a file as the target' => [$folder->id, $notes->id, null],
            'nothing to change' => [$notes->id, null, null],
        ] as $case => [$itemId, $targetParentItemId, $name]) {
            try {
                $this->externalDriveAdminService->moveItem($itemId, self::OWNER_ACCOUNT_ID, $targetParentItemId, $name);
                self::fail($case . ' was moved');
            } catch (BadRequestException) {
            }
        }
        try {
            $this->externalDriveAdminService->moveItem($notes->id, self::OWNER_ACCOUNT_ID, 999999, null);
            self::fail('an unknown target');
        } catch (NotFoundException) {
        }
        self::assertSame($stepsBefore, FakeAgentConnectionAdapter::$recordedSteps?->count() ?? 0, 'nothing reached the provider');
        self::assertNotNull($this->findProviderItemByName('Notes.txt', 'root-a'));
    }

    public function testTheTrashNeedsItsOwnLevelAndTakesTheItemOutOfTheMirror(): void
    {
        $notes = $this->findListItem($this->listRoot(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID), 'Notes.txt');
        try {
            $this->externalDriveAdminService->trashItem($notes->id, self::MEMBER_ACCOUNT_ID);
            self::fail('the write level trashed');
        } catch (ForbiddenException $refusal) {
            self::assertStringContainsString(AgentConnectionPermission::LEVEL_DELETE_WITH_APPROVAL, $refusal->getMessage());
        }
        self::assertNotNull($this->findProviderItemByName('Notes.txt', 'root-a'));

        $parentItemId = $this->externalDriveAdminService->trashItem($notes->id, self::OWNER_ACCOUNT_ID);
        self::assertSame((int)$this->mirrorItem(self::SPACE_REPORTS, 'root-a')->id, $parentItemId);
        self::assertNull($this->findProviderItemByName('Notes.txt', 'root-a'), 'trashed at the provider');
        self::assertNull($this->externalDriveContentService->findItemByProviderId($this->space(self::SPACE_REPORTS), 'file-notes'));
        self::assertContains('person.drive.trash', $this->agentConnectionActionsService->findRecordedToolNames());
        self::assertNotContains('Notes.txt', $this->namesOf($this->listRoot(self::SPACE_REPORTS, self::OWNER_ACCOUNT_ID)));

        $this->expectException(BadRequestException::class);
        $this->externalDriveAdminService->trashItem((int)$this->mirrorItem(self::SPACE_REPORTS, 'root-a')->id, self::OWNER_ACCOUNT_ID);
    }

    public function testAnUploadPassesTheIntakeAndBecomesAFileAtTheProvider(): void
    {
        $driveBlobId = $this->uploadBytes(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID, 'New.txt', 'fresh bytes');
        $driveBlob = $this->externalDriveAdminService->requireUpload($driveBlobId, self::MEMBER_ACCOUNT_ID);

        $itemDetails = $this->externalDriveAdminService->completeUpload($driveBlob, self::MEMBER_ACCOUNT_ID, null, 'New.txt', null, false, 0.0);

        self::assertNull($itemDetails->isConflict);
        self::assertSame('New.txt', $itemDetails->item->name);
        self::assertSame('/New.txt', $itemDetails->path);
        self::assertSame('fresh bytes', $this->findProviderItemByName('New.txt', 'root-a')['content'] ?? null, 'the provider holds exactly the uploaded bytes');
        self::assertContains('person.drive.upload', $this->agentConnectionActionsService->findRecordedToolNames());
        // the bytes stay as the file's rendition of its new revision: its first preview fetches nothing
        self::assertSame(DriveBlob::STATE_RELEASED, $this->driveBlobsService->blobsById[$driveBlobId]->state);
        self::assertTrue($this->externalDriveContentService->isBlobHeldByRendition($driveBlobId));
        $writtenItem = $this->externalDriveContentService->requireMirrorItem($this->space(self::SPACE_REPORTS), (string)$this->findProviderItemByName('New.txt', 'root-a')['id']);
        self::assertSame($driveBlobId, (int)$this->externalDriveContentService->findRendition($writtenItem, DriveExternalRendition::FORMAT_ORIGINAL)?->driveBlobId);
        self::assertSame([], $this->driveBlobsService->purgedBlobIds);
        self::assertContains('New.txt', $this->namesOf($this->listRoot(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID)));
    }

    public function testBytesTheIntakeBlocksNeverReachTheProviderAndLeaveNoQuota(): void
    {
        $driveBlobId = $this->uploadBytes(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID, 'Invoice.txt', 'x ' . InMemoryExternalDriveBlobsService::MALWARE_MARKER . ' y');
        $driveBlob = $this->externalDriveAdminService->requireUpload($driveBlobId, self::MEMBER_ACCOUNT_ID);
        self::assertGreaterThan(0, $this->driveBlobsService->reservedBytesBySpaceId[self::SPACE_REPORTS]);

        try {
            $this->externalDriveAdminService->completeUpload($driveBlob, self::MEMBER_ACCOUNT_ID, null, 'Invoice.txt', null, false, 0.0);
            self::fail('blocked bytes were uploaded');
        } catch (BadRequestException $refusal) {
            self::assertStringContainsString('blocked', $refusal->getMessage());
            self::assertStringContainsString('malware: Eicar-Test-Signature', $refusal->getMessage(), 'the refusal carries the scan\'s reason');
        }
        self::assertNull($this->findProviderItemByName('Invoice.txt', 'root-a'));
        self::assertSame(0, FakeAgentConnectionAdapter::$recordedSteps?->count() ?? 0);
        self::assertSame([$driveBlobId], $this->driveBlobsService->purgedBlobIds);
        self::assertSame(0, $this->driveBlobsService->reservedBytesBySpaceId[self::SPACE_REPORTS], 'the space\'s quota does not keep the refused bytes');
    }

    public function testAScanThatCannotRunYetIsTriedAgainWithinTheWait(): void
    {
        $driveBlobId = $this->uploadBytes(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID, 'Late.txt', 'late');
        $this->driveBlobsService->scanFailuresBeforeVerdict = 1;
        $itemDetails = $this->externalDriveAdminService->completeUpload($this->externalDriveAdminService->requireUpload($driveBlobId, self::MEMBER_ACCOUNT_ID), self::MEMBER_ACCOUNT_ID, null, 'Late.txt', null, false, 2.0);
        self::assertSame('Late.txt', $itemDetails->item->name);
        self::assertSame(2, $this->driveBlobsService->ingestCount);

        $driveBlobId = $this->uploadBytes(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID, 'Never.txt', 'never scanned');
        $this->driveBlobsService->scanFailuresBeforeVerdict = 5;
        try {
            $this->externalDriveAdminService->completeUpload($this->externalDriveAdminService->requireUpload($driveBlobId, self::MEMBER_ACCOUNT_ID), self::MEMBER_ACCOUNT_ID, null, 'Never.txt', null, false, 0.0);
            self::fail('unscanned bytes were uploaded');
        } catch (BadRequestException $refusal) {
            self::assertStringContainsString('scan failed', $refusal->getMessage());
        }
        self::assertNull($this->findProviderItemByName('Never.txt', 'root-a'));
        self::assertContains($driveBlobId, $this->driveBlobsService->purgedBlobIds);
    }

    public function testAFileOfThatNameIsAConflictUntilThePersonSaysWhatItReplaces(): void
    {
        $notes = $this->findListItem($this->listRoot(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID), 'Notes.txt');
        $driveBlobId = $this->uploadBytes(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID, 'Notes.txt', 'notes v2');
        $driveBlob = $this->externalDriveAdminService->requireUpload($driveBlobId, self::MEMBER_ACCOUNT_ID);

        $conflict = $this->externalDriveAdminService->completeUpload($driveBlob, self::MEMBER_ACCOUNT_ID, null, 'Notes.txt', null, false, 0.0);
        self::assertTrue($conflict->isConflict);
        self::assertSame('a file of this name exists in the folder', $conflict->conflictReason);
        self::assertSame($notes->id, $conflict->item->id, 'the answer shows the file in the way');
        self::assertSame('notes', $this->findProviderItemByName('Notes.txt', 'root-a')['content']);
        self::assertSame(DriveBlob::STATE_UPLOADING, $this->driveBlobsService->blobsById[$driveBlobId]->state, 'the upload stays open for the retry');

        $staleConflict = $this->externalDriveAdminService->completeUpload($driveBlob, self::MEMBER_ACCOUNT_ID, null, 'Notes.txt', 'a-revision-of-yesterday', false, 0.0);
        self::assertTrue($staleConflict->isConflict);
        self::assertSame('the file changed since you opened it', $staleConflict->conflictReason);
        self::assertSame('notes', $this->findProviderItemByName('Notes.txt', 'root-a')['content'], 'a stale revision replaces nothing');
        self::assertSame(0, FakeAgentConnectionAdapter::$recordedSteps?->count() ?? 0);

        $replaced = $this->externalDriveAdminService->completeUpload($driveBlob, self::MEMBER_ACCOUNT_ID, null, 'Notes.txt', $conflict->item->revision, false, 0.0);
        self::assertNull($replaced->isConflict);
        self::assertSame($notes->id, $replaced->item->id);
        self::assertNotSame($conflict->item->revision, $replaced->item->revision, 'the file has a new revision');
        self::assertSame('notes v2', $this->findProviderItemByName('Notes.txt', 'root-a')['content']);
        self::assertContains('person.drive.replaceContent', $this->agentConnectionActionsService->findRecordedToolNames());
        self::assertTrue($this->externalDriveContentService->isBlobHeldByRendition($driveBlobId));
    }

    public function testAFileThatChangedAtTheProviderMeanwhileIsNotReplacedAndTheBytesAreGivenBack(): void
    {
        $notes = $this->findListItem($this->listRoot(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID), 'Notes.txt');
        // someone else saves the file at the provider; the listing of a moment ago still shows the old revision
        $this->worldItemsById['file-notes']['headRevisionId'] = '2';
        $this->worldItemsById['file-notes']['content'] = 'notes of someone else';
        $this->seedWorldItems();
        $driveBlobId = $this->uploadBytes(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID, 'Notes.txt', 'my notes');

        $refusal = null;
        try {
            $this->externalDriveAdminService->completeUpload($this->externalDriveAdminService->requireUpload($driveBlobId, self::MEMBER_ACCOUNT_ID), self::MEMBER_ACCOUNT_ID, null, 'Notes.txt', $notes->revision, false, 0.0);
        } catch (Throwable $throwable) {
            $refusal = $throwable;
        }
        self::assertInstanceOf(AgentConnectionRefusedException::class, $refusal, 'the provider-side revision lock refuses the stale write');
        self::assertSame('notes of someone else', $this->findProviderItemByName('Notes.txt', 'root-a')['content']);
        self::assertSame([$driveBlobId], $this->driveBlobsService->purgedBlobIds, 'bytes the provider did not take leave the space');
        self::assertSame(0, $this->driveBlobsService->reservedBytesBySpaceId[self::SPACE_REPORTS]);
    }

    public function testAFolderOrANativeDocumentOfThatNameIsNeverReplaced(): void
    {
        $this->listRoot(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID);
        foreach (['2026', 'Strategy'] as $takenName) {
            $driveBlobId = $this->uploadBytes(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID, $takenName, 'bytes of ' . $takenName);
            try {
                $this->externalDriveAdminService->completeUpload($this->externalDriveAdminService->requireUpload($driveBlobId, self::MEMBER_ACCOUNT_ID), self::MEMBER_ACCOUNT_ID, null, $takenName, null, true, 0.0);
                self::fail($takenName . ' was replaced');
            } catch (BadRequestException) {
            }
        }
        self::assertSame(0, FakeAgentConnectionAdapter::$recordedSteps?->count() ?? 0);
    }

    public function testAnUploadBelongsToAnExternalSpaceAndToAnAccountThatMayWriteThere(): void
    {
        $driveBlobId = $this->uploadBytes(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID, 'New.txt', 'bytes');
        try {
            $this->externalDriveAdminService->requireUpload($driveBlobId, self::STRANGER_ACCOUNT_ID);
            self::fail('a stranger continued an upload');
        } catch (ForbiddenException) {
        }
        // a blob of one of our own spaces is no upload of this route
        $this->driveSpacesService->addSpace(1, 'Own drive', DriveSpace::DEFAULT_SPACE_KIND);
        $this->driveBlobsService->blobsById[$driveBlobId]->driveSpaceId = 1;
        $this->expectException(NotFoundException::class);
        $this->externalDriveAdminService->requireUpload($driveBlobId, self::OWNER_ACCOUNT_ID);
    }
}
