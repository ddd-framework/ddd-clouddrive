<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\External;

use DDD\Domain\AI\Entities\Connections\Adapters\AgentConnectionDriveItem;
use DDD\Domain\AI\Entities\Connections\AgentConnection;
use DDD\Domain\AI\Entities\Connections\AgentConnectionDriveRoot;
use DDD\Domain\AI\Entities\Connections\AgentConnectionPermission;
use DDD\Domain\AI\Services\Connections\Adapters\Fake\FakeAgentConnectionAdapter;
use DDD\Domain\AI\Services\Connections\AgentConnectionsService;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalSpaceFacts;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalSpaceListItem;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalSpaceListItems;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveFileFamily;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\ForbiddenException;
use DDD\Infrastructure\Exceptions\NotFoundException;

/**
 * What a person sees of connected drives in the file manager: the spaces its connection reach holds with their
 * facts, folders, the known folder tree, one item with its path and the search inside one root. Who sees what is the
 * connection's answer alone (owner, or the release that holds the root).
 */
class ExternalDriveAdminReadsTest extends ExternalDriveAdminTestCase
{
    public function testTheOwnerSeesEveryRootOfItsConnectionWithTheFacts(): void
    {
        $spaceListItems = $this->externalDriveAdminService->findSpaceListItemsOfAccount(self::OWNER_ACCOUNT_ID);

        self::assertSame([self::SPACE_REPORTS, self::SPACE_TEAM_B, self::SPACE_TEAM_C], $this->spaceIdsOf($spaceListItems));
        $reportsSpace = $this->findSpaceListItem($spaceListItems, self::SPACE_REPORTS);
        self::assertSame('Team drive · Reports', $reportsSpace->displayName);
        self::assertSame(DriveExternalSpaceListItem::DISPLAY_GROUP, $reportsSpace->displayGroup);
        self::assertSame(DriveExternalSpaceListItem::GROUP_LABEL, $reportsSpace->groupLabel);
        self::assertSame(DriveSpace::EXTERNAL_SPACE_KIND, $reportsSpace->spaceKind);
        self::assertSame((int)$this->mirrorItem(self::SPACE_REPORTS, 'root-a')->id, $reportsSpace->rootNodeId);
        self::assertTrue($reportsSpace->canWrite);
        self::assertFalse($reportsSpace->canManage);

        $facts = $reportsSpace->external;
        self::assertSame(AgentConnection::PROVIDER_FAKE, $facts->provider);
        self::assertSame(41, $facts->agentConnectionId);
        self::assertSame('Team drive', $facts->connectionName);
        self::assertSame('anna@example.com', $facts->accountLabel);
        self::assertSame(7001, $facts->driveRootId);
        self::assertSame('root-a', $facts->rootItemId);
        self::assertSame('Reports', $facts->rootName);
        self::assertSame(DriveExternalSpaceFacts::ROOT_KIND_FOLDER, $facts->rootKind);
        self::assertSame(AgentConnectionPermission::LEVEL_DELETE_WITH_APPROVAL, $facts->level);
        self::assertTrue($facts->canWrite);
        self::assertTrue($facts->canTrash);
        self::assertSame(AgentConnection::STATUS_CONNECTED, $facts->status);
        self::assertSame('https://drive.example/root-a', $facts->webViewLink);
        self::assertSame(AgentConnectionsService::VISIBILITY_AGENT_SPACE, $facts->visibility);
        self::assertSame('Anna Owner', $facts->ownerLabel);
        // the owner sees where the released folder lies in its own drive
        self::assertSame('My Drive/Clients/Reports', $facts->rootPath);
        // a root without an active root row (the connection's own boundary) names no row
        self::assertNull($this->findSpaceListItem($spaceListItems, self::SPACE_TEAM_C)->external->driveRootId);
    }

    public function testThePathAboveARootIsReadOnceAndKept(): void
    {
        $this->externalDriveAdminService->findSpaceListItemsOfAccount(self::OWNER_ACCOUNT_ID);
        $readsAfterTheFirstListing = $this->externalDriveAdminService->rootPathProviderReads;
        self::assertSame(3, $readsAfterTheFirstListing, 'one read per folder root');
        self::assertContains('person.drive.readRootPath', $this->agentConnectionActionsService->findRecordedToolNames(), 'the read ran through the gate');
        $this->externalDriveAdminService->findSpaceListItemsOfAccount(self::OWNER_ACCOUNT_ID);
        self::assertSame($readsAfterTheFirstListing, $this->externalDriveAdminService->rootPathProviderReads);
    }

