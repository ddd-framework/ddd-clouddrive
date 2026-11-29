<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\External;

use DDD\Domain\AI\Entities\Connections\AgentConnectionAction;
use DDD\Domain\AI\Entities\Connections\AgentConnectionPermission;
use DDD\Domain\AI\Exceptions\Connections\AgentConnectionRefusedException;
use DDD\Domain\AI\Services\Connections\AgentConnectionOperation;
use DDD\Domain\AI\Services\Connections\AgentConnectionReach;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\Content\DriveContentGrant;
use DDD\Domain\CloudDrive\Entities\Content\DriveContentToken;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalRendition;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Renditions\DriveOfficeRendition;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\MessageHandlers\DriveOfficeRenditionMessage;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveStepContentSourceService;
use DDD\Domain\CloudDrive\Services\DriveContentTokensService;
use DDD\Domain\CloudDrive\Services\DriveImportsService;
use DDD\Domain\Common\Entities\Files\Sources\FileFlowDecision;
use DDD\Domain\Common\Entities\Files\Sources\FileFlowTarget;
use DDD\Domain\Common\Services\Files\FileSourcesService;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\ForbiddenException;
use DDD\Infrastructure\Exceptions\NotFoundException;
use DDD\Presentation\Base\Dtos\ObjectStorageStreamResponseDto;
use DDD\Tests\CloudDrive\Domain\CloudDrive\Fakes\FileImportDriveChangesService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\Fakes\FileImportDriveImportsService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\Fakes\FileImportDriveNodesService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\Fakes\FileImportDriveSpacesService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\Fakes\FileImportDriveVersionsService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\Fakes\FileImportDriveWorkingCopiesService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\Fakes\ScriptedFileFlowPolicyService;
use Symfony\Component\HttpFoundation\Request;

/**
 * The bytes of a connected drive: content URLs with their own token kind (checked again on every fetch: the reach,
 * the released folders, the revision), PDF renditions, the bytes of an upload step, and the copy into one of our own
 * spaces.
 */
class ExternalDriveAdminContentTest extends ExternalDriveAdminTestCase
{
    public function testAContentUrlIsServedByTheBackendAndCheckedAgainOnEveryFetch(): void
    {
        $notes = $this->findListItem($this->listRoot(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID), 'Notes.txt');

        $driveContentGrant = $this->externalDriveAdminService->createContentGrant($notes->id, self::MEMBER_ACCOUNT_ID);
        self::assertSame(DriveContentGrant::PURPOSE_DOWNLOAD, $driveContentGrant->purpose);
        self::assertSame('Notes.txt', $driveContentGrant->fileName);
        self::assertSame(5, $driveContentGrant->sizeBytes);
        self::assertSame($notes->id, $driveContentGrant->driveNodeId);
        self::assertFalse($driveContentGrant->isInline);
        self::assertStringNotContainsString($this->rootDirectory, $driveContentGrant->url, 'no address of the store');
        $contentToken = $this->tokenOf($driveContentGrant);

        // its own token kind: the node route's reader does not take it for a node
        $driveContentTokensService = new DriveContentTokensService();
        self::assertNull($driveContentTokensService->readToken($contentToken));
        $driveExternalContentToken = $driveContentTokensService->readExternalToken($contentToken);
        self::assertSame($notes->id, $driveExternalContentToken?->driveExternalItemId);
        self::assertSame(self::MEMBER_ACCOUNT_ID, $driveExternalContentToken->accountId);
        self::assertSame($notes->revision, $driveExternalContentToken->providerRevision);
        self::assertSame(DriveExternalRendition::FORMAT_ORIGINAL, $driveExternalContentToken->format);
        $nodeToken = new DriveContentToken();
        $nodeToken->driveNodeId = 7;
        $nodeToken->driveFileVersionId = 70;
        $nodeToken->accountId = self::MEMBER_ACCOUNT_ID;
        $nodeToken->expiresAt = time() + 60;
        self::assertNull($driveContentTokensService->readExternalToken($driveContentTokensService->createToken($nodeToken)), 'and a node\'s token is no external one');
        self::assertNull($driveContentTokensService->readExternalToken($contentToken . 'x'), 'a changed token is refused');
        self::assertNull($driveContentTokensService->readExternalToken($contentToken, time() + 100000), 'an expired one too');

        $actionsBeforeTheFetch = count($this->agentConnectionActionsService->recordedActions);
        $streamResponse = $this->driveContentStreamsService->createContentStreamResponse($contentToken, Request::create('/drive/content/' . $contentToken));
        self::assertInstanceOf(ObjectStorageStreamResponseDto::class, $streamResponse);
        self::assertSame([self::MEMBER_ACCOUNT_ID], $this->driveContentStreamsService->enteredAccountIds, 'checked as the account of the token');
        self::assertGreaterThan($actionsBeforeTheFetch, count($this->agentConnectionActionsService->recordedActions), 'the fetch asked the provider through the gate where the item lies now');

        // a second grant of the same revision fetches nothing from the provider again
        $blobCount = count($this->driveBlobsService->blobsById);
        $this->externalDriveAdminService->createContentGrant($notes->id, self::MEMBER_ACCOUNT_ID, DriveContentGrant::PURPOSE_INLINE);
        self::assertCount($blobCount, $this->driveBlobsService->blobsById);
    }

