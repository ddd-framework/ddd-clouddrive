<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\External;

use DDD\Domain\AI\Entities\Connections\AgentConnectionDriveRoot;
use DDD\Domain\AI\Entities\Connections\AgentConnectionPermission;
use DDD\Domain\AI\Exceptions\Connections\AgentConnectionPlaceReadOnlyException;
use DDD\Domain\AI\Services\Connections\Adapters\Fake\FakeAgentConnectionAdapter;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalBulkItemResult;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalNodeListItem;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Uploads\DriveUploadRequest;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveAdminService;

/**
 * The FILES level of a place binds a person in the file manager too (ddd-agents 0.38.0): a place set to READ shows its
 * space and folders read only (level READ, no `canEdit` / `canTrash`, `isPlaceReadOnly`) and refuses every write with
 * 403 `PLACE_READ_ONLY` before anything is read, stored or scanned — for the connection's owner as for a member. A
 * place set to WRITE_WITH_APPROVAL or SEND_BY_RULE takes nothing from a person. Without the column of place levels
 * everything stays as before.
 */
class ExternalDriveAdminPlaceLevelsTest extends ExternalDriveAdminTestCase
{
    public function testAPlaceSetToReadShowsItsSpaceReadOnlyForTheOwnerAndAMember(): void
    {
        $this->requirePersonPlaceLevelsOfDddAgents();
        $this->setPlaceLevel('root-a', AgentConnectionPermission::LEVEL_READ);

        foreach ([self::OWNER_ACCOUNT_ID, self::MEMBER_ACCOUNT_ID] as $accountId) {
            $spaceListItem = $this->externalDriveAdminService->requireSpaceListItem(self::SPACE_REPORTS, $accountId);
            self::assertSame(AgentConnectionPermission::LEVEL_READ, $spaceListItem->external->level);
            self::assertTrue($spaceListItem->external->isPlaceReadOnly);
            self::assertFalse($spaceListItem->external->canWrite);
            self::assertFalse($spaceListItem->external->canTrash);
            self::assertFalse($spaceListItem->canWrite);
            foreach ($this->listRoot(self::SPACE_REPORTS, $accountId)->getElements() as $listItem) {
                self::assertFalse($listItem->canEdit, $listItem->name . ' is not editable in a read-only place');
                self::assertFalse($listItem->canTrash);
                self::assertTrue($listItem->isPlaceReadOnly);
            }
        }
        $otherSpace = $this->externalDriveAdminService->requireSpaceListItem(self::SPACE_TEAM_C, self::OWNER_ACCOUNT_ID);
        self::assertFalse($otherSpace->external->isPlaceReadOnly, 'another place of the connection keeps its level');
        self::assertTrue($otherSpace->external->canWrite);
    }