    public function testAMemberSeesTheRootsOfBothReleasesEachWithItsOwnLevelAndNoPathAboveTheRoot(): void
    {
        $spaceListItems = $this->externalDriveAdminService->findSpaceListItemsOfAccount(self::MEMBER_ACCOUNT_ID);

        self::assertSame([self::SPACE_REPORTS, self::SPACE_TEAM_B], $this->spaceIdsOf($spaceListItems), 'two releases with different roots: both listed, the unreleased root not');
        $reportsFacts = $this->findSpaceListItem($spaceListItems, self::SPACE_REPORTS)->external;
        self::assertSame(AgentConnectionPermission::LEVEL_WRITE_WITH_APPROVAL, $reportsFacts->level);
        self::assertTrue($reportsFacts->canWrite);
        self::assertFalse($reportsFacts->canTrash);
        $teamBFacts = $this->findSpaceListItem($spaceListItems, self::SPACE_TEAM_B)->external;
        self::assertSame(AgentConnectionPermission::LEVEL_READ, $teamBFacts->level, 'the write level of the other release never reaches this root');
        self::assertFalse($teamBFacts->canWrite);
        self::assertFalse($this->findSpaceListItem($spaceListItems, self::SPACE_TEAM_B)->canWrite);
        // the folders above a released folder are the owner's: a member never gets their names
        self::assertNull($reportsFacts->rootPath);
        self::assertNull($teamBFacts->rootPath);
        self::assertSame(0, $this->externalDriveAdminService->rootPathProviderReads);
        self::assertStringNotContainsString('Clients', json_encode($reportsFacts->toObject(), JSON_THROW_ON_ERROR));
    }

    public function testAStrangerSeesNothingAndASharedDriveOfAnotherOwnerStaysWithItsOwner(): void
    {
        self::assertSame(0, $this->externalDriveAdminService->findSpaceListItemsOfAccount(self::STRANGER_ACCOUNT_ID)->count());

        $spaceListItems = $this->externalDriveAdminService->findSpaceListItemsOfAccount(self::MARKETING_OWNER_ACCOUNT_ID);
        self::assertSame([self::SPACE_MARKETING], $this->spaceIdsOf($spaceListItems));
        $facts = $spaceListItems->first()->external;
        self::assertSame(DriveExternalSpaceFacts::ROOT_KIND_SHARED_DRIVE, $facts->rootKind);
        self::assertSame(AgentConnectionsService::VISIBILITY_OWNER_ONLY, $facts->visibility);
        self::assertNull($facts->rootPath, 'a shared drive has no path above it');
    }

    public function testAManagerOfSystemConnectionsSeesThePathAboveARootOfASystemConnection(): void
    {
        $teamConnection = $this->agentConnectionsService->connectionsById[41];
        $teamConnection->ownership = AgentConnection::OWNERSHIP_AGENT_OWNED;
        $teamConnection->accountId = null;

        $facts = $this->externalDriveAdminService->requireSpaceListItem(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID)->external;
        self::assertNull($facts->rootPath);
        self::assertNull($facts->ownerLabel);
        $factsOfManager = $this->externalDriveAdminService->requireSpaceListItem(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID, true)->external;
        self::assertSame('My Drive/Clients/Reports', $factsOfManager->rootPath);
    }

    public function testOneSpaceIsAnsweredOnlyToAnAccountThatReachesIt(): void
    {
        self::assertSame(self::SPACE_TEAM_B, $this->externalDriveAdminService->requireSpaceListItem(self::SPACE_TEAM_B, self::MEMBER_ACCOUNT_ID)->id);
        try {
            $this->externalDriveAdminService->requireSpaceListItem(self::SPACE_TEAM_C, self::MEMBER_ACCOUNT_ID);
            self::fail('a root no release of the account holds');
        } catch (ForbiddenException) {
        }
        // a space of our own drive is no external space
        $this->driveSpacesService->addSpace(1, 'Own drive', DriveSpace::DEFAULT_SPACE_KIND);
        $this->expectException(NotFoundException::class);
        $this->externalDriveAdminService->requireSpaceListItem(1, self::OWNER_ACCOUNT_ID);
    }

