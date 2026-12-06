<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItem;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItems;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpaceListItem;
use DDD\Domain\CloudDrive\Entities\Trash\DriveTrashArea;
use DDD\Domain\CloudDrive\Entities\Trash\DriveTrashAreas;
use DDD\Domain\CloudDrive\Entities\Trash\DriveTrashEntries;
use DDD\Domain\CloudDrive\Entities\Trash\DriveTrashEntry;
use DDD\Domain\CloudDrive\Entities\Versions\DriveTrashedVersions;
use DDD\Infrastructure\Services\Service;

/**
 * The trash over every space a person can read: one list of what was trashed on its own (files, folders, and older
 * versions of live files), each with its original place, and per space whether the person may restore or delete for
 * good. Pure assembly: the forwarding routes ({@see \DDD\Presentation\Api\Admin\CloudDrive\CloudDriveControllerTrait::listDriveTrashOverview()})
 * read the service's per-space answers (C5, D8, the folder list) and hand them here.
 */
class DriveTrashOverviewService extends Service
{
    /** @var int Entries asked for per space when the request names no limit */
    public const int DEFAULT_LIMIT_PER_SPACE = 100;

    /** @var int The most entries asked for per space */
    public const int MAX_LIMIT_PER_SPACE = 500;

    /** @var int The most entries one page of the trash over spaces holds (C20; the npm screen grows its page up to it) */
    public const int MAX_PAGE_LIMIT = 1000;

    public static function normalizePageLimit(?int $limit): int
    {
        return max(1, min(self::MAX_PAGE_LIMIT, $limit ?? self::DEFAULT_LIMIT_PER_SPACE));
    }

    public static function normalizeLimitPerSpace(?int $limitPerSpace): int
    {
        return max(1, min(self::MAX_LIMIT_PER_SPACE, $limitPerSpace ?? self::DEFAULT_LIMIT_PER_SPACE));
    }

    /** Whether a space takes part in the trash over spaces: not a connected drive (its trash is the provider's) */
    public static function isSpaceInOverview(DriveSpaceListItem $driveSpaceListItem): bool
    {
        return $driveSpaceListItem->spaceKind !== DriveSpace::EXTERNAL_SPACE_KIND
            && $driveSpaceListItem->id > 0;
    }

    public function buildArea(DriveSpaceListItem $driveSpaceListItem): DriveTrashArea
    {
        $driveTrashArea = new DriveTrashArea();
        $driveTrashArea->driveSpaceId = $driveSpaceListItem->id;
        $driveTrashArea->displayName = $driveSpaceListItem->displayName;
        $driveTrashArea->displayGroup = $driveSpaceListItem->displayGroup;
        $driveTrashArea->canRestore = $driveSpaceListItem->canWrite;
        $driveTrashArea->canEmpty = $driveSpaceListItem->canEmptyTrash();
        $driveTrashArea->trashRetentionDays = isset($driveSpaceListItem->quota) ? $driveSpaceListItem->quota->trashRetentionDays : 0;
        return $driveTrashArea;
    }

    /**
     * The path of every live folder of a space by id (`` for the root, `Reports/2026` below it), from the folder list
     * (`parentNodeId` builds the tree; a folder whose chain does not reach the root is left out)
     *
     * @return array<int, string>
     */
    public function buildFolderPaths(DriveNodeListItems $folders): array
    {
        $foldersById = [];
        foreach ($folders->getElements() as $folder) {
            $foldersById[$folder->id] = $folder;
        }
        $paths = [];
        foreach ($foldersById as $folderId => $folder) {
            $segments = [];
            $current = $folder;
            $depth = 0;
            while ($current !== null && $current->parentNodeId !== null && $depth < 256) {
                $segments[] = $current->name;
                $current = $foldersById[$current->parentNodeId] ?? null;
                $depth++;
            }
            if ($current === null) {
                continue;
            }
            $paths[$folderId] = implode('/', array_reverse($segments));
        }
        return $paths;
    }