    public function testAContentUrlStopsWorkingWhenTheReleaseIsTakenBack(): void
    {
        $notes = $this->findListItem($this->listRoot(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID), 'Notes.txt');
        $contentToken = $this->tokenOf($this->externalDriveAdminService->createContentGrant($notes->id, self::MEMBER_ACCOUNT_ID));
        $this->driveContentStreamsService->createContentStreamResponse($contentToken, Request::create('/drive/content/' . $contentToken));

        $this->revokeReleases(41);

        try {
            $this->driveContentStreamsService->createContentStreamResponse($contentToken, Request::create('/drive/content/' . $contentToken));
            self::fail('the link outlived the release');
        } catch (ForbiddenException) {
        }
        try {
            $this->externalDriveAdminService->createContentGrant($notes->id, self::MEMBER_ACCOUNT_ID);
            self::fail('a new link was made without a release');
        } catch (ForbiddenException) {
        }
        // the owner's own link is untouched by the releases
        $ownerToken = $this->tokenOf($this->externalDriveAdminService->createContentGrant($notes->id, self::OWNER_ACCOUNT_ID));
        self::assertInstanceOf(ObjectStorageStreamResponseDto::class, $this->driveContentStreamsService->createContentStreamResponse($ownerToken, Request::create('/drive/content/' . $ownerToken)));
    }

    public function testAnItemMovedOutOfTheReleasedFoldersIsNotDeliveredFromTheStoredBytes(): void
    {
        $notes = $this->findListItem($this->listRoot(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID), 'Notes.txt');
        $contentToken = $this->tokenOf($this->externalDriveAdminService->createContentGrant($notes->id, self::MEMBER_ACCOUNT_ID));
        $notesItem = $this->mirrorItem(self::SPACE_REPORTS, 'file-notes');
        self::assertNotNull($this->externalDriveContentService->findRendition($notesItem, DriveExternalRendition::FORMAT_ORIGINAL), 'the bytes are stored');

        // the owner moves the file to a private folder at the provider
        $this->worldItemsById['file-notes']['parents'] = ['outside'];
        $this->seedWorldItems();

        try {
            $this->driveContentStreamsService->createContentStreamResponse($contentToken, Request::create('/drive/content/' . $contentToken));
            self::fail('the stored bytes were delivered');
        } catch (ForbiddenException) {
        }
        try {
            $this->externalDriveAdminService->createContentGrant($notes->id, self::MEMBER_ACCOUNT_ID);
            self::fail('a link to the stored bytes was made');
        } catch (NotFoundException) {
        }
        self::assertNull($this->externalDriveContentService->findItemByProviderId($this->space(self::SPACE_REPORTS), 'file-notes'), 'the item left the mirror');
        try {
            $this->externalDriveAdminService->copyItemToDrive($notes->id, self::MEMBER_ACCOUNT_ID, $this->driveSpacesService->addSpace(1, 'Own drive', DriveSpace::DEFAULT_SPACE_KIND), '/imports');
            self::fail('the stored bytes were copied');
        } catch (NotFoundException) {
        }
    }

    public function testAContentUrlOfAnOlderRevisionIsRefused(): void
    {
        $notes = $this->findListItem($this->listRoot(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID), 'Notes.txt');
        $contentToken = $this->tokenOf($this->externalDriveAdminService->createContentGrant($notes->id, self::MEMBER_ACCOUNT_ID));
        $this->worldItemsById['file-notes']['headRevisionId'] = '2';
        $this->worldItemsById['file-notes']['content'] = 'notes v2';
        $this->seedWorldItems();

        try {
            $this->driveContentStreamsService->createContentStreamResponse($contentToken, Request::create('/drive/content/' . $contentToken));
            self::fail('an older revision was delivered');
        } catch (ForbiddenException $refusal) {
            self::assertStringContainsString('changed', $refusal->getMessage());
        }
        $newGrant = $this->externalDriveAdminService->createContentGrant($notes->id, self::MEMBER_ACCOUNT_ID);
        self::assertSame(8, $newGrant->sizeBytes, 'a new link serves the new revision');
    }