    public function testARevokedRootRowIsNotNamedAndAPausedConnectionIsListedWithItsStatus(): void
    {
        $this->agentConnectionDriveReleasesService->rootsByItemId['root-a']->status = AgentConnectionDriveRoot::STATUS_REVOKED;
        $this->agentConnectionsService->connectionsById[41]->status = AgentConnection::STATUS_PAUSED;

        $facts = $this->findSpaceListItem($this->externalDriveAdminService->findSpaceListItemsOfAccount(self::OWNER_ACCOUNT_ID), self::SPACE_REPORTS)->external;
        self::assertNull($facts->driveRootId, 'only an ACTIVE root row is named');
        self::assertSame(AgentConnection::STATUS_PAUSED, $facts->status);
        self::assertFalse($facts->canWrite);
        self::assertFalse($facts->canTrash);
        self::assertNull($facts->rootPath);
        self::assertSame([], $this->agentConnectionActionsService->recordedActions, 'a connection that is not usable is never asked');

        $this->expectException(ForbiddenException::class);
        $this->listRoot(self::SPACE_REPORTS, self::OWNER_ACCOUNT_ID);
    }

    public function testTheIdentityLineTellsTwoConnectionsOntoTheSameSharedDriveApart(): void
    {
        $ownFacts = new DriveExternalSpaceFacts();
        $ownFacts->provider = 'GOOGLE';
        $ownFacts->connectionName = 'Team Marketing';
        $ownFacts->accountLabel = 'anna@example.com';
        $ownFacts->rootName = 'Marketing';
        $ownFacts->rootKind = DriveExternalSpaceFacts::ROOT_KIND_SHARED_DRIVE;
        $ownFacts->visibility = AgentConnectionsService::VISIBILITY_AGENT_SPACE;
        $ownFacts->level = AgentConnectionPermission::LEVEL_WRITE_WITH_APPROVAL;
        $ownFacts->canWrite = true;
        $ownFacts->status = AgentConnection::STATUS_CONNECTED;
        self::assertSame(
            'Google Drive · connection "Team Marketing" · account anna@example.com · Shared Drive "Marketing" · seen by everyone working in the space · write: with a yes, directly at Google',
            $ownFacts->buildIdentityLine()
        );

        $otherFacts = new DriveExternalSpaceFacts();
        $otherFacts->provider = 'GOOGLE';
        $otherFacts->connectionName = 'Ben private';
        $otherFacts->accountLabel = 'ben@example.com';
        $otherFacts->rootName = 'Marketing';
        $otherFacts->rootKind = DriveExternalSpaceFacts::ROOT_KIND_SHARED_DRIVE;
        $otherFacts->visibility = AgentConnectionsService::VISIBILITY_OWNER_ONLY;
        $otherFacts->level = AgentConnectionPermission::LEVEL_READ;
        $otherFacts->status = AgentConnection::STATUS_CONNECTED;
        self::assertSame(
            'Google Drive · connection "Ben private" · account ben@example.com · Shared Drive "Marketing" · seen only by its owner · write: read-only',
            $otherFacts->buildIdentityLine()
        );
        self::assertNotSame($ownFacts->buildIdentityLine(), $otherFacts->buildIdentityLine());

        // a folder root never shows the folders above it, whoever asks
        $folderFacts = new DriveExternalSpaceFacts();
        $folderFacts->provider = 'GOOGLE';
        $folderFacts->connectionName = 'Team drive';
        $folderFacts->rootName = 'Reports';
        $folderFacts->rootPath = 'My Drive/Clients/Reports';
        $folderFacts->visibility = AgentConnectionsService::VISIBILITY_OWNER_ONLY;
        $folderFacts->level = AgentConnectionPermission::LEVEL_DELETE_WITH_APPROVAL;
        $folderFacts->canWrite = true;
        $folderFacts->canTrash = true;
        $folderFacts->status = AgentConnection::STATUS_EXPIRED;
        self::assertSame(
            'Google Drive · connection "Team drive" · folder "Reports" · seen only by its owner · write: with a yes (trash too), directly at Google · connection expired',
            $folderFacts->buildIdentityLine()
        );
    }