    public function testEveryWriteIntoAPlaceSetToReadIsRefusedBeforeAnyWork(): void
    {
        $this->requirePersonPlaceLevelsOfDddAgents();
        $rootItems = $this->listRoot(self::SPACE_REPORTS, self::OWNER_ACCOUNT_ID);
        $notes = $this->findListItem($rootItems, 'Notes.txt');
        $folder = $this->findListItem($rootItems, '2026');
        $this->addReadableDriveNode(901, 'Offer.pdf', 'offer bytes');
        $this->setPlaceLevel('root-a', AgentConnectionPermission::LEVEL_READ);
        $rootItemId = (int)$this->mirrorItem(self::SPACE_REPORTS, 'root-a')->id;
        $driveUploadRequest = new DriveUploadRequest();
        $driveUploadRequest->sizeBytes = 3;
        $driveUploadRequest->fileName = 'new.txt';

        $writes = [
            'new folder' => fn () => $this->externalDriveAdminService->createFolder($this->space(self::SPACE_REPORTS), self::OWNER_ACCOUNT_ID, null, 'Drafts'),
            'rename' => fn () => $this->externalDriveAdminService->moveItem($notes->id, self::OWNER_ACCOUNT_ID, null, 'Notes old.txt'),
            'move' => fn () => $this->externalDriveAdminService->moveItem($notes->id, self::OWNER_ACCOUNT_ID, $folder->id, null),
            'trash' => fn () => $this->externalDriveAdminService->trashItem($notes->id, self::OWNER_ACCOUNT_ID),
            'upload' => fn () => $this->externalDriveAdminService->reserveUpload($this->space(self::SPACE_REPORTS), self::OWNER_ACCOUNT_ID, $driveUploadRequest),
            'copy into' => fn () => $this->externalDriveAdminService->copyItems(self::SPACE_REPORTS, [$notes->id], self::OWNER_ACCOUNT_ID, $folder->id, '%name% (copy)', '%name% (copy %number%)'),
            'copy from the drive' => fn () => $this->externalDriveAdminService->copyDriveNodesIntoFolder(self::SPACE_REPORTS, [901], self::OWNER_ACCOUNT_ID, $rootItemId, '%name% (copy)', '%name% (copy %number%)'),
        ];
        foreach ($writes as $write => $runWrite) {
            try {
                $runWrite();
                self::fail($write . ' went through in a read-only place');
            } catch (AgentConnectionPlaceReadOnlyException $refusal) {
                self::assertSame(AgentConnectionPlaceReadOnlyException::REASON_CODE, $refusal->reasonCode, $write);
                self::assertSame('PLACE_READ_ONLY', $refusal->reasonCode);
                self::assertSame(7001, $refusal->agentConnectionDriveRootId, $write . ' names the place');
                self::assertStringContainsString('"Reports"', $refusal->getMessage());
                self::assertStringContainsString('Team drive', $refusal->getMessage());
            }
        }
        self::assertSame(0, FakeAgentConnectionAdapter::$recordedSteps?->count() ?? 0, 'nothing reached the provider');
        self::assertSame([], $this->driveService->blobsById, 'no byte was stored, nothing was scanned');
        self::assertNotNull($this->findProviderItemByName('Notes.txt', 'root-a'));
    }

    public function testABulkRowRefusedByAPlaceSetToReadNamesThePlaceCode(): void
    {
        $this->requirePersonPlaceLevelsOfDddAgents();
        $rootItems = $this->listRoot(self::SPACE_REPORTS, self::OWNER_ACCOUNT_ID);
        $notes = $this->findListItem($rootItems, 'Notes.txt');
        $folder = $this->findListItem($rootItems, '2026');
        $this->setPlaceLevel('root-a', AgentConnectionPermission::LEVEL_READ);

        $bulkRuns = [
            'move' => $this->externalDriveAdminService->moveItems([$notes->id], self::OWNER_ACCOUNT_ID, $folder->id),
            'trash' => $this->externalDriveAdminService->trashItems([$notes->id], self::OWNER_ACCOUNT_ID),
        ];
        foreach ($bulkRuns as $bulk => $driveExternalBulkItemResults) {
            $driveExternalBulkItemResult = $driveExternalBulkItemResults->getElements()[0];
            self::assertFalse($driveExternalBulkItemResult->isOk, $bulk);
            self::assertSame(DriveExternalBulkItemResult::REASON_PLACE_READ_ONLY, $driveExternalBulkItemResult->reasonCode, $bulk . ': the row says the place, not the provider');
            self::assertStringContainsString('"Reports"', (string)$driveExternalBulkItemResult->reason);
        }
        self::assertSame(0, FakeAgentConnectionAdapter::$recordedSteps?->count() ?? 0, 'nothing reached the provider');
    }