    public function testANativeDocumentDownloadsAsTheProvidersPdfAndAFolderHasNoContent(): void
    {
        $rootItems = $this->listRoot(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID);
        $driveContentGrant = $this->externalDriveAdminService->createContentGrant($this->findListItem($rootItems, 'Strategy')->id, self::MEMBER_ACCOUNT_ID);
        self::assertSame('Strategy.pdf', $driveContentGrant->fileName);
        self::assertSame('application/pdf', $driveContentGrant->contentType);
        self::assertSame(DriveExternalRendition::FORMAT_PDF, (new DriveContentTokensService())->readExternalToken($this->tokenOf($driveContentGrant))?->format);

        $driveOfficeRendition = $this->externalDriveAdminService->requestRendition($this->findListItem($rootItems, 'Strategy')->id, self::MEMBER_ACCOUNT_ID);
        self::assertSame(DriveOfficeRendition::STATE_READY, $driveOfficeRendition->state, 'the provider\'s export needs no worker');
        self::assertSame(DriveContentGrant::PURPOSE_RENDITION, $driveOfficeRendition->grant?->purpose);
        self::assertSame('Strategy.pdf', $driveOfficeRendition->grant->fileName);
        self::assertSame([], $this->driveOfficeRenditionsService->dispatchedBlobConversions);

        try {
            $this->externalDriveAdminService->requestRendition($this->findListItem($rootItems, 'Notes.txt')->id, self::MEMBER_ACCOUNT_ID);
            self::fail('a text file has no PDF rendition');
        } catch (BadRequestException) {
        }
        try {
            $this->externalDriveAdminService->createContentGrant($this->findListItem($rootItems, 'Notes.txt')->id, self::MEMBER_ACCOUNT_ID, DriveContentGrant::PURPOSE_THUMBNAIL);
            self::fail('only DOWNLOAD and INLINE are granted');
        } catch (BadRequestException) {
        }
        $this->expectException(BadRequestException::class);
        $this->externalDriveAdminService->createContentGrant($this->findListItem($rootItems, '2026')->id, self::MEMBER_ACCOUNT_ID);
    }

    public function testAnOfficeFileIsConvertedByTheWorkerFromItsStoredBytes(): void
    {
        $budget = $this->findListItem($this->listRoot(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID), 'Budget.docx');

        $pendingRendition = $this->externalDriveAdminService->requestRendition($budget->id, self::MEMBER_ACCOUNT_ID);
        self::assertSame(DriveOfficeRendition::STATE_PENDING, $pendingRendition->state);
        self::assertNull($pendingRendition->grant);
        $budgetItem = $this->mirrorItem(self::SPACE_REPORTS, 'file-budget');
        $driveBlobId = (int)$this->externalDriveContentService->findRendition($budgetItem, DriveExternalRendition::FORMAT_ORIGINAL)?->driveBlobId;
        self::assertSame([$driveBlobId . ' Budget.docx'], $this->driveOfficeRenditionsService->dispatchedBlobConversions);
        self::assertSame(DriveOfficeRendition::STATE_PENDING, $this->externalDriveAdminService->requestRendition($budget->id, self::MEMBER_ACCOUNT_ID)->state);
        self::assertCount(1, $this->driveOfficeRenditionsService->dispatchedBlobConversions, 'one conversion per content');

        // the message of the conversion names the blob, no version
        $message = DriveOfficeRenditionMessage::forBlob($driveBlobId, 'Budget.docx');
        self::assertNull($message->driveFileVersionId);
        self::assertSame($driveBlobId, $message->driveBlobId);
        // the worker
        $renderedRendition = $this->driveOfficeRenditionsService->renderRenditionOfBlob($this->driveBlobsService->blobsById[$driveBlobId], 'Budget.docx');
        self::assertSame(DriveOfficeRendition::STATE_READY, $renderedRendition->state);
        self::assertSame(1, $this->driveOfficeRenditionsService->conversionCount);

        $readyRendition = $this->externalDriveAdminService->requestRendition($budget->id, self::MEMBER_ACCOUNT_ID);
        self::assertSame(DriveOfficeRendition::STATE_READY, $readyRendition->state);
        self::assertSame('Budget.pdf', $readyRendition->grant?->fileName);
        self::assertSame('application/pdf', $readyRendition->grant->contentType);
        self::assertTrue($readyRendition->grant->isInline);
        $contentToken = $this->tokenOf($readyRendition->grant);
        self::assertTrue((new DriveContentTokensService())->readExternalToken($contentToken)?->isOfficeRendition);
        self::assertInstanceOf(ObjectStorageStreamResponseDto::class, $this->driveContentStreamsService->createContentStreamResponse($contentToken, Request::create('/drive/content/' . $contentToken)));

        $this->revokeReleases(41);
        $this->expectException(ForbiddenException::class);
        $this->driveContentStreamsService->createContentStreamResponse($contentToken, Request::create('/drive/content/' . $contentToken));
    }

