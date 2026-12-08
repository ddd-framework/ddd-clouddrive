<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\AI\Conversations\Widgets;

use DDD\Domain\AI\Entities\Conversations\Widgets\ConversationWidget;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalItems;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodes;

/**
 * A drive folder the owner browses beside the chat: the renderer shows a card and opens the folder in the canvas (a
 * small file manager: walk into folders, preview and download files, and — by the viewer's own rights on the space —
 * upload, rename, move and trash). The block names the folder (`reference`: our node `drive/<id>` with `driveNodeId`,
 * or a folder of a connected drive `external/<id>` with `externalItemId`); everything the canvas shows is read under
 * the viewer's rights, so a viewer without the read right sees "not available". Written by `showDriveFolder`.
 *
 * The card's facts are read once when the tool builds the block, from the first listing page only
 * ({@see MAX_LISTED_ENTRIES}): the counts of files and folders, the files' size, whether the folder holds more
 * (`hasMoreEntries`: the counts are a lower bound) and up to {@see MAX_THUMBNAILS} files for its thumbnail row,
 * pictures first. A block written before these fields renders as before (none of them is required).
 */
class DriveFolderConversationWidget extends ConversationWidget
{
    public const string WIDGET_TYPE = 'DriveFolder';

    public const string SUMMARY = 'A drive folder the owner browses in the canvas beside the chat (files with preview, download and, by their rights, upload, rename, move, trash).';

    public const string WHEN_TO_USE = 'The owner should look through a folder, pick files from it or tidy it themselves: call showDriveFolder; never list a folder as text when the owner wants to work in it.';

    public const string OWNER_CONTROL = 'one card that opens the folder in the canvas';

    public const bool READS_WIDGET_SELF_HYDRATION_KEY = true;

    /** @var int How many files the card's thumbnail row shows at most */
    public const int MAX_THUMBNAILS = 4;

    /** @var int How many entries of the folder the tool reads for the card (one listing page; more = `hasMoreEntries`) */
    public const int MAX_LISTED_ENTRIES = 50;

    /** @var int The drive space of the folder (for a connected drive its EXTERNAL space) */
    public int $driveSpaceId = 0;

    /** @var int|null The folder's node of our drive (a space's root folder is a node too); null for a connected drive */
    public ?int $driveNodeId = null;

    /** @var int|null The folder's item of a connected drive (`external/<id>`); null for our drive */
    public ?int $externalItemId = null;

    /** @var string|null The folder's reference: `drive/<driveNodeId>` or `external/<externalItemId>` */
    public ?string $reference = null;

    /** @var string|null The folder's name; null for a space's root folder */
    public ?string $name = null;

    /** @var string|null The folder's path in its space (`/` for the root), for the card's second line */
    public ?string $path = null;

    /** @var string|null The space's title, for the card's second line */
    public ?string $spaceTitle = null;

    /** @var string|null The card's headline instead of the folder's name (at most 160 characters) */
    public ?string $title = null;

    /** @var string|null The host's deep link to the folder (`CloudDrive.settings.adminLinkTemplate`); null without a template */
    public ?string $adminLink = null;

    /** @var int|null The files on the folder's first listing page (direct content only) */
    public ?int $fileCount = null;

    /** @var int|null The folders on the folder's first listing page (direct content only) */
    public ?int $folderCount = null;

    /** @var int|null The sizes of those files added up */
    public ?int $filesSizeBytes = null;

    /** @var bool|null The folder holds more than its first listing page: the counts are a lower bound */
    public ?bool $hasMoreEntries = null;

    /** @var DriveFolderThumbnails|null The card's thumbnail row: at most {@see MAX_THUMBNAILS} files, pictures first */
    public ?DriveFolderThumbnails $thumbnails = null;

    /**
     * Sets the card's facts from the folder's first listing page: `$listedFiles` are its files in the listing's order
     * (the thumbnail candidates), `$hasMoreEntries` whether the listing went on
     */
    public function applyFolderContents(int $folderCount, DriveFolderThumbnails $listedFiles, int $filesSizeBytes, bool $hasMoreEntries): void
    {
        $this->folderCount = $folderCount;
        $this->fileCount = $listedFiles->count();
        $this->filesSizeBytes = $filesSizeBytes;
        $this->hasMoreEntries = $hasMoreEntries;
        $this->thumbnails = DriveFolderThumbnails::selectPicturesFirst($listedFiles, static::MAX_THUMBNAILS);
    }

    /**
     * The card's facts from the first listing page of a folder of our drive (`$listedNodes`, at most
     * {@see MAX_LISTED_ENTRIES} of them count; one more node means the folder holds more). Only released files are
     * picture candidates (a file waiting for its scan has no thumbnail).
     */
    public function applyFolderContentsOfDriveNodes(DriveNodes $listedNodes): void
    {
        $folderCount = 0;
        $filesSizeBytes = 0;
        $listedFiles = new DriveFolderThumbnails();
        $nodes = array_values($listedNodes->getElements());
        foreach (array_slice($nodes, 0, static::MAX_LISTED_ENTRIES) as $driveNode) {
            if ($driveNode->isFolder()) {
                $folderCount++;
                continue;
            }
            $filesSizeBytes += (int)($driveNode->sizeBytes ?? 0);
            $driveFolderThumbnail = DriveFolderThumbnail::of($driveNode->buildReference(), (string)$driveNode->name, $driveNode->contentType, $driveNode->currentVersionId !== null);
            $listedFiles->add($driveFolderThumbnail);
        }
        $this->applyFolderContents($folderCount, $listedFiles, $filesSizeBytes, count($nodes) > static::MAX_LISTED_ENTRIES);
    }

    /**
     * The card's facts from the listing of a folder of a connected drive (`$listedItems`, the first
     * {@see MAX_LISTED_ENTRIES} count). Names are the provider's: a control, text-direction or invisible character is
     * written as `<U+202E>`.
     */
    public function applyFolderContentsOfExternalItems(DriveExternalItems $listedItems): void
    {
        $folderCount = 0;
        $filesSizeBytes = 0;
        $listedFiles = new DriveFolderThumbnails();
        $items = array_values($listedItems->getElements());
        foreach (array_slice($items, 0, static::MAX_LISTED_ENTRIES) as $driveExternalItem) {
            if ($driveExternalItem->isFolder()) {
                $folderCount++;
                continue;
            }
            $filesSizeBytes += (int)($driveExternalItem->sizeBytes ?? 0);
            $driveFolderThumbnail = DriveFolderThumbnail::of($driveExternalItem->buildReference(), DriveNode::escapeUnsafeNameCharacters((string)$driveExternalItem->displayName), $driveExternalItem->mimeType);
            $listedFiles->add($driveFolderThumbnail);
        }
        $this->applyFolderContents($folderCount, $listedFiles, $filesSizeBytes, count($items) > static::MAX_LISTED_ENTRIES);
    }

    protected function getWidgetFields(): array
    {
        return static::withoutNullWidgetFields([
            'driveSpaceId' => $this->driveSpaceId,
            'driveNodeId' => $this->driveNodeId,
            'externalItemId' => $this->externalItemId,
            'reference' => $this->reference,
            'name' => $this->name,
            'path' => $this->path,
            'spaceTitle' => $this->spaceTitle,
            'title' => $this->title,
            'adminLink' => $this->adminLink,
            'fileCount' => $this->fileCount,
            'folderCount' => $this->folderCount,
            'filesSizeBytes' => $this->filesSizeBytes,
            'hasMoreEntries' => $this->hasMoreEntries,
            'thumbnails' => $this->thumbnails?->toWidgetField(),
        ]);
    }
}