    public function testAPlaceWithConsentOrByRuleTakesNothingFromAPerson(): void
    {
        $this->requirePersonPlaceLevelsOfDddAgents();
        foreach ([AgentConnectionPermission::LEVEL_WRITE_WITH_APPROVAL, AgentConnectionPermission::LEVEL_SEND_BY_RULE] as $placeLevel) {
            $this->setPlaceLevel('root-a', $placeLevel);
            $spaceListItem = $this->externalDriveAdminService->requireSpaceListItem(self::SPACE_REPORTS, self::OWNER_ACCOUNT_ID);
            self::assertSame(AgentConnectionPermission::LEVEL_DELETE_WITH_APPROVAL, $spaceListItem->external->level, $placeLevel);
            self::assertFalse($spaceListItem->external->isPlaceReadOnly);
            self::assertTrue($spaceListItem->external->canTrash);
            $itemDetails = $this->externalDriveAdminService->createFolder($this->space(self::SPACE_REPORTS), self::OWNER_ACCOUNT_ID, null, 'Drafts ' . $placeLevel);
            self::assertFalse($itemDetails->item->isPlaceReadOnly);
            self::assertNotNull($this->findProviderItemByName('Drafts ' . $placeLevel, 'root-a'));
        }
    }

    public function testAStricterPlaceInsideTheSpaceIsReadOnlyWhileTheRestStaysWritable(): void
    {
        $this->requirePersonPlaceLevelsOfDddAgents();
        $this->setPlaceLevel('root-a', AgentConnectionPermission::LEVEL_WRITE_WITH_APPROVAL);
        $this->agentConnectionDriveReleasesService->addTestRoot(7009, 'sub-a', '2026')->filesLevel = AgentConnectionPermission::LEVEL_READ;

        $spaceListItem = $this->externalDriveAdminService->requireSpaceListItem(self::SPACE_REPORTS, self::OWNER_ACCOUNT_ID);
        self::assertFalse($spaceListItem->external->isPlaceReadOnly, 'the space itself stays writable');
        $rootItems = $this->listRoot(self::SPACE_REPORTS, self::OWNER_ACCOUNT_ID);
        $folder = $this->findListItem($rootItems, '2026');
        $notes = $this->findListItem($rootItems, 'Notes.txt');
        self::assertTrue($folder->isPlaceReadOnly, 'the folder that is the place is marked on its own row');
        self::assertFalse($folder->canEdit);
        self::assertFalse($folder->canTrash);
        self::assertFalse($notes->isPlaceReadOnly);
        self::assertTrue($notes->canEdit);

        $insideItems = $this->externalDriveAdminService->listChildren($this->space(self::SPACE_REPORTS), self::OWNER_ACCOUNT_ID, $folder->id)->items;
        $plan = $this->findListItem($insideItems, 'Plan.txt');
        self::assertTrue($plan->isPlaceReadOnly);
        self::assertFalse($plan->canEdit);
        self::assertFalse($plan->canTrash);
        self::assertTrue($this->externalDriveAdminService->getItemDetails($plan->id, self::OWNER_ACCOUNT_ID)->item->isPlaceReadOnly);

        foreach ([
            'a new folder inside it' => fn () => $this->externalDriveAdminService->createFolder($this->space(self::SPACE_REPORTS), self::OWNER_ACCOUNT_ID, $folder->id, 'Q1'),
            'a move into it' => fn () => $this->externalDriveAdminService->moveItem($notes->id, self::OWNER_ACCOUNT_ID, $folder->id, null),
            'a rename inside it' => fn () => $this->externalDriveAdminService->moveItem($plan->id, self::OWNER_ACCOUNT_ID, null, 'Plan old.txt'),
        ] as $write => $runWrite) {
            try {
                $runWrite();
                self::fail($write . ' went through');
            } catch (AgentConnectionPlaceReadOnlyException $refusal) {
                self::assertSame(7009, $refusal->agentConnectionDriveRootId, $write);
            }
        }

        // an upload into the folder: reserved and sent (the place is not known before), refused before the intake
        $driveBlobId = $this->uploadBytes(self::SPACE_REPORTS, self::OWNER_ACCOUNT_ID, 'new.txt', 'new');
        $stateBefore = $this->driveService->blobsById[$driveBlobId]->state;
        try {
            $this->externalDriveAdminService->completeUpload($this->externalDriveAdminService->requireUpload($driveBlobId, self::OWNER_ACCOUNT_ID), self::OWNER_ACCOUNT_ID, $folder->id, 'new.txt');
            self::fail('an upload into the read-only folder went through');
        } catch (AgentConnectionPlaceReadOnlyException) {
        }
        self::assertSame($stateBefore, $this->driveService->blobsById[$driveBlobId]->state, 'the bytes did not pass the intake');
        self::assertSame(0, FakeAgentConnectionAdapter::$recordedSteps?->count() ?? 0, 'nothing reached the provider');

        $itemDetails = $this->externalDriveAdminService->createFolder($this->space(self::SPACE_REPORTS), self::OWNER_ACCOUNT_ID, null, 'Drafts');
        self::assertSame('/Drafts', $itemDetails->path, 'outside the stricter place the person writes');
    }