    public function testTheBytesOfAnUploadStepAreOnlyAReleasedBlobOfASpaceOfTheStepsConnection(): void
    {
        $stepContentSource = new ExternalDriveStepContentSourceService();
        self::assertTrue($stepContentSource->supportsStepContentReference('driveBlob/12'));
        foreach (['driveBlob/', 'driveBlob/0', 'driveBlob/12/x', 'drive/12', 'media/12'] as $otherReference) {
            self::assertFalse($stepContentSource->supportsStepContentReference($otherReference), $otherReference);
        }
        $operationOfTeamConnection = AgentConnectionOperation::createForPerson($this->agentConnectionsService->connectionsById[41], AgentConnectionPermission::CAPABILITY_FILES, AgentConnectionAction::OPERATION_CREATE, 'drive.upload', self::MEMBER_ACCOUNT_ID, AgentConnectionReach::ofPerson('root-a'));
        $operationOfOtherConnection = AgentConnectionOperation::createForPerson($this->agentConnectionsService->connectionsById[42], AgentConnectionPermission::CAPABILITY_FILES, AgentConnectionAction::OPERATION_CREATE, 'drive.upload', self::MARKETING_OWNER_ACCOUNT_ID, AgentConnectionReach::ofPerson('shared-1'));
        $driveBlobId = $this->uploadBytes(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID, 'New.txt', 'bytes of the upload');
        $contentReference = 'driveBlob/' . $driveBlobId;

        $this->assertStepContentRefused($stepContentSource, $contentReference, $operationOfTeamConnection, 'bytes that did not pass the intake');
        $driveBlob = $this->driveBlobsService->blobsById[$driveBlobId];
        $driveBlob->state = DriveBlob::STATE_BLOCKED;
        $this->assertStepContentRefused($stepContentSource, $contentReference, $operationOfTeamConnection, 'blocked bytes');
        $driveBlob->state = DriveBlob::STATE_RELEASED;
        $this->assertStepContentRefused($stepContentSource, $contentReference, $operationOfOtherConnection, 'a blob of another connection\'s space');
        $this->assertStepContentRefused($stepContentSource, 'driveBlob/424242', $operationOfTeamConnection, 'an unknown blob');

        $stepContent = $stepContentSource->openStepContent($contentReference, $operationOfTeamConnection);
        self::assertSame(19, $stepContent->sizeBytes);
        self::assertSame('text/plain', $stepContent->contentType);
        self::assertSame('bytes of the upload', $stepContent->stream->getContents());

        // a released blob of one of our own spaces is never the content of a step towards a provider
        $this->driveSpacesService->addSpace(1, 'Own drive', DriveSpace::DEFAULT_SPACE_KIND);
        $driveBlob->driveSpaceId = 1;
        $this->assertStepContentRefused($stepContentSource, $contentReference, $operationOfTeamConnection, 'a blob of our own drive');
    }

