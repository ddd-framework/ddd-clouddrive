<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Core;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItem;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItems;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpaceListItem;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpaceQuota;
use DDD\Domain\CloudDrive\Entities\Trash\DriveTrashArea;
use DDD\Domain\CloudDrive\Entities\Trash\DriveTrashAreas;
use DDD\Domain\CloudDrive\Entities\Trash\DriveTrashEntries;
use DDD\Domain\CloudDrive\Entities\Trash\DriveTrashEntry;
use DDD\Domain\CloudDrive\Entities\Versions\DriveTrashedVersion;
use DDD\Domain\CloudDrive\Entities\Versions\DriveTrashedVersions;
use DDD\Domain\CloudDrive\Services\DriveTrashOverviewService;
use DDD\Infrastructure\Base\DateTime\DateTime;
use PHPUnit\Framework\TestCase;

/**
 * The trash over spaces: the original place of an entry (folder path, a folder that is gone), versions as entries of
 * their file, the rights per space, the order, which spaces take part.
 */
class TrashOverviewServiceTest extends TestCase
{
    protected function buildSpaceItem(int $id, string $displayName, bool $canWrite, bool $canManage, string $spaceKind = 'default'): DriveSpaceListItem
    {
        $driveSpaceListItem = new DriveSpaceListItem();
        $driveSpaceListItem->id = $id;
        $driveSpaceListItem->displayName = $displayName;
        $driveSpaceListItem->canWrite = $canWrite;
        $driveSpaceListItem->canManage = $canManage;
        $driveSpaceListItem->spaceKind = $spaceKind;
        $driveSpaceListItem->quota = new DriveSpaceQuota();
        $driveSpaceListItem->quota->trashRetentionDays = 30;
        return $driveSpaceListItem;
    }

    protected function buildItem(int $id, ?int $parentNodeId, string $name, string $nodeType = DriveNode::NODE_TYPE_FOLDER, ?string $trashedAt = null): DriveNodeListItem
    {
        $driveNodeListItem = new DriveNodeListItem();
        $driveNodeListItem->id = $id;
        $driveNodeListItem->parentNodeId = $parentNodeId;
        $driveNodeListItem->name = $name;
        $driveNodeListItem->nodeType = $nodeType;
        $driveNodeListItem->trashedAt = $trashedAt !== null ? DateTime::fromString($trashedAt) : null;
        return $driveNodeListItem;
    }

    /** @param DriveNodeListItem[] $items */
    protected function itemsOf(array $items): DriveNodeListItems
    {
        $driveNodeListItems = new DriveNodeListItems();
        foreach ($items as $item) {
            $driveNodeListItems->add($item);
        }
        return $driveNodeListItems;
    }

    public function testFolderPathsFollowTheTree(): void
    {
        $paths = (new DriveTrashOverviewService())->buildFolderPaths($this->itemsOf([
            $this->buildItem(1, null, ''),
            $this->buildItem(2, 1, 'Reports'),
            $this->buildItem(3, 2, '2026'),
            $this->buildItem(4, 99, 'Orphan'),
        ]));
        $this->assertSame([1 => '', 2 => 'Reports', 3 => 'Reports/2026'], $paths);
    }

    public function testNodeEntriesNameTheirFolderOrThatItIsGone(): void
    {
        $service = new DriveTrashOverviewService();
        $area = $service->buildArea($this->buildSpaceItem(7, 'Bibliothek', true, false));
        $entries = new DriveTrashEntries();
        $service->addNodeEntries($entries, $area, $this->itemsOf([
            $this->buildItem(31, 3, 'plan.pdf', DriveNode::NODE_TYPE_FILE, '2026-12-01 10:00:00'),
            $this->buildItem(32, 55, 'old.txt', DriveNode::NODE_TYPE_FILE, '2026-12-02 10:00:00'),
        ]), [1 => '', 3 => 'Reports/2026']);
        [$inFolder, $folderGone] = $entries->getElements();
        $this->assertSame('Reports/2026', $inFolder->originPath);
        $this->assertFalse($inFolder->isOriginFolderGone);
        $this->assertSame(3, $inFolder->originFolderNodeId);
        $this->assertTrue($folderGone->isOriginFolderGone, 'folder 55 is not live: a restore goes to the root');
        $this->assertSame('Bibliothek', $folderGone->spaceDisplayName);
        $this->assertTrue($folderGone->canRestore);
        $this->assertFalse($folderGone->canPurge, 'no manage right: no final delete');
        $this->assertSame(2, $area->entryCount);
        $this->assertFalse($area->canEmpty);
    }

    public function testTheEmptyTrashGrantPurgesWithoutManageAndEntriesCarryTheFileOrigins(): void
    {
        $service = new DriveTrashOverviewService();
        $spaceItem = $this->buildSpaceItem(7, 'Bibliothek', true, false);
        $spaceItem->canEmptyTrash = true;
        $area = $service->buildArea($spaceItem);
        $this->assertTrue($area->canEmpty, 'write right plus the grant: empty without MANAGE');
        $file = $this->buildItem(31, 3, 'plan.pdf', DriveNode::NODE_TYPE_FILE, '2026-12-01 10:00:00');
        $file->origin = DriveNode::ORIGIN_UPLOAD;
        $file->currentVersionOrigin = DriveNode::ORIGIN_AGENT;
        $entries = new DriveTrashEntries();
        $service->addNodeEntries($entries, $area, $this->itemsOf([$file, $this->buildItem(32, 3, 'Old', DriveNode::NODE_TYPE_FOLDER, '2026-12-02 10:00:00')]), [3 => 'Reports']);
        [$fileEntry, $folderEntry] = $entries->getElements();
        $this->assertTrue($fileEntry->canPurge);
        $this->assertSame([DriveNode::ORIGIN_UPLOAD, DriveNode::ORIGIN_AGENT], [$fileEntry->origin, $fileEntry->currentVersionOrigin]);
        $this->assertSame([null, null], [$folderEntry->origin, $folderEntry->currentVersionOrigin]);
        // a service before the grant sends no canEmptyTrash: canManage alone decides, as before
        $this->assertTrue($service->buildArea($this->buildSpaceItem(8, 'Team', true, true))->canEmpty);
    }

