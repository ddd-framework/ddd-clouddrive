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
use DDD\Domain\CloudDrive\Entities\External\DriveExternalContentDelivery;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalRendition;
use DDD\Domain\CloudDrive\Entities\Renditions\DriveOfficeRendition;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveStepContentSourceService;
use DDD\Domain\CloudDrive\Services\DriveContentTokensService;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveContentService;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\ForbiddenException;
use DDD\Infrastructure\Exceptions\NotFoundException;
use DDD\Infrastructure\Libs\Config;

/**
 * The bytes of a connected drive: content URLs with their own token kind (checked again on every fetch: the reach,
 * the released folders, the revision) resolved to a fresh K13 delivery of the service, PDF renditions (K14), the bytes
 * of an upload step. Every view goes through our malware scan here (the setting
 * `connectedDriveViewing.skipMalwareScan` off, as a host that switches it off): the stored bytes are the scanned
 * formats; views without the scan are {@see ExternalDriveAdminViewWithoutScanTest}.
 */
class ExternalDriveAdminContentTest extends ExternalDriveAdminTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Config::overrideSettingForTest(ExternalDriveContentService::SETTING_SKIP_MALWARE_SCAN_FOR_VIEWING, false);
    }

    protected function tearDown(): void
    {
        Config::resetSettingOverridesForTest();
        parent::tearDown();
    }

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
        $delivery = $this->fetch($contentToken);
        self::assertInstanceOf(DriveExternalContentDelivery::class, $delivery);
        $notesItem = $this->mirrorItem(self::SPACE_REPORTS, 'file-notes');
        self::assertSame((int)$this->externalDriveContentService->findRendition($notesItem, DriveExternalRendition::FORMAT_ORIGINAL)?->driveBlobId, $delivery->driveBlobId, 'the blob the content route asks K13 for');
        self::assertFalse($delivery->isOfficeRendition);
        self::assertSame('', $delivery->deliveryUrl, 'the content route asks K13 itself');
        self::assertSame([], $this->driveService->deliveryRequests);
        self::assertSame('Notes.txt', $delivery->fileName);
        self::assertGreaterThan($actionsBeforeTheFetch, count($this->agentConnectionActionsService->recordedActions), 'the fetch asked the provider through the gate where the item lies now');

        // a second grant of the same revision fetches nothing from the provider again
        $blobCount = count($this->driveService->blobsById);
        $this->externalDriveAdminService->createContentGrant($notes->id, self::MEMBER_ACCOUNT_ID, DriveContentGrant::PURPOSE_INLINE);
        self::assertCount($blobCount, $this->driveService->blobsById);
    }

    public function testAContentUrlStopsWorkingWhenTheReleaseIsTakenBack(): void
    {
        $notes = $this->findListItem($this->listRoot(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID), 'Notes.txt');
        $contentToken = $this->tokenOf($this->externalDriveAdminService->createContentGrant($notes->id, self::MEMBER_ACCOUNT_ID));
        $this->fetch($contentToken);

        $this->revokeReleases(41);

        try {
            $this->fetch($contentToken);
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
        self::assertInstanceOf(DriveExternalContentDelivery::class, $this->fetch($ownerToken));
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
            $this->fetch($contentToken);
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
            $this->externalDriveAdminService->copyItemToDrive($notes->id, self::MEMBER_ACCOUNT_ID, $this->driveService->addSpace(1, 'Own drive', DriveSpace::DEFAULT_SPACE_KIND), '/imports');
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
            $this->fetch($contentToken);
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
        self::assertSame([], $this->driveService->renditionRequests, 'the provider\'s export needs no K14');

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

    public function testAnOfficeFileIsConvertedByTheDriveServiceFromItsStoredBytes(): void
    {
        $budget = $this->findListItem($this->listRoot(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID), 'Budget.docx');
        self::assertTrue($budget->hasPdfRendition, 'offered by the service\'s settings');

        $this->driveService->isRenditionReady = false;
        $pendingRendition = $this->externalDriveAdminService->requestRendition($budget->id, self::MEMBER_ACCOUNT_ID);
        self::assertSame(DriveOfficeRendition::STATE_PENDING, $pendingRendition->state);
        self::assertNull($pendingRendition->grant);
        $budgetItem = $this->mirrorItem(self::SPACE_REPORTS, 'file-budget');
        $driveBlobId = (int)$this->externalDriveContentService->findRendition($budgetItem, DriveExternalRendition::FORMAT_ORIGINAL)?->driveBlobId;
        self::assertSame([$driveBlobId . ' Budget.docx'], $this->driveService->renditionRequests, 'K14 on the stored blob');

        $this->driveService->isRenditionReady = true;
        $readyRendition = $this->externalDriveAdminService->requestRendition($budget->id, self::MEMBER_ACCOUNT_ID);
        self::assertSame(DriveOfficeRendition::STATE_READY, $readyRendition->state);
        self::assertSame('Budget.pdf', $readyRendition->grant?->fileName);
        self::assertSame('application/pdf', $readyRendition->grant->contentType);
        self::assertTrue($readyRendition->grant->isInline);
        self::assertStringNotContainsString('/drive-content/', $readyRendition->grant->url, 'the service\'s path never reaches a browser');
        $contentToken = $this->tokenOf($readyRendition->grant);
        self::assertTrue((new DriveContentTokensService())->readExternalToken($contentToken)?->isOfficeRendition);
        $delivery = $this->fetch($contentToken);
        self::assertSame($driveBlobId, $delivery->driveBlobId);
        self::assertTrue($delivery->isOfficeRendition, 'K13 with isOfficeRendition');
        self::assertSame('Budget.pdf', $delivery->fileName);
        self::assertSame(DriveContentGrant::PURPOSE_RENDITION, $delivery->purpose);

        $this->revokeReleases(41);
        $this->expectException(ForbiddenException::class);
        $this->fetch($contentToken);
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
        $driveBlob = $this->driveService->blobsById[$driveBlobId];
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
        $this->driveService->addSpace(1, 'Own drive', DriveSpace::DEFAULT_SPACE_KIND);
        $driveBlob->driveSpaceId = 1;
        $this->assertStepContentRefused($stepContentSource, $contentReference, $operationOfTeamConnection, 'a blob of our own drive');
    }

    /** What the host's content route does with a token: read it, then resolve the blob facts (it asks K13 itself) */
    protected function fetch(string $contentToken): DriveExternalContentDelivery
    {
        $driveExternalContentToken = (new DriveContentTokensService())->readExternalToken($contentToken);
        self::assertNotNull($driveExternalContentToken);
        $delivery = $this->externalDriveAdminService->resolveContentDelivery($driveExternalContentToken);
        self::assertInstanceOf(DriveExternalContentDelivery::class, $delivery);
        return $delivery;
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
