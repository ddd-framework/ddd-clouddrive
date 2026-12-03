<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\External;

use DDD\Domain\AI\Libs\Connections\Google\GoogleDriveWorkspaceClient;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalItem;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalSpaceFacts;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveContentService;
use PHPUnit\Framework\TestCase;

/**
 * The kind of a connected drive's root place (MY_DRIVE | SHARED_DRIVE | SHARED_FOLDER | FOLDER), from
 * Google's files.get answer (ddd-agents: `ownedByMe`, the parents, the drive id) to the root's mirror type and the facts'
 * rootKind (ddd-clouddrive). Mocked answers as Google sends them for the fields of GoogleDriveWorkspaceClient::ITEM_FIELDS.
 */
class ExternalDriveRootKindsTest extends TestCase
{
    protected const string FOLDER_MIME_TYPE = 'application/vnd.google-apps.folder';

    public function testMyDriveIsTheOwnedFolderWithoutParent(): void
    {
        // files.get('root'): the id of the root folder, "My Drive", no parents, owned by the account
        $driveItem = GoogleDriveWorkspaceClient::toDriveItem([
            'id' => '0AEmyDriveRootId',
            'name' => 'My Drive',
            'mimeType' => self::FOLDER_MIME_TYPE,
            'ownedByMe' => true,
            'capabilities' => ['canEdit' => true],
        ]);
        $this->assertTrue($driveItem->isOwnedByConnectedAccount);
        $this->assertTrue($driveItem->isMyDriveRoot());
        $this->assertFalse($driveItem->isFolderSharedWithConnectedAccount());
        $this->assertSame(ExternalDriveContentService::MY_DRIVE_ROOT_MIME_TYPE, ExternalDriveContentService::buildRootMimeType($driveItem));
        $this->assertSame(DriveExternalSpaceFacts::ROOT_KIND_MY_DRIVE, $this->rootKindOfType(ExternalDriveContentService::buildRootMimeType($driveItem)));
    }

    public function testASharedDriveIsItsTopFolder(): void
    {
        // files.get(<drive id>) of a shared drive: id = driveId, the generic name "Drive", no ownedByMe (items of a shared drive belong to the drive)
        $driveItem = GoogleDriveWorkspaceClient::toDriveItem([
            'id' => '0AL3Enwje2HgXUk9PVA',
            'name' => 'Drive',
            'mimeType' => self::FOLDER_MIME_TYPE,
            'driveId' => '0AL3Enwje2HgXUk9PVA',
        ]);
        $this->assertNull($driveItem->isOwnedByConnectedAccount);
        $this->assertTrue($driveItem->isSharedDriveRoot());
        $this->assertFalse($driveItem->isMyDriveRoot());
        $this->assertFalse($driveItem->isFolderSharedWithConnectedAccount());
        $this->assertSame(DriveExternalSpaceFacts::ROOT_KIND_SHARED_DRIVE, $this->rootKindOfType(ExternalDriveContentService::buildRootMimeType($driveItem)));
    }

    public function testAFolderSharedWithTheAccountIsNotOwnedByIt(): void
    {
        // a folder in someone else's My Drive, shared with the account: no driveId, ownedByMe false, its parent not visible
        $driveItem = GoogleDriveWorkspaceClient::toDriveItem([
            'id' => '1sharedFolderId',
            'name' => 'Team-Docs',
            'mimeType' => self::FOLDER_MIME_TYPE,
            'ownedByMe' => false,
        ]);
        $this->assertTrue($driveItem->isFolderSharedWithConnectedAccount());
        $this->assertFalse($driveItem->isMyDriveRoot(), 'a shared folder without visible parent is not My Drive');
        $this->assertSame(DriveExternalSpaceFacts::ROOT_KIND_SHARED_FOLDER, $this->rootKindOfType(ExternalDriveContentService::buildRootMimeType($driveItem)));
    }

    public function testAnOwnFolderAndAFolderWithoutOwnerFactsAreFolders(): void
    {
        $ownFolder = GoogleDriveWorkspaceClient::toDriveItem(['id' => '1own', 'name' => 'Belege', 'mimeType' => self::FOLDER_MIME_TYPE, 'parents' => ['0AEmyDriveRootId'], 'ownedByMe' => true]);
        $this->assertFalse($ownFolder->isMyDriveRoot(), 'an own folder has a parent');
        $this->assertSame(DriveExternalSpaceFacts::ROOT_KIND_FOLDER, $this->rootKindOfType(ExternalDriveContentService::buildRootMimeType($ownFolder)));
        $folderWithoutOwnerFacts = GoogleDriveWorkspaceClient::toDriveItem(['id' => '1old', 'name' => 'Alt', 'mimeType' => self::FOLDER_MIME_TYPE]);
        $this->assertNull($folderWithoutOwnerFacts->isOwnedByConnectedAccount);
        $this->assertSame(DriveExternalSpaceFacts::ROOT_KIND_FOLDER, $this->rootKindOfType(ExternalDriveContentService::buildRootMimeType($folderWithoutOwnerFacts)));
    }

    public function testARootMirroredBeforeTheKindsWereKeptIsReadAgainOnce(): void
    {
        $this->assertFalse(ExternalDriveContentService::hasCurrentRootFacts($this->rootItemOfType(null)), 'never read');
        $this->assertFalse(ExternalDriveContentService::hasCurrentRootFacts($this->rootItemOfType(self::FOLDER_MIME_TYPE)), 'the provider folder type of before');
        $this->assertTrue(ExternalDriveContentService::hasCurrentRootFacts($this->rootItemOfType(ExternalDriveContentService::SHARED_DRIVE_ROOT_MIME_TYPE)));
        $this->assertTrue(ExternalDriveContentService::hasCurrentRootFacts($this->rootItemOfType(ExternalDriveContentService::SHARED_FOLDER_ROOT_MIME_TYPE)));
    }

    protected function rootKindOfType(string $rootMimeType): string
    {
        return ExternalDriveContentService::findRootKindOfRootItem($this->rootItemOfType($rootMimeType));
    }

    protected function rootItemOfType(?string $mimeType): DriveExternalItem
    {
        $rootItem = new DriveExternalItem();
        $rootItem->mimeType = $mimeType;
        return $rootItem;
    }
}