    /**
     * Adds a space's trashed files and folders (C5 items) with their original folder
     *
     * @param array<int, string> $folderPaths {@see buildFolderPaths()}
     */
    public function addNodeEntries(DriveTrashEntries $driveTrashEntries, DriveTrashArea $driveTrashArea, DriveNodeListItems $trashedItems, array $folderPaths): void
    {
        foreach ($trashedItems->getElements() as $trashedItem) {
            $driveTrashEntry = $this->buildEntryOfArea($driveTrashArea);
            $driveTrashEntry->kind = DriveTrashEntry::KIND_NODE;
            $driveTrashEntry->id = $trashedItem->id;
            $driveTrashEntry->driveNodeId = $trashedItem->id;
            $driveTrashEntry->name = $trashedItem->name;
            $driveTrashEntry->nodeType = $trashedItem->nodeType;
            $driveTrashEntry->extension = $trashedItem->extension;
            $driveTrashEntry->family = $trashedItem->family;
            $driveTrashEntry->contentType = $trashedItem->contentType;
            $driveTrashEntry->sizeBytes = $trashedItem->sizeBytes;
            $driveTrashEntry->originFolderNodeId = $trashedItem->parentNodeId;
            $this->applyOriginFolder($driveTrashEntry, $trashedItem, $folderPaths);
            $driveTrashEntry->trashedAt = $trashedItem->trashedAt;
            $driveTrashEntry->trashedByPrincipalKey = $trashedItem->trashedByPrincipalKey;
            $driveTrashEntry->trashedByName = $trashedItem->trashedByName;
            $driveTrashEntry->purgeAfter = $trashedItem->purgeAfter;
            $driveTrashEntry->origin = $trashedItem->origin;
            $driveTrashEntry->currentVersionOrigin = $trashedItem->currentVersionOrigin;
            $driveTrashEntries->add($driveTrashEntry);
            $driveTrashArea->entryCount++;
        }
    }

    /** Adds a space's versions in the trash on their own (D8); their original place is their file */
    public function addVersionEntries(DriveTrashEntries $driveTrashEntries, DriveTrashArea $driveTrashArea, DriveTrashedVersions $trashedVersions): void
    {
        foreach ($trashedVersions->getElements() as $trashedVersion) {
            $driveTrashEntry = $this->buildEntryOfArea($driveTrashArea);
            $driveTrashEntry->kind = DriveTrashEntry::KIND_VERSION;
            $driveTrashEntry->id = $trashedVersion->id;
            $driveTrashEntry->driveNodeId = $trashedVersion->driveNodeId;
            $driveTrashEntry->name = (string)($trashedVersion->fileName ?? '');
            $driveTrashEntry->nodeType = DriveNode::NODE_TYPE_FILE;
            $extensionPosition = strrpos($driveTrashEntry->name, '.');
            $driveTrashEntry->extension = $extensionPosition !== false && $extensionPosition > 0 ? strtolower(substr($driveTrashEntry->name, $extensionPosition + 1)) : '';
            $driveTrashEntry->contentType = $trashedVersion->contentType;
            $driveTrashEntry->sizeBytes = $trashedVersion->sizeBytes;
            $driveTrashEntry->versionNumber = $trashedVersion->versionNumber;
            $driveTrashEntry->versionCreatedAt = $trashedVersion->versionCreatedAt;
            $driveTrashEntry->originPath = (string)($trashedVersion->filePath ?? '');
            $driveTrashEntry->trashedAt = $trashedVersion->trashedAt;
            $driveTrashEntry->trashedByPrincipalKey = $trashedVersion->trashedByPrincipalKey;
            $driveTrashEntry->trashedByName = $trashedVersion->trashedByName;
            $driveTrashEntry->purgeAfter = $trashedVersion->purgeAfter;
            $driveTrashEntries->add($driveTrashEntry);
            $driveTrashArea->entryCount++;
        }
    }