    public function testAPlaceSetToReadAboveTheSpaceMakesTheWholeSpaceReadOnly(): void
    {
        $this->requirePersonPlaceLevelsOfDddAgents();
        $this->agentConnectionDriveReleasesService->addTestRoot(7010, 'clients', 'Clients')->filesLevel = AgentConnectionPermission::LEVEL_READ;

        foreach ($this->listRoot(self::SPACE_REPORTS, self::OWNER_ACCOUNT_ID)->getElements() as $listItem) {
            self::assertTrue($listItem->isPlaceReadOnly, $listItem->name);
            self::assertFalse($listItem->canEdit);
        }
        self::assertSame(
            [],
            array_filter($this->listRoot(self::SPACE_TEAM_C, self::OWNER_ACCOUNT_ID)->getElements(), static fn (DriveExternalNodeListItem $listItem): bool => $listItem->isPlaceReadOnly),
            'a space beside it keeps its level'
        );
        try {
            $this->externalDriveAdminService->createFolder($this->space(self::SPACE_REPORTS), self::OWNER_ACCOUNT_ID, null, 'Drafts');
            self::fail('a write below a read-only place went through');
        } catch (AgentConnectionPlaceReadOnlyException $refusal) {
            self::assertSame(7010, $refusal->agentConnectionDriveRootId);
        }
    }

    public function testWithoutTheColumnOfPlaceLevelsEverythingStaysAsBefore(): void
    {
        $this->setPlaceLevel('root-a', AgentConnectionPermission::LEVEL_READ);
        $this->agentConnectionDriveReleasesService->addTestRoot(7009, 'sub-a', '2026')->filesLevel = AgentConnectionPermission::LEVEL_READ;
        $this->drivePlaceLevelsService->placeFilesLevelsAvailable = false;

        self::assertFalse($this->externalDriveAdminService->arePersonPlaceLevelsAvailable());
        $spaceListItem = $this->externalDriveAdminService->requireSpaceListItem(self::SPACE_REPORTS, self::OWNER_ACCOUNT_ID);
        self::assertSame(AgentConnectionPermission::LEVEL_DELETE_WITH_APPROVAL, $spaceListItem->external->level);
        self::assertFalse($spaceListItem->external->isPlaceReadOnly);
        $folder = $this->findListItem($this->listRoot(self::SPACE_REPORTS, self::OWNER_ACCOUNT_ID), '2026');
        self::assertFalse($folder->isPlaceReadOnly);
        self::assertTrue($folder->canEdit);
        $itemDetails = $this->externalDriveAdminService->createFolder($this->space(self::SPACE_REPORTS), self::OWNER_ACCOUNT_ID, $folder->id, 'Q1');
        self::assertSame('/2026/Q1', $itemDetails->path);
    }

