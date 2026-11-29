<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\External;

use DDD\Domain\AI\Entities\Connections\Adapters\AgentConnectionDriveItem;
use DDD\Domain\AI\Entities\Connections\AgentConnectionPermission;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalItem;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalItems;

/**
 * "Changed by" of an external item (`DriveExternalItem::$modifiedByName`, `modifiedByName` of the list item): taken
 * from the provider's item when the adapter delivers the field (Google: `lastModifyingUser.displayName`), null while
 * it does not.
 */
class ExternalDriveModifiedByTest extends ExternalDriveAdminTestCase
{
    public function testAnAdapterWithoutTheFieldLeavesItEmpty(): void
    {
        $notes = $this->findListItem($this->listRoot(self::SPACE_REPORTS, self::OWNER_ACCOUNT_ID), 'Notes.txt');

        self::assertNull($notes->modifiedByName);
        self::assertNull($this->mirrorItem(self::SPACE_REPORTS, 'file-notes')->modifiedByName);
    }

    public function testTheProvidersNameOfTheLastEditorIsMirroredAndListed(): void
    {
        $this->listRoot(self::SPACE_REPORTS, self::OWNER_ACCOUNT_ID);
        $driveSpace = $this->space(self::SPACE_REPORTS);
        $driveItem = new class extends AgentConnectionDriveItem {
            public ?string $modifiedByName = null;
        };
        $driveItem->itemId = 'file-memo';
        $driveItem->name = 'Memo.txt';
        $driveItem->mimeType = 'text/plain';
        $driveItem->kind = AgentConnectionDriveItem::KIND_FILE;
        $driveItem->parentIds = ['root-a'];
        $driveItem->headRevisionId = '1';
        $driveItem->modifiedByName = '  Ben Editor ';

        $mirroredItem = $this->externalDriveContentService->mirrorItemBelow($driveSpace, $driveItem, $this->externalDriveContentService->findOrCreateRootItem($driveSpace));
        $listItems = $this->externalDriveAdminService->buildListItems($driveSpace, $this->toItems($mirroredItem), AgentConnectionPermission::LEVEL_READ);

        self::assertSame('Ben Editor', $mirroredItem->modifiedByName);
        self::assertSame('Ben Editor', $listItems->first()->modifiedByName);
    }

    protected function toItems(DriveExternalItem $driveExternalItem): DriveExternalItems
    {
        $driveExternalItems = new DriveExternalItems();
        $driveExternalItems->add($driveExternalItem);
        return $driveExternalItems;
    }
}