    /**
     * The drive service's answer over spaces (C20) into the host's areas: the count of the whole trash and the cut
     * mark; names, groups, rights and retention stay the host's (its labels, its hidden spaces left out)
     */
    public function mergeServiceAreas(DriveTrashAreas $hostAreas, DriveTrashAreas $serviceAreas): void
    {
        foreach ($serviceAreas->getElements() as $serviceArea) {
            $hostArea = $hostAreas->getByUniqueKey(DriveTrashArea::uniqueKeyStatic((string)$serviceArea->driveSpaceId));
            if ($hostArea instanceof DriveTrashArea) {
                $hostArea->entryCount = $serviceArea->entryCount;
                $hostArea->isCut = $serviceArea->isCut;
            }
        }
    }

    /**
     * The drive service's entries (C20) as the host lists them: only those of the host's areas (a space the host hides
     * never shows), named by the host's label, in the service's order
     */
    public function labelServiceEntries(DriveTrashEntries $serviceEntries, DriveTrashAreas $hostAreas): DriveTrashEntries
    {
        $labelledEntries = new DriveTrashEntries();
        foreach ($serviceEntries->getElements() as $serviceEntry) {
            $hostArea = $hostAreas->getByUniqueKey(DriveTrashArea::uniqueKeyStatic((string)$serviceEntry->driveSpaceId));
            if (!$hostArea instanceof DriveTrashArea) {
                continue;
            }
            $serviceEntry->spaceDisplayName = $hostArea->displayName;
            $labelledEntries->add($serviceEntry);
        }
        return $labelledEntries;
    }

    /** Most recently trashed first; the same moment by space, then kind and id (a stable order) */
    public function sortEntries(DriveTrashEntries $driveTrashEntries): DriveTrashEntries
    {
        $elements = $driveTrashEntries->getElements();
        usort($elements, static::compareEntries(...));
        $sortedEntries = new DriveTrashEntries();
        foreach ($elements as $element) {
            $sortedEntries->add($element);
        }
        return $sortedEntries;
    }

    /** The order of {@see sortEntries()}: most recently trashed first, then space, kind, id */
    public static function compareEntries(DriveTrashEntry $firstEntry, DriveTrashEntry $secondEntry): int
    {
        $firstTime = $firstEntry->trashedAt?->getTimestamp() ?? 0;
        $secondTime = $secondEntry->trashedAt?->getTimestamp() ?? 0;
        return [$secondTime, $firstEntry->driveSpaceId, $firstEntry->kind, $secondEntry->id]
            <=> [$firstTime, $secondEntry->driveSpaceId, $secondEntry->kind, $firstEntry->id];
    }

    protected function buildEntryOfArea(DriveTrashArea $driveTrashArea): DriveTrashEntry
    {
        $driveTrashEntry = new DriveTrashEntry();
        $driveTrashEntry->driveSpaceId = $driveTrashArea->driveSpaceId;
        $driveTrashEntry->spaceDisplayName = $driveTrashArea->displayName;
        $driveTrashEntry->canRestore = $driveTrashArea->canRestore;
        $driveTrashEntry->canPurge = $driveTrashArea->canEmpty;
        return $driveTrashEntry;
    }

    /** @param array<int, string> $folderPaths */
    protected function applyOriginFolder(DriveTrashEntry $driveTrashEntry, DriveNodeListItem $trashedItem, array $folderPaths): void
    {
        $parentNodeId = $trashedItem->parentNodeId;
        if ($parentNodeId !== null && array_key_exists($parentNodeId, $folderPaths)) {
            $driveTrashEntry->originPath = $folderPaths[$parentNodeId];
            return;
        }
        // the folder is gone or in the trash itself: the service restores into the space's root
        $driveTrashEntry->isOriginFolderGone = true;
        $driveTrashEntry->originPath = '';
    }
}