    public function testAFolderListsFoldersFirstThenByNameInPagesInTheShapeOfANodeList(): void
    {
        $items = $this->listRoot(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID);

        self::assertSame(['2026', 'Budget.docx', 'Notes.txt', 'Strategy'], $this->namesOf($items));
        $rootItemId = (int)$this->mirrorItem(self::SPACE_REPORTS, 'root-a')->id;
        $folder = $this->findListItem($items, '2026');
        self::assertSame(DriveNode::NODE_TYPE_FOLDER, $folder->nodeType);
        self::assertSame($rootItemId, $folder->parentNodeId);
        self::assertSame(AgentConnectionDriveItem::KIND_FOLDER, $folder->externalKind);
        self::assertNull($folder->family);
        self::assertTrue($folder->canEdit, 'the member writes below this root');
        self::assertFalse($folder->canTrash, 'its level does not reach the trash');

        $notes = $this->findListItem($items, 'Notes.txt');
        self::assertSame(DriveNode::NODE_TYPE_FILE, $notes->nodeType);
        self::assertSame(self::SPACE_REPORTS, $notes->driveSpaceId);
        self::assertSame('txt', $notes->extension);
        self::assertSame(DriveFileFamily::FAMILY_TEXT, $notes->family);
        self::assertSame('text/plain', $notes->contentType);
        self::assertSame((string)$this->mirrorItem(self::SPACE_REPORTS, 'file-notes')->providerRevision, $notes->revision);
        self::assertTrue($notes->isContentUntrusted);
        self::assertFalse($notes->hasPdfRendition);

        self::assertTrue($this->findListItem($items, 'Budget.docx')->hasPdfRendition, 'an Office file is converted');
        $nativeDocument = $this->findListItem($items, 'Strategy');
        self::assertSame(AgentConnectionDriveItem::KIND_GOOGLE_DOC, $nativeDocument->externalKind);
        self::assertSame(DriveFileFamily::FAMILY_DOCUMENT, $nativeDocument->family);
        self::assertSame('', $nativeDocument->extension);
        self::assertNull($nativeDocument->sizeBytes);
        self::assertTrue($nativeDocument->hasPdfRendition, 'a native document is exported by the provider');

        $firstPage = $this->externalDriveAdminService->listChildren($this->space(self::SPACE_REPORTS), self::MEMBER_ACCOUNT_ID, null, null, 3);
        self::assertSame(['2026', 'Budget.docx', 'Notes.txt'], $this->namesOf($firstPage->items));
        self::assertSame('3', $firstPage->nextCursor);
        $secondPage = $this->externalDriveAdminService->listChildren($this->space(self::SPACE_REPORTS), self::MEMBER_ACCOUNT_ID, null, $firstPage->nextCursor, 3);
        self::assertSame(['Strategy'], $this->namesOf($secondPage->items));
        self::assertNull($secondPage->nextCursor);

        $subFolderItems = $this->externalDriveAdminService->listChildren($this->space(self::SPACE_REPORTS), self::MEMBER_ACCOUNT_ID, $folder->id)->items;
        self::assertSame(['Plan.txt'], $this->namesOf($subFolderItems));
        self::assertSame($folder->id, $subFolderItems->first()->parentNodeId);
    }

    public function testAFolderIsListedAtTheProviderAgainOnlyWhenTheListingIsOld(): void
    {
        $this->listRoot(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID);
        $this->worldItemsById['file-new'] = ['id' => 'file-new', 'name' => 'Appendix.txt', 'mimeType' => 'text/plain', 'parents' => ['root-a'], 'headRevisionId' => '1', 'content' => 'x'];
        $this->seedWorldItems();

        self::assertNotContains('Appendix.txt', $this->namesOf($this->listRoot(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID)));
        $this->externalDriveAdminService->testTimestamp += 3600;
        self::assertContains('Appendix.txt', $this->namesOf($this->listRoot(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID)));
    }

    public function testTheKnownFoldersGrowWithWhatWasListed(): void
    {
        $knownFolders = $this->externalDriveAdminService->listKnownFolders($this->space(self::SPACE_REPORTS), self::MEMBER_ACCOUNT_ID);
        self::assertSame(['Team drive · Reports'], $this->namesOf($knownFolders->items));
        self::assertNull($knownFolders->items->first()->parentNodeId);
        self::assertFalse($knownFolders->isTruncated);

        $this->listRoot(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID);
        $knownFolders = $this->externalDriveAdminService->listKnownFolders($this->space(self::SPACE_REPORTS), self::MEMBER_ACCOUNT_ID);
        self::assertSame(['Team drive · Reports', '2026'], $this->namesOf($knownFolders->items));
        self::assertTrue($knownFolders->items->first()->canEdit, 'the root carries what the connection may do there');
        self::assertFalse($knownFolders->items->first()->canTrash, 'the root is never trashed');
    }