    public function testThePersonsCeilingOfAPlaceIsReadOnlyForReadAndUnknownValues(): void
    {
        $this->requirePersonPlaceLevelsOfDddAgents();
        self::assertSame(AgentConnectionPermission::LEVEL_READ, AgentConnectionDriveRoot::personCeilingOfPlaceFilesLevel(AgentConnectionPermission::LEVEL_READ));
        self::assertSame(AgentConnectionPermission::LEVEL_READ, AgentConnectionDriveRoot::personCeilingOfPlaceFilesLevel('SOMETHING_ELSE'));
        self::assertSame(AgentConnectionPermission::LEVEL_SEND_BY_RULE, AgentConnectionDriveRoot::personCeilingOfPlaceFilesLevel(AgentConnectionPermission::LEVEL_WRITE_WITH_APPROVAL));
        self::assertSame(AgentConnectionPermission::LEVEL_SEND_BY_RULE, AgentConnectionDriveRoot::personCeilingOfPlaceFilesLevel(null));
        self::assertSame(
            'DDD\Domain\AI\Exceptions\Connections\AgentConnectionPlaceReadOnlyException',
            ExternalDriveAdminService::PLACE_READ_ONLY_EXCEPTION_CLASS
        );
        self::assertTrue(defined(ExternalDriveAdminService::PLACE_READ_ONLY_FOR_PERSON_CONSTANT), 'the gate\'s text of ddd-agents is reused');
    }

    public function testWithAnOlderDddAgentsEverythingStaysAsBefore(): void
    {
        if (static::hasPersonPlaceLevelsOfDddAgents()) {
            self::markTestSkipped('runs against ddd-agents before 0.38.0 (a lowest-dependencies run)');
        }
        $this->setPlaceLevel('root-a', AgentConnectionPermission::LEVEL_READ);

        self::assertFalse($this->externalDriveAdminService->arePersonPlaceLevelsAvailable());
        $spaceListItem = $this->externalDriveAdminService->requireSpaceListItem(self::SPACE_REPORTS, self::OWNER_ACCOUNT_ID);
        self::assertSame(AgentConnectionPermission::LEVEL_DELETE_WITH_APPROVAL, $spaceListItem->external->level);
        self::assertFalse($spaceListItem->external->isPlaceReadOnly);
        self::assertTrue($this->findListItem($this->listRoot(self::SPACE_REPORTS, self::OWNER_ACCOUNT_ID), 'Notes.txt')->canEdit);
        $itemDetails = $this->externalDriveAdminService->createFolder($this->space(self::SPACE_REPORTS), self::OWNER_ACCOUNT_ID, null, 'Drafts');
        self::assertSame('/Drafts', $itemDetails->path, 'the person\'s write goes through as in 0.16.0');
    }

    /** ddd-agents 0.38.0: a place's level binds a person (`personCeilingOfPlaceFilesLevel()`, the place refusal) */
    protected static function hasPersonPlaceLevelsOfDddAgents(): bool
    {
        return method_exists(AgentConnectionDriveRoot::class, 'personCeilingOfPlaceFilesLevel')
            && class_exists(ExternalDriveAdminService::PLACE_READ_ONLY_EXCEPTION_CLASS);
    }

    protected function requirePersonPlaceLevelsOfDddAgents(): void
    {
        if (!static::hasPersonPlaceLevelsOfDddAgents()) {
            self::markTestSkipped('needs ddd-agents 0.38.0 (a place\'s level binds a person)');
        }
    }

    protected function setPlaceLevel(string $rootItemId, ?string $filesLevel): void
    {
        $this->agentConnectionDriveReleasesService->rootsByItemId[$rootItemId]->filesLevel = $filesLevel;
    }

    protected function addReadableDriveNode(int $driveNodeId, string $name, string $content): void
    {
        $driveNode = new DriveNode();
        $driveNode->id = $driveNodeId;
        $driveNode->driveSpaceId = 31;
        $driveNode->name = $name;
        $driveNode->nodeType = DriveNode::NODE_TYPE_FILE;
        $driveNode->contentType = 'application/pdf';
        $driveNode->sizeBytes = strlen($content);
        $driveNode->currentVersionId = $driveNodeId * 10;
        $this->externalDriveAdminService->readableDriveNodesById[$driveNodeId] = $driveNode;
        $this->externalDriveAdminService->driveNodeContentsById[$driveNodeId] = $content;
    }
}