    public function testVersionEntriesBelongToTheirFile(): void
    {
        $service = new DriveTrashOverviewService();
        $area = $service->buildArea($this->buildSpaceItem(7, 'Bibliothek', true, true));
        $trashedVersion = new DriveTrashedVersion();
        $trashedVersion->id = 901;
        $trashedVersion->driveNodeId = 31;
        $trashedVersion->versionNumber = 2;
        $trashedVersion->fileName = 'plan.PDF';
        $trashedVersion->filePath = 'Reports/plan.PDF';
        $trashedVersion->trashedAt = DateTime::fromString('2026-12-03 09:00:00');
        $trashedVersions = new DriveTrashedVersions();
        $trashedVersions->add($trashedVersion);
        $entries = new DriveTrashEntries();
        $service->addVersionEntries($entries, $area, $trashedVersions);
        $entry = $entries->getElements()[0];
        $this->assertSame(DriveTrashEntry::KIND_VERSION, $entry->kind);
        $this->assertSame(901, $entry->id);
        $this->assertSame(31, $entry->driveNodeId);
        $this->assertSame(2, $entry->versionNumber);
        $this->assertSame('pdf', $entry->extension);
        $this->assertSame('Reports/plan.PDF', $entry->originPath);
        $this->assertTrue($entry->canPurge);
    }

    public function testNewestFirstAndConnectedDrivesStayOut(): void
    {
        $service = new DriveTrashOverviewService();
        $first = $service->buildArea($this->buildSpaceItem(1, 'A', true, true));
        $second = $service->buildArea($this->buildSpaceItem(2, 'B', true, true));
        $entries = new DriveTrashEntries();
        $service->addNodeEntries($entries, $first, $this->itemsOf([$this->buildItem(10, null, 'old', DriveNode::NODE_TYPE_FILE, '2026-11-01 10:00:00')]), []);
        $service->addNodeEntries($entries, $second, $this->itemsOf([$this->buildItem(20, null, 'new', DriveNode::NODE_TYPE_FILE, '2026-12-01 10:00:00')]), []);
        $sorted = $service->sortEntries($entries);
        $this->assertSame(['new', 'old'], array_map(static fn(DriveTrashEntry $entry): string => $entry->name, $sorted->getElements()));
        $this->assertFalse(DriveTrashOverviewService::isSpaceInOverview($this->buildSpaceItem(3, 'Drive', true, true, DriveSpace::EXTERNAL_SPACE_KIND)));
        $this->assertTrue(DriveTrashOverviewService::isSpaceInOverview($this->buildSpaceItem(4, 'Team', false, false)));
        $this->assertSame(100, DriveTrashOverviewService::normalizeLimitPerSpace(null));
        $this->assertSame(500, DriveTrashOverviewService::normalizeLimitPerSpace(9999));
    }

    public function testServiceAnswerKeepsTheHostsLabelsAndSpaces(): void
    {
        $service = new DriveTrashOverviewService();
        $hostAreas = new DriveTrashAreas();
        $hostArea = $service->buildArea($this->buildSpaceItem(7, 'Bibliothek (Host)', true, true));
        $hostAreas->add($hostArea);
        $serviceAreas = new DriveTrashAreas();
        foreach ([7 => 4, 8 => 9] as $driveSpaceId => $entryCount) {
            $serviceArea = new DriveTrashArea();
            $serviceArea->driveSpaceId = $driveSpaceId;
            $serviceArea->displayName = 'Space ' . $driveSpaceId;
            $serviceArea->entryCount = $entryCount;
            $serviceAreas->add($serviceArea);
        }
        $service->mergeServiceAreas($hostAreas, $serviceAreas);
        $mergedAreas = $hostAreas->getElements();
        $this->assertSame(4, $mergedAreas[0]->entryCount);
        $this->assertSame('Bibliothek (Host)', $mergedAreas[0]->displayName);
        $this->assertCount(1, $mergedAreas, 'a space the host does not list stays out');
        $serviceEntries = new DriveTrashEntries();
        foreach ([7, 8] as $driveSpaceId) {
            $entry = new DriveTrashEntry();
            $entry->id = $driveSpaceId * 10;
            $entry->driveSpaceId = $driveSpaceId;
            $entry->spaceDisplayName = 'Space ' . $driveSpaceId;
            $serviceEntries->add($entry);
        }
        $labelled = $service->labelServiceEntries($serviceEntries, $hostAreas);
        $labelledEntries = $labelled->getElements();
        $this->assertCount(1, $labelledEntries, 'an entry of a hidden space never shows');
        $this->assertSame('Bibliothek (Host)', $labelledEntries[0]->spaceDisplayName);
    }
}