    public function testAFileIsCopiedIntoOurOwnDriveByTheDrivesImportWithItsOrigin(): void
    {
        $flowPolicy = new ScriptedFileFlowPolicyService();
        $nodes = new FileImportDriveNodesService();
        $ownSpaces = new FileImportDriveSpacesService();
        $versions = new FileImportDriveVersionsService($nodes);
        $changes = new FileImportDriveChangesService();
        // no file source is registered: the import never resolves the reference of an external file
        $fileSourcesService = new FileSourcesService();
        $fileSourcesService->setFileSources([]);
        $driveImportsService = new FileImportDriveImportsService($fileSourcesService, $flowPolicy, $nodes, $ownSpaces, $versions, $changes, new FileImportDriveWorkingCopiesService());
        $this->replaceContainerInstance(DriveImportsService::class, $driveImportsService);
        $ownDriveSpace = $ownSpaces->addSpace(1, 'Own drive');
        $readOnlySpace = $ownSpaces->addSpace(2, 'Library', DriveSpace::AUDIENCE_INTERNAL, false);
        $notes = $this->findListItem($this->listRoot(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID), 'Notes.txt');

        $driveImportResult = $this->externalDriveAdminService->copyItemToDrive($notes->id, self::MEMBER_ACCOUNT_ID, $ownDriveSpace, '/imports/google');

        self::assertSame([], $driveImportResult->refusedLines);
        $driveImportedFile = $driveImportResult->importedFiles->first();
        self::assertSame('imports/google/Notes.txt', $driveImportedFile->path);
        self::assertSame('notes', $driveImportsService->storedBytesByFileName['Notes.txt']);
        $driveFileWrite = $versions->driveFileWritesByName['Notes.txt'];
        self::assertSame(DriveNode::ORIGIN_IMPORT, $driveFileWrite->origin);
        self::assertSame('imported from external drive "Team drive · Reports" (connection "Team drive"), file "Notes.txt" (external/' . $notes->id . ')', $driveFileWrite->comment, 'the origin names the connection and the item');
        self::assertTrue($driveFileWrite->isContentUntrusted);
        self::assertCount(1, $changes->recordedHostEvents);
        $fileFlowTarget = $flowPolicy->askedTargets[0];
        self::assertSame(FileFlowTarget::KIND_STORE, $fileFlowTarget->kind);
        self::assertSame('drive', $fileFlowTarget->storeName);
        self::assertSame('imports/google', $fileFlowTarget->folderPath);

        // the flow rule decides as for every import: a copy it wants the owner's yes for waits for it
        $consentDecision = FileFlowDecision::allow();
        $consentDecision->requiresOwnerConsent = true;
        $flowPolicy->fileFlowDecision = $consentDecision;
        $budget = $this->findListItem($this->listRoot(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID), 'Budget.docx');
        $waitingResult = $this->externalDriveAdminService->copyItemToDrive($budget->id, self::MEMBER_ACCOUNT_ID, $ownDriveSpace, '/imports');
        self::assertTrue($waitingResult->needsOwnerConsent);
        self::assertFalse($waitingResult->hasImportedFiles());
        self::assertArrayNotHasKey('Budget.docx', $driveImportsService->storedBytesByFileName);
        $consentedResult = $this->externalDriveAdminService->copyItemToDrive($budget->id, self::MEMBER_ACCOUNT_ID, $ownDriveSpace, '/imports', true);
        self::assertTrue($consentedResult->hasImportedFiles());
        $refusingDecision = FileFlowDecision::refuse('files of a connected drive stay out of this space');
        $flowPolicy->fileFlowDecision = $refusingDecision;
        self::assertSame(['external/' . $notes->id . ': files of a connected drive stay out of this space'], array_values($this->externalDriveAdminService->copyItemToDrive($notes->id, self::MEMBER_ACCOUNT_ID, $ownDriveSpace, '/other')->refusedLines));
        $flowPolicy->fileFlowDecision = null;

        // the caller's own rights decide the target, the connection decides the source
        $storedFileCount = count($driveImportsService->storedBytesByFileName);
        try {
            $this->externalDriveAdminService->copyItemToDrive($notes->id, self::MEMBER_ACCOUNT_ID, $readOnlySpace, '/imports');
            self::fail('a copy into a space the caller may not write');
        } catch (ForbiddenException) {
        }
        try {
            $this->externalDriveAdminService->copyItemToDrive($notes->id, self::STRANGER_ACCOUNT_ID, $ownDriveSpace, '/imports');
            self::fail('a stranger copied a file of the connected drive');
        } catch (ForbiddenException) {
        }
        try {
            $this->externalDriveAdminService->copyItemToDrive($this->findListItem($this->listRoot(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID), '2026')->id, self::MEMBER_ACCOUNT_ID, $ownDriveSpace, '/imports');
            self::fail('a folder was copied');
        } catch (BadRequestException) {
        }
        self::assertCount($storedFileCount, $driveImportsService->storedBytesByFileName);
    }

    protected function tokenOf(DriveContentGrant $driveContentGrant): string
    {
        return substr($driveContentGrant->url, (int)strrpos($driveContentGrant->url, '/') + 1);
    }

    protected function assertStepContentRefused(ExternalDriveStepContentSourceService $stepContentSource, string $contentReference, AgentConnectionOperation $agentConnectionOperation, string $case): void
    {
        try {
            $stepContentSource->openStepContent($contentReference, $agentConnectionOperation);
            self::fail($case . ' became the content of a step');
        } catch (AgentConnectionRefusedException) {
            $this->addToAssertionCount(1);
        }
    }
}