    public function testOneItemIsReadFreshWithItsPathAndTheFoldersAboveIt(): void
    {
        $folder = $this->findListItem($this->listRoot(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID), '2026');
        $this->externalDriveAdminService->listChildren($this->space(self::SPACE_REPORTS), self::MEMBER_ACCOUNT_ID, $folder->id);
        $planItemId = (int)$this->mirrorItem(self::SPACE_REPORTS, 'file-plan')->id;

        $itemDetails = $this->externalDriveAdminService->getItemDetails($planItemId, self::MEMBER_ACCOUNT_ID);
        self::assertSame('Plan.txt', $itemDetails->item->name);
        self::assertSame('/2026/Plan.txt', $itemDetails->path);
        self::assertSame(['Team drive · Reports', '2026'], $this->namesOf($itemDetails->ancestors));

        $rootDetails = $this->externalDriveAdminService->getItemDetails((int)$this->mirrorItem(self::SPACE_REPORTS, 'root-a')->id, self::MEMBER_ACCOUNT_ID);
        self::assertSame('/', $rootDetails->path);
        self::assertSame(0, $rootDetails->ancestors->count());

        // renamed at the provider: the answer shows it without a new listing
        $this->worldItemsById['file-plan']['name'] = 'Plan final.txt';
        $this->seedWorldItems();
        self::assertSame('/2026/Plan final.txt', $this->externalDriveAdminService->getItemDetails($planItemId, self::MEMBER_ACCOUNT_ID)->path);

        // an item of a space the account does not reach is refused, whatever its id
        $this->expectException(ForbiddenException::class);
        $this->externalDriveAdminService->getItemDetails($planItemId, self::STRANGER_ACCOUNT_ID);
    }

    public function testASearchStaysInsideTheRootOfItsSpaceAndGivesEveryHitItsFolders(): void
    {
        $searchPage = $this->externalDriveAdminService->search($this->space(self::SPACE_REPORTS), self::MEMBER_ACCOUNT_ID, 'plan');

        // `Report plan.txt` lies below root-b of the same connection, `Secret plan.txt` outside every root
        self::assertSame(['Plan.txt'], $this->namesOf($searchPage->items));
        $hit = $searchPage->items->first();
        $subFolder = $this->mirrorItem(self::SPACE_REPORTS, 'sub-a');
        self::assertSame((int)$subFolder->id, $hit->parentNodeId, 'the folder above the hit was never listed: the search put it into the mirror');
        self::assertSame('/2026/Plan.txt', $this->externalDriveAdminService->getItemDetails($hit->id, self::MEMBER_ACCOUNT_ID)->path);
        self::assertContains('2026', $this->namesOf($this->externalDriveAdminService->listKnownFolders($this->space(self::SPACE_REPORTS), self::MEMBER_ACCOUNT_ID)->items));
        self::assertContains('person.drive.search', $this->agentConnectionActionsService->findRecordedToolNames());

        self::assertSame(['Report plan.txt'], $this->namesOf($this->externalDriveAdminService->search($this->space(self::SPACE_TEAM_B), self::MEMBER_ACCOUNT_ID, 'plan')->items));

        $this->expectException(BadRequestException::class);
        $this->externalDriveAdminService->search($this->space(self::SPACE_REPORTS), self::MEMBER_ACCOUNT_ID, '  ');
    }

    public function testNothingIsReadWithoutAReachOfTheSpace(): void
    {
        foreach ([
            'a stranger' => [self::SPACE_REPORTS, self::STRANGER_ACCOUNT_ID],
            'a root no release of the member holds' => [self::SPACE_TEAM_C, self::MEMBER_ACCOUNT_ID],
            'a drive of another owner' => [self::SPACE_MARKETING, self::MEMBER_ACCOUNT_ID],
        ] as $case => [$driveSpaceId, $accountId]) {
            foreach (['listChildren', 'listKnownFolders'] as $methodName) {
                try {
                    $this->externalDriveAdminService->$methodName($this->space($driveSpaceId), $accountId);
                    self::fail($case . ': ' . $methodName . ' answered');
                } catch (ForbiddenException) {
                }
            }
            try {
                $this->externalDriveAdminService->search($this->space($driveSpaceId), $accountId, 'plan');
                self::fail($case . ': the search answered');
            } catch (ForbiddenException) {
            }
        }
        self::assertSame([], $this->agentConnectionActionsService->recordedActions, 'no provider call was made');
        self::assertSame(0, FakeAgentConnectionAdapter::$recordedSteps?->count() ?? 0);
    }

    /** @return int[] */
    protected function spaceIdsOf(DriveExternalSpaceListItems $spaceListItems): array
    {
        $spaceIds = array_map(static fn (DriveExternalSpaceListItem $spaceListItem): int => $spaceListItem->id, $spaceListItems->getElements());
        sort($spaceIds);
        return array_values($spaceIds);
    }

    protected function findSpaceListItem(DriveExternalSpaceListItems $spaceListItems, int $driveSpaceId): DriveExternalSpaceListItem
    {
        foreach ($spaceListItems->getElements() as $spaceListItem) {
            if ($spaceListItem->id === $driveSpaceId) {
                return $spaceListItem;
            }
        }
        self::fail('Space ' . $driveSpaceId . ' is not listed.');
    }
}
