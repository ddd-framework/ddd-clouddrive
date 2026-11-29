<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\External;

use DDD\Domain\AI\Entities\Connections\AgentConnectionAction;
use DDD\Domain\AI\Entities\Connections\AgentConnectionPermission;
use DDD\Domain\AI\Services\Connections\Adapters\Fake\FakeAgentConnectionAdapter;
use DDD\Domain\AI\Services\Connections\AgentConnectionDriveStepsService;
use DDD\Domain\AI\Services\Connections\AgentConnectionOperation;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveMirrorFollowService;

/**
 * The mirror follows a rename, move or trash a drive step made at the provider: the item gets its new name and path
 * from the provider's answer, a moved item lies below its new folder, a trashed one leaves the mirror, and the root of
 * a space keeps its name (ours) even when the released root was renamed at the provider.
 */
class ExternalDriveMirrorFollowTest extends ExternalDriveAdminTestCase
{
    public function testARenamedItemGetsItsNewNameAndPath(): void
    {
        $this->listRoot(self::SPACE_REPORTS, self::OWNER_ACCOUNT_ID);
        $writtenItem = (new FakeAgentConnectionAdapter())->renameDriveItem('file-notes', 'Notes old.txt');

        (new ExternalDriveMirrorFollowService())->onDriveItemWritten($this->buildOperation(), AgentConnectionDriveStepsService::STEP_RENAME, 'file-notes', $writtenItem);

        $notesItem = $this->mirrorItem(self::SPACE_REPORTS, 'file-notes');
        self::assertSame('Notes old.txt', $notesItem->displayName);
        self::assertStringEndsWith('/Notes old.txt', '/' . $notesItem->path);
    }

    public function testAMovedItemLiesBelowItsNewFolder(): void
    {
        $this->listRoot(self::SPACE_REPORTS, self::OWNER_ACCOUNT_ID);
        $subFolderItem = $this->mirrorItem(self::SPACE_REPORTS, 'sub-a');
        $writtenItem = (new FakeAgentConnectionAdapter())->moveDriveItem('file-notes', 'sub-a');

        (new ExternalDriveMirrorFollowService())->onDriveItemWritten($this->buildOperation(), AgentConnectionDriveStepsService::STEP_MOVE, 'file-notes', $writtenItem);

        $notesItem = $this->mirrorItem(self::SPACE_REPORTS, 'file-notes');
        self::assertSame('sub-a', $notesItem->parentProviderItemId);
        self::assertSame($subFolderItem->path . '/Notes.txt', $notesItem->path);
    }

    public function testATrashedItemOrOneMovedOutOfTheSpaceLeavesTheMirror(): void
    {
        $this->listRoot(self::SPACE_REPORTS, self::OWNER_ACCOUNT_ID);
        $followService = new ExternalDriveMirrorFollowService();

        $followService->onDriveItemWritten($this->buildOperation(), AgentConnectionDriveStepsService::STEP_TRASH, 'file-notes', null);
        $writtenItem = (new FakeAgentConnectionAdapter())->moveDriveItem('file-budget', 'outside');
        $followService->onDriveItemWritten($this->buildOperation(), AgentConnectionDriveStepsService::STEP_MOVE, 'file-budget', $writtenItem);

        self::assertNull($this->externalDriveContentService->findItemByProviderId($this->space(self::SPACE_REPORTS), 'file-notes'));
        self::assertNull($this->externalDriveContentService->findItemByProviderId($this->space(self::SPACE_REPORTS), 'file-budget'), 'a folder the space does not know');
    }

    public function testTheRootOfASpaceKeepsItsName(): void
    {
        $this->listRoot(self::SPACE_REPORTS, self::OWNER_ACCOUNT_ID);
        $rootItem = $this->mirrorItem(self::SPACE_REPORTS, 'root-a');
        $writtenItem = (new FakeAgentConnectionAdapter())->renameDriveItem('root-a', 'Reports (renamed)');

        (new ExternalDriveMirrorFollowService())->onDriveItemWritten($this->buildOperation(), AgentConnectionDriveStepsService::STEP_RENAME, 'root-a', $writtenItem);

        $rootAfter = $this->mirrorItem(self::SPACE_REPORTS, 'root-a');
        self::assertSame((string)$rootItem->displayName, (string)$rootAfter->displayName);
        self::assertSame((int)$rootItem->id, (int)$rootAfter->id, 'the root row stays');
        self::assertNotNull($this->externalDriveContentService->findItemByProviderId($this->space(self::SPACE_REPORTS), 'file-notes'), 'nothing below the root is dropped');
    }

    protected function buildOperation(): AgentConnectionOperation
    {
        return AgentConnectionOperation::create($this->agentConnectionsService->connectionsById[41], AgentConnectionPermission::CAPABILITY_FILES, AgentConnectionAction::OPERATION_UPDATE, 'renameFile', self::OWNER_ACCOUNT_ID, null);
    }
}
