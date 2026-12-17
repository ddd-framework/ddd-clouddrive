<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\AI\External;

use DDD\Domain\AI\Entities\Connections\Adapters\AgentConnectionDocumentRead;
use DDD\Domain\AI\Entities\Connections\Adapters\AgentConnectionDriveDownload;
use DDD\Domain\AI\Entities\Connections\Adapters\AgentConnectionDriveItem;
use DDD\Domain\AI\Entities\Connections\Adapters\AgentConnectionDriveItems;
use DDD\Domain\AI\Entities\Connections\AgentConnectionAction;
use DDD\Domain\AI\Entities\Connections\AgentConnectionPermission;
use DDD\Domain\AI\Entities\Connections\AgentConnectionProviderCall;
use DDD\Domain\AI\Entities\Drives\AgentDriveFileContent;
use DDD\Domain\AI\Exceptions\Connections\AgentConnectionRefusedException;
use DDD\Domain\AI\Libs\Connections\AgentConnectionDriveReach;
use DDD\Domain\AI\Libs\Connections\AgentConnectionRootedDriveCall;
use DDD\Domain\AI\Services\Connections\AgentConnectionDriveScopeService;
use DDD\Domain\AI\Services\Connections\AgentConnectionOperation;
use DDD\Domain\AI\Services\Connections\AgentConnectionOperationsService;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalFolderNames;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalItem;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalSpaceFacts;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalItems;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalMaterialization;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalRendition;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalRenditions;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Exceptions\DriveExternalContentNotReleasedException;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceNotFoundException;
use DDD\Domain\CloudDrive\Services\External\DriveExternalItemsService;
use DDD\Domain\CloudDrive\Services\External\DriveExternalRenditionsService;
use DDD\Domain\Base\Entities\Entity;
use DDD\Domain\Base\Entities\EntitySet;
use DDD\Domain\Base\Repo\DB\DBEntitySet;
use DDD\Domain\Base\Repo\DB\Doctrine\DoctrineQueryBuilder;
use DDD\Infrastructure\Base\DateTime\DateTime;
use DDD\Infrastructure\Cache\Cache;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\NotFoundException;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Throwable;

/**
 * The content of an EXTERNAL space ({@see ExternalDriveSpacesService}): the metadata mirror (surrogate ids for the
 * sandbox runner, unique filesystem names per folder, the provider's revision) and materialised bytes. Every provider call runs through the AgentConnections gate (level READ, the roots of the
 * acting account's reach, the audit) with the connection's own token; bytes pass the drive service's intake (K9, F3,
 * K11: type policy, malware scan) into a blob of the space before anything serves them
 * ({@see ExternalDriveBlobsService}); a rendition row keeps the blob's id and reads its bytes by K12. Native documents appear as read-only views:
 * `Name.gdoc.md` (structured read), `Name.gsheet.csv` (first sheet), `Name.gslides.md`.
 */
class ExternalDriveContentService extends Service
{
    /** @var int a folder listing older than this is fetched again */
    public const int FOLDER_REFRESH_SECONDS = 120;

    public const int MAXIMUM_FOLDER_ITEMS = 2000;

    /** After how many seconds a caller asks again for content whose malware scan still runs (a scan takes seconds to a minute) */
    public const int CONTENT_SCAN_RETRY_AFTER_SECONDS = 3;

    /**
     * @var string Setting: a connected drive's file is shown (preview, rendition, content route) without our malware
     * scan while it is at most {@see SETTING_SKIP_MALWARE_SCAN_FOR_VIEWING_UP_TO_BYTES} large (the provider scans
     * those). false = every view waits for our scan, as before. Default true
     */
    public const string SETTING_SKIP_MALWARE_SCAN_FOR_VIEWING = 'CloudDrive.settings.connectedDriveViewing.skipMalwareScan';

    /** @var string Setting: the largest file shown without our malware scan, in bytes (Google Drive scans files up to 100 MB) */
    public const string SETTING_SKIP_MALWARE_SCAN_FOR_VIEWING_UP_TO_BYTES = 'CloudDrive.settings.connectedDriveViewing.skipMalwareScanUpToBytes';

    public const int DEFAULT_SKIP_MALWARE_SCAN_FOR_VIEWING_UP_TO_BYTES = 104857600;

    /**
     * How long the intake of bytes shown without our scan may wait for the type check (a drive service that runs its
     * ingest in a queue; the scan is not waited for, there is none). Past it the view answers PENDING as before
     */
    public const int UNSCANNED_VIEW_INGEST_WAIT_SECONDS = 5;

    /**
     * @var string Setting: the first view of a file larger than this (its size from the provider) fetches its bytes
     * after the response ({@see findOrDeferViewMaterialization()}): the route answers PENDING at once instead of after
     * the whole download and intake. 0 = never deferred. Default {@see DEFAULT_DEFER_VIEW_FETCH_ABOVE_BYTES}
     */
    public const string SETTING_DEFER_VIEW_FETCH_ABOVE_BYTES = 'CloudDrive.settings.connectedDriveViewing.deferFetchAboveBytes';

    public const int DEFAULT_DEFER_VIEW_FETCH_ABOVE_BYTES = 8388608;

    /** How long a fetch started after a response counts as running: a later call within it starts none of its own */
    public const int DEFERRED_VIEW_FETCH_SECONDS = 300;

    /** After how many seconds a caller asks again while a deferred fetch runs */
    public const int DEFERRED_VIEW_FETCH_RETRY_AFTER_SECONDS = 3;

    /** The cache key prefix of the marks of deferred fetches (running, failed) */
    public const string DEFERRED_VIEW_FETCH_CACHE_KEY_PREFIX = 'clouddrive.externalViewFetch.';

    /** The mark of a deferred fetch that runs */
    public const string DEFERRED_VIEW_FETCH_RUNNING = 'RUNNING';

    /** The mark of a deferred fetch that failed: the next call fetches in its request and answers the error itself */
    public const string DEFERRED_VIEW_FETCH_FAILED = 'FAILED';

        public const int MAXIMUM_READ_CHARACTERS = 200000;

    /** @var string What the mirror row of a space's root holds as its type when the root is a shared drive (never a provider type) */
    public const string SHARED_DRIVE_ROOT_MIME_TYPE = 'application/x.external-drive-root.shared-drive';

    /** @var string The root's type when the root is the connected account's own drive (Google "My Drive") */
    public const string MY_DRIVE_ROOT_MIME_TYPE = 'application/x.external-drive-root.my-drive';

    /** @var string The root's type when the root is a folder someone else shared with the connected account */
    public const string SHARED_FOLDER_ROOT_MIME_TYPE = 'application/x.external-drive-root.shared-folder';

    /** @var string The root's type when the root is a folder of the connected account's own drive */
    public const string OWN_FOLDER_ROOT_MIME_TYPE = 'application/x.external-drive-root.own-folder';

    /** @var string The provider's folder type: on a root's mirror row only from before the root kinds were kept */
    public const string PROVIDER_FOLDER_MIME_TYPE = 'application/vnd.google-apps.folder';

    /** @var array<string, string> The root kind of the facts by the root's type on its mirror row */
    public const array ROOT_KIND_BY_ROOT_MIME_TYPE = [
        self::SHARED_DRIVE_ROOT_MIME_TYPE => DriveExternalSpaceFacts::ROOT_KIND_SHARED_DRIVE,
        self::MY_DRIVE_ROOT_MIME_TYPE => DriveExternalSpaceFacts::ROOT_KIND_MY_DRIVE,
        self::SHARED_FOLDER_ROOT_MIME_TYPE => DriveExternalSpaceFacts::ROOT_KIND_SHARED_FOLDER,
        self::OWN_FOLDER_ROOT_MIME_TYPE => DriveExternalSpaceFacts::ROOT_KIND_FOLDER,
    ];

    /**
     * The type a root's mirror row keeps: what kind of place the root is (shared drive, own drive, folder shared with
     * the account, own folder); the provider's type for a root that is no folder. A folder whose owner the provider
     * does not name is an own folder.
     */
    public static function buildRootMimeType(AgentConnectionDriveItem $driveItem): string
    {
        return match (true) {
            $driveItem->isSharedDriveRoot() => static::SHARED_DRIVE_ROOT_MIME_TYPE,
            $driveItem->isMyDriveRoot() => static::MY_DRIVE_ROOT_MIME_TYPE,
            $driveItem->isFolderSharedWithConnectedAccount() => static::SHARED_FOLDER_ROOT_MIME_TYPE,
            $driveItem->isFolder() => static::OWN_FOLDER_ROOT_MIME_TYPE,
            default => mb_substr($driveItem->mimeType, 0, 255),
        };
    }

    /**
     * Whether a root's mirror row holds the provider's facts of the root: never read (no type), or read before the root
     * kinds were kept (the provider's folder type), means the root is read at the provider again once.
     */
    public static function hasCurrentRootFacts(DriveExternalItem $rootItem): bool
    {
        $mimeType = $rootItem->mimeType ?? null;
        return $mimeType !== null && $mimeType !== static::PROVIDER_FOLDER_MIME_TYPE;
    }

    /** The root kind of the facts (SHARED_DRIVE, MY_DRIVE, SHARED_FOLDER, FOLDER) from the type of the root's mirror row */
    public static function findRootKindOfRootItem(DriveExternalItem $rootItem): string
    {
        return static::ROOT_KIND_BY_ROOT_MIME_TYPE[(string)($rootItem->mimeType ?? '')] ?? DriveExternalSpaceFacts::ROOT_KIND_FOLDER;
    }

    public const string PDF_CONTENT_TYPE = 'application/pdf';

    /** @var array<string, string> the view suffix of a native document in listings and the sandbox */
    public const array VIEW_SUFFIX_BY_KIND = [
        AgentConnectionDriveItem::KIND_GOOGLE_DOC => '.gdoc.md',
        AgentConnectionDriveItem::KIND_GOOGLE_SHEET => '.gsheet.csv',
        AgentConnectionDriveItem::KIND_GOOGLE_SLIDES => '.gslides.md',
    ];

    /** The children of a folder of the space (`''` = its root), fetched again when the mirror is older than the refresh time */
    public function listFolder(DriveSpace $driveSpace, AgentConnectionDriveReach $driveReach, string $folderPath, int $actingAccountId): DriveExternalItems
    {
        $folderItem = $folderPath === '' ? $this->findOrCreateRootItem($driveSpace) : $this->requireItemByPath($driveSpace, $driveReach, $folderPath, $actingAccountId);
        if (!$folderItem->isFolder()) {
            $singleItem = DriveExternalItems::newInstance();
            $singleItem->add($folderItem);
            return $singleItem;
        }
        $children = $this->findChildren($driveSpace, (string)$folderItem->providerItemId);
        $syncedAt = $folderItem->syncedAt?->getTimestamp() ?? 0;
        if ($syncedAt < (new DateTime())->getTimestamp() - static::FOLDER_REFRESH_SECONDS) {
            $children = $this->refreshFolder($driveSpace, $driveReach, $folderItem, $actingAccountId);
        }
        return $children;
    }

    /** The item at a path below the space root; the folders on the way are fetched when the mirror does not know them yet */
    public function requireItemByPath(DriveSpace $driveSpace, AgentConnectionDriveReach $driveReach, string $path, int $actingAccountId): DriveExternalItem
    {
        $currentItem = $this->findOrCreateRootItem($driveSpace);
        foreach (array_values(array_filter(explode('/', trim($path, '/')), 'strlen')) as $segment) {
            if (!$currentItem->isFolder()) {
                throw new NotFoundException(sprintf('"%s" does not exist in the external drive.', $path));
            }
            $childItem = $this->findChildByFilesystemName($driveSpace, (string)$currentItem->providerItemId, $segment);
            if ($childItem === null && $currentItem->syncedAt === null) {
                $this->refreshFolder($driveSpace, $driveReach, $currentItem, $actingAccountId);
                $childItem = $this->findChildByFilesystemName($driveSpace, (string)$currentItem->providerItemId, $segment);
            }
            if ($childItem === null) {
                throw new NotFoundException(sprintf('"%s" does not exist in the external drive (or is outside the released folders).', $path));
            }
            $currentItem = $childItem;
        }
        return $currentItem;
    }

    /**
     * The mirror row of an item of the space: metadata as of the last listing, no proof that the item still lies
     * inside the roots. Content is only ever read through {@see materialize()}, which proves it first
     * ({@see refreshItem()}).
     */
    /** The space of a mirror item (rights not applied: the caller proves the reach of that space); null when unknown */
    public function findSpaceIdOfItem(int $driveExternalItemId): ?int
    {
        $driveExternalItem = $this->findItemWithoutRights($driveExternalItemId);
        return $driveExternalItem instanceof DriveExternalItem && $driveExternalItem->driveSpaceId !== null ? (int)$driveExternalItem->driveSpaceId : null;
    }

    public function findItemById(DriveSpace $driveSpace, int $driveExternalItemId): ?DriveExternalItem
    {
        $driveExternalItem = $this->findItemWithoutRights($driveExternalItemId);
        return $driveExternalItem instanceof DriveExternalItem && (int)$driveExternalItem->driveSpaceId === (int)$driveSpace->id ? $driveExternalItem : null;
    }

    /**
     * The item as the provider holds it now, proved inside the roots of the reach (a walk to a root, through the
     * gate), with its mirror row brought up to date. Null when it is gone, trashed, outside the roots or no longer
     * below a folder this space knows: its mirror rows are dropped then (never the space's root), so nothing serves a
     * cached copy of it.
     *
     * @throws AgentConnectionRefusedException when the gate refuses the read (level, stage, a connection not usable)
     */
    public function refreshItem(DriveSpace $driveSpace, AgentConnectionDriveReach $driveReach, DriveExternalItem $driveExternalItem, int $actingAccountId): ?DriveExternalItem
    {
        $providerItemId = (string)$driveExternalItem->providerItemId;
        /** @var AgentConnectionOperationsService $agentConnectionOperationsService */
        $agentConnectionOperationsService = DDDService::instance()->getService(AgentConnectionOperationsService::class);
        /** @var AgentConnectionDriveItem|null $driveItem */
        $driveItem = $agentConnectionOperationsService->runRead(
            $this->buildReadOperation($driveReach, $actingAccountId, AgentConnectionAction::OPERATION_READ, 'drive.checkItem'),
            AgentConnectionProviderCall::of($this, 'findProviderItemInsideRoots', $driveReach, $providerItemId),
            $providerItemId
        );
        $isRootItem = ($driveExternalItem->parentProviderItemId ?? null) === null;
        if ($driveItem === null) {
            if (!$isRootItem) {
                $this->deleteMirrorSubtree($driveSpace, $driveExternalItem);
            }
            return null;
        }
        if ($isRootItem) {
            return $this->storeRootFacts($driveExternalItem, $driveItem);
        }
        $parentItem = null;
        foreach ($driveItem->parentIds as $parentProviderItemId) {
            $candidateParentItem = $this->findItemByProviderId($driveSpace, (string)$parentProviderItemId);
            if ($candidateParentItem !== null && $candidateParentItem->isFolder()) {
                $parentItem = $candidateParentItem;
                break;
            }
        }
        if ($parentItem === null) {
            // moved to a folder this space does not know: it is found again where it lies now (a listing, a search)
            $this->deleteMirrorSubtree($driveSpace, $driveExternalItem);
            return null;
        }
        $hasMoved = (string)$driveExternalItem->parentProviderItemId !== (string)$parentItem->providerItemId;
        $refreshedItem = $this->mirrorItemBelow($driveSpace, $driveItem, $parentItem);
        if ($hasMoved && $refreshedItem->isFolder()) {
            $this->forgetFolderListing($driveSpace, $refreshedItem);
        }
        return $refreshedItem;
    }

    /**
     * {@see refreshItem()}, or not found.
     *
     * @throws NotFoundException
     */
    public function requireItemInsideRoots(DriveSpace $driveSpace, AgentConnectionDriveReach $driveReach, DriveExternalItem $driveExternalItem, int $actingAccountId): DriveExternalItem
    {
        $displayName = (string)$driveExternalItem->displayName;
        $refreshedItem = $this->refreshItem($driveSpace, $driveReach, $driveExternalItem, $actingAccountId);
        if ($refreshedItem === null) {
            throw new NotFoundException(sprintf('"%s" no longer lies inside the released folders of this drive.', $displayName));
        }
        return $refreshedItem;
    }

    /**
     * The provider's item when it exists, is not trashed and lies inside the roots of the reach; null otherwise. The
     * provider call of {@see refreshItem()}: it runs only inside the gate.
     *
     * @throws AgentConnectionRefusedException when the reach has no roots
     */
    public function findProviderItemInsideRoots(AgentConnectionDriveReach $driveReach, string $providerItemId): ?AgentConnectionDriveItem
    {
        /** @var AgentConnectionDriveScopeService $agentConnectionDriveScopeService */
        $agentConnectionDriveScopeService = DDDService::instance()->getService(AgentConnectionDriveScopeService::class);
        $agentConnectionDriveScopeService->requireRootIds($driveReach->agentConnection, $driveReach->agentConnectionAccess);
        try {
            $driveItem = $driveReach->driveAdapter->getDriveItem($providerItemId);
        } catch (AgentConnectionRefusedException) {
            // the provider no longer shows the item to this token (deleted, unshared): it is gone for the mirror
            return null;
        }
        if ($driveItem->isTrashed) {
            return null;
        }
        return $agentConnectionDriveScopeService->isInsideRoots($driveReach->driveAdapter, $driveReach->agentConnection, $driveReach->agentConnectionAccess, $driveItem) ? $driveItem : null;
    }

    /**
     * One provider item into the mirror below a folder of the space (a search hit, the result of a write): its
     * filesystem name stays unique among the folder's rows.
     */
    public function mirrorItemBelow(DriveSpace $driveSpace, AgentConnectionDriveItem $driveItem, DriveExternalItem $parentItem): DriveExternalItem
    {
        $folderNames = DriveExternalFolderNames::newInstance();
        foreach ($this->findChildren($driveSpace, (string)$parentItem->providerItemId)->getElements() as $siblingItem) {
            if ((string)$siblingItem->providerItemId !== $driveItem->itemId) {
                $folderNames->take((string)$siblingItem->filesystemName);
            }
        }
        return $this->upsertMirrorItem($driveSpace, $driveItem, $parentItem, $folderNames);
    }

    /**
     * A provider item inside the roots (a search hit) into the mirror together with the folders above it that the
     * mirror does not know yet, so it has an id and a path. Every folder on the way is read through the gate (proved
     * inside the roots). Null when no folder of this space is met within {@see AgentConnectionDriveScopeService::MAXIMUM_ANCESTRY_DEPTH}.
     *
     * @throws AgentConnectionRefusedException
     */
    public function mirrorItemWithAncestors(DriveSpace $driveSpace, AgentConnectionDriveReach $driveReach, AgentConnectionDriveItem $driveItem, int $actingAccountId): ?DriveExternalItem
    {
        $rootItem = $this->findOrCreateRootItem($driveSpace);
        if ($driveItem->itemId === (string)$rootItem->providerItemId) {
            return $rootItem;
        }
        /** @var AgentConnectionDriveItem[] $itemsBelowAnchor the hit last, its unknown folders before it */
        $itemsBelowAnchor = [$driveItem];
        $currentItem = $driveItem;
        $anchorItem = null;
        for ($depth = 0; $depth < AgentConnectionDriveScopeService::MAXIMUM_ANCESTRY_DEPTH; $depth++) {
            foreach ($currentItem->parentIds as $parentProviderItemId) {
                $candidateAnchorItem = $this->findItemByProviderId($driveSpace, (string)$parentProviderItemId);
                if ($candidateAnchorItem !== null && $candidateAnchorItem->isFolder()) {
                    $anchorItem = $candidateAnchorItem;
                    break 2;
                }
            }
            $parentProviderItemId = $currentItem->parentIds[0] ?? null;
            if ($parentProviderItemId === null) {
                return null;
            }
            /** @var AgentConnectionDriveItem $currentItem */
            $currentItem = $this->runProviderRead($driveReach, $actingAccountId, AgentConnectionAction::OPERATION_READ, 'drive.readFolderAbove', (string)$parentProviderItemId, $driveReach->driveAdapter, 'getDriveItem', [(string)$parentProviderItemId]);
            array_unshift($itemsBelowAnchor, $currentItem);
        }
        if ($anchorItem === null) {
            return null;
        }
        foreach ($itemsBelowAnchor as $itemBelowAnchor) {
            $anchorItem = $this->mirrorItemBelow($driveSpace, $itemBelowAnchor, $anchorItem);
        }
        return $anchorItem;
    }

    /** Drops what the mirror holds below a folder and marks it as never listed (after a move: paths below it changed) */
    public function forgetFolderListing(DriveSpace $driveSpace, DriveExternalItem $folderItem): void
    {
        foreach ($this->findChildren($driveSpace, (string)$folderItem->providerItemId)->getElements() as $childItem) {
            $this->deleteMirrorSubtree($driveSpace, $childItem);
        }
        $this->storeSyncTime($folderItem, null);
    }

    /** Drops the mirror rows of an item and everything below it (it was trashed or left the space) */
    public function forgetItem(DriveSpace $driveSpace, DriveExternalItem $driveExternalItem): void
    {
        $this->deleteMirrorSubtree($driveSpace, $driveExternalItem);
    }

    /**
     * What the provider says about the space's root, kept on its mirror row: the link, what the token may do there,
     * and what kind of place the root is ({@see buildRootMimeType()}: shared drive, own drive, folder shared with the
     * account, own folder). Name and path stay ours.
     */
    protected function storeRootFacts(DriveExternalItem $rootItem, AgentConnectionDriveItem $driveItem): DriveExternalItem
    {
        $rootItem->mimeType = static::buildRootMimeType($driveItem);
        $rootItem->canEdit = $driveItem->canEdit;
        $rootItem->canComment = $driveItem->canComment;
        $rootItem->canShare = $driveItem->canShare;
        $rootItem->canTrash = false;
        $rootItem->webViewLink = $driveItem->webViewLink;
        $rootItem->modifiedAt = $driveItem->modifiedAt;
        /** @var DriveExternalItem $storedRoot */
        $storedRoot = $this->storeWithoutRights($rootItem);
        return $storedRoot;
    }

    /** Lists a folder at the provider (all pages up to the cap) into the mirror; children that went are dropped */
    public function refreshFolder(DriveSpace $driveSpace, AgentConnectionDriveReach $driveReach, DriveExternalItem $folderItem, int $actingAccountId): DriveExternalItems
    {
        $seenProviderIds = [];
        $folderNames = DriveExternalFolderNames::newInstance();
        $pageToken = null;
        do {
            /** @var AgentConnectionDriveItems $pageItems */
            $pageItems = $this->runProviderRead($driveReach, $actingAccountId, AgentConnectionAction::OPERATION_LIST, 'drive.listFolder', (string)$folderItem->providerItemId, $driveReach->driveAdapter, 'listFolderChildren', [(string)$folderItem->providerItemId, $pageToken, 500]);
            foreach ($pageItems->getElements() as $driveItem) {
                $seenProviderIds[$driveItem->itemId] = true;
                $this->upsertMirrorItem($driveSpace, $driveItem, $folderItem, $folderNames);
            }
            $pageToken = $pageItems->nextPageToken;
        } while ($pageToken !== null && count($seenProviderIds) < static::MAXIMUM_FOLDER_ITEMS);
        $children = DriveExternalItems::newInstance();
        foreach ($this->findChildren($driveSpace, (string)$folderItem->providerItemId)->getElements() as $childItem) {
            if (!isset($seenProviderIds[(string)$childItem->providerItemId])) {
                $this->deleteMirrorSubtree($driveSpace, $childItem);
                continue;
            }
            $children->add($childItem);
        }
        $this->storeSyncTime($folderItem, new DateTime());
        return $children;
    }

    /**
     * The bytes of an item at its current revision in our store: a binary as it is, a native document as its view
     * (markdown or CSV). Cached per item, revision and format; the bytes pass the intake (type policy, malware scan)
     * into a blob of the space and are served only when RELEASED. Before anything is served, cached or not, the item
     * is read at the provider and proved inside the roots of the reach ({@see refreshItem()}): an item moved out of
     * them is never delivered from the cache.
     *
     * @throws DriveExternalContentNotReleasedException a rendition still in its scan, blocked, or not scanned
     * @throws NotFoundException an item that no longer lies inside the roots
     */
    public function materialize(DriveSpace $driveSpace, AgentConnectionDriveReach $driveReach, DriveExternalItem $driveExternalItem, int $actingAccountId): DriveExternalRendition
    {
        return $this->materializeAs($driveSpace, $driveReach, $driveExternalItem, static::findViewFormat($driveExternalItem), $actingAccountId);
    }

    /**
     * The format an item is read as: a binary as it is, a Google Doc or Slides as markdown, a Sheet as CSV.
     *
     * @throws BadRequestException a folder, a native type without a view
     */
    public static function findViewFormat(DriveExternalItem $driveExternalItem): string
    {
        if ($driveExternalItem->isFolder()) {
            throw new BadRequestException('A folder has no content.');
        }
        return match ((string)$driveExternalItem->kind) {
            AgentConnectionDriveItem::KIND_GOOGLE_DOC, AgentConnectionDriveItem::KIND_GOOGLE_SLIDES => DriveExternalRendition::FORMAT_MARKDOWN,
            AgentConnectionDriveItem::KIND_GOOGLE_SHEET => DriveExternalRendition::FORMAT_CSV,
            AgentConnectionDriveItem::KIND_GOOGLE_OTHER => throw new BadRequestException(sprintf('"%s" is a native type without a view here.', $driveExternalItem->displayName)),
            default => DriveExternalRendition::FORMAT_ORIGINAL,
        };
    }

    /**
     * {@see materialize()} in one format: the item's view format, or {@see DriveExternalRendition::FORMAT_PDF} for a
     * Google Doc, Sheet or Slides (the provider's PDF export, the preview and download of a native document). Answers
     * only a released rendition; a rendition still in its scan or refused by the intake throws
     * {@see DriveExternalContentNotReleasedException} (`SCAN_PENDING` with a retry time, or the refusal's code).
     * {@see findOrStartMaterialization()} answers the state instead.
     *
     * @throws BadRequestException a format the item has not
     * @throws DriveExternalContentNotReleasedException a rendition still in its scan, blocked, or not scanned
     * @throws NotFoundException an item that no longer lies inside the roots
     */
    public function materializeAs(DriveSpace $driveSpace, AgentConnectionDriveReach $driveReach, DriveExternalItem $driveExternalItem, string $format, int $actingAccountId): DriveExternalRendition
    {
        $driveExternalMaterialization = $this->findOrStartMaterialization($driveSpace, $driveReach, $driveExternalItem, $format, $actingAccountId);
        if (!$driveExternalMaterialization->isReleased()) {
            throw DriveExternalContentNotReleasedException::forItemAndBlob(
                $driveExternalItem,
                $driveExternalMaterialization->driveBlob,
                isset($driveReach->agentConnection->id) ? (int)$driveReach->agentConnection->id : null,
                static::CONTENT_SCAN_RETRY_AFTER_SECONDS
            );
        }
        return $driveExternalMaterialization->driveExternalRendition;
    }

    /**
     * Where the bytes of an item at its current revision in one format stand ({@see materializeAs()} for the format
     * rules), without waiting for the intake's scan:
     *
     * - a rendition row of the item, revision and format exists: its blob's state is read from the drive service; the
     *   bytes are NOT fetched from the provider again (a repeated open while the scan runs costs no provider download);
     * - none exists (or its blob is gone, its upload failed or it is being purged): the bytes are fetched once, pass
     *   the intake (type policy, malware scan exactly as before) and the rendition row is written at once, whatever
     *   the intake answered (released, still in its scan, blocked), unless the upload failed.
     *
     * The item is read at the provider and proved inside the roots first ({@see refreshItem()}), every time.
     *
     * @throws BadRequestException a folder, a native type without a view, a format the item has not
     * @throws NotFoundException an item that no longer lies inside the roots
     */
    public function findOrStartMaterialization(DriveSpace $driveSpace, AgentConnectionDriveReach $driveReach, DriveExternalItem $driveExternalItem, string $format, int $actingAccountId): DriveExternalMaterialization
    {
        static::requireFormatOfItem($driveExternalItem, $format);
        $driveExternalItem = $this->requireItemInsideRoots($driveSpace, $driveReach, $driveExternalItem, $actingAccountId);
        $keptMaterialization = $this->findKeptMaterialization($driveExternalItem, $format);
        if ($keptMaterialization !== null) {
            return $keptMaterialization;
        }
        $driveDownload = $this->fetchContent($driveReach, $driveExternalItem, $format, $actingAccountId);
        return $this->storeFetchedMaterialization($driveSpace, $driveExternalItem, $format, $driveDownload, true);
    }

    /**
     * {@see findOrStartMaterialization()} for a person who VIEWS the item (the content route's preview and download,
     * the rendition route), never for the agent, the sandbox, a ZIP or a copy. While the setting
     * {@see SETTING_SKIP_MALWARE_SCAN_FOR_VIEWING} is on (default) and the item is at most
     * {@see SETTING_SKIP_MALWARE_SCAN_FOR_VIEWING_UP_TO_BYTES} large (100 MB: the provider scans files up to that size),
     * its bytes pass the intake's type policy WITHOUT our malware scan and are kept under the format's unscanned view
     * format ({@see DriveExternalRendition::buildUnscannedViewFormat()}), so the preview opens without the scan's
     * wait. Bytes our scan already decided in that format keep its verdict (released, or refused); a file above the limit (its size from
     * the provider, else the fetched bytes) and every call with the setting off go through
     * {@see findOrStartMaterialization()}: scanned, PENDING while the scan runs.
     *
     * @throws BadRequestException a folder, a native type without a view, a format the item has not
     * @throws NotFoundException an item that no longer lies inside the roots
     */
    public function findOrStartViewMaterialization(DriveSpace $driveSpace, AgentConnectionDriveReach $driveReach, DriveExternalItem $driveExternalItem, string $format, int $actingAccountId): DriveExternalMaterialization
    {
        if (!$this->isMalwareScanSkippedForViewingOfSize($driveExternalItem->sizeBytes)) {
            return $this->findOrStartMaterialization($driveSpace, $driveReach, $driveExternalItem, $format, $actingAccountId);
        }
        static::requireFormatOfItem($driveExternalItem, $format);
        $driveExternalItem = $this->requireItemInsideRoots($driveSpace, $driveReach, $driveExternalItem, $actingAccountId);
        $scannedMaterialization = $this->findKeptMaterialization($driveExternalItem, $format);
        if ($scannedMaterialization !== null && !$scannedMaterialization->isScanPending()) {
            // released by our scan, or refused by it (malware found, the type policy): its verdict stands
            return $scannedMaterialization;
        }
        $unscannedViewFormat = DriveExternalRendition::buildUnscannedViewFormat($format);
        $unscannedViewMaterialization = $this->findKeptMaterialization($driveExternalItem, $unscannedViewFormat);
        if ($unscannedViewMaterialization !== null) {
            return $unscannedViewMaterialization;
        }
        $driveDownload = $this->fetchContent($driveReach, $driveExternalItem, $format, $actingAccountId);
        if (!$this->isMalwareScanSkippedForViewingOfSize(strlen($driveDownload->content))) {
            // larger than the provider scans (an export whose size the listing did not name): our scan decides
            return $scannedMaterialization ?? $this->storeFetchedMaterialization($driveSpace, $driveExternalItem, $format, $driveDownload, true);
        }
        return $this->storeFetchedMaterialization($driveSpace, $driveExternalItem, $unscannedViewFormat, $driveDownload, false);
    }

    /**
     * {@see findOrStartViewMaterialization()} that never waits for the bytes of a large file: when a fetch is needed
     * and the item is larger than the setting {@see SETTING_DEFER_VIEW_FETCH_ABOVE_BYTES} (8 MB; its size from the
     * provider), the fetch, the intake and the rendition row run AFTER the response (`kernel.terminate`) and this
     * answers null: the caller answers PENDING and the client asks again. A later call finds the row the fetch wrote
     * (released, in its scan, refused: as {@see findOrStartViewMaterialization()} answers it), or null while the fetch
     * still runs (a mark in the cache for {@see DEFERRED_VIEW_FETCH_SECONDS}; no second fetch). A deferred fetch that
     * failed makes the next call fetch in its own request, so its error reaches the caller. A smaller file, a native
     * document (no size from the provider) and a process without a cache fetch in the request as before. The scan
     * rules are those of {@see findOrStartViewMaterialization()}: a file above the scan skip limit is still scanned.
     * Only for a web request whose client asks again (the rendition route).
     *
     * @throws BadRequestException a folder, a native type without a view, a format the item has not
     * @throws NotFoundException an item that no longer lies inside the roots
     */
    public function findOrDeferViewMaterialization(DriveSpace $driveSpace, AgentConnectionDriveReach $driveReach, DriveExternalItem $driveExternalItem, string $format, int $actingAccountId): ?DriveExternalMaterialization
    {
        if (!$this->isViewFetchDeferredOfSize($driveExternalItem->sizeBytes)) {
            return $this->findOrStartViewMaterialization($driveSpace, $driveReach, $driveExternalItem, $format, $actingAccountId);
        }
        static::requireFormatOfItem($driveExternalItem, $format);
        $driveExternalItem = $this->requireItemInsideRoots($driveSpace, $driveReach, $driveExternalItem, $actingAccountId);
        if (!$this->isViewFetchDeferredOfSize($driveExternalItem->sizeBytes)) {
            return $this->findOrStartViewMaterialization($driveSpace, $driveReach, $driveExternalItem, $format, $actingAccountId);
        }
        $keptMaterialization = $this->findKeptViewMaterialization($driveExternalItem, $format);
        if ($keptMaterialization !== null) {
            return $keptMaterialization;
        }
        $deferredViewFetchKey = $this->buildDeferredViewFetchKey($driveExternalItem, $format);
        $deferredViewFetchMark = $this->readCachedValue($deferredViewFetchKey);
        if ($deferredViewFetchMark === static::DEFERRED_VIEW_FETCH_RUNNING) {
            return null;
        }
        if ($deferredViewFetchMark === static::DEFERRED_VIEW_FETCH_FAILED || !$this->storeCachedValue($deferredViewFetchKey, static::DEFERRED_VIEW_FETCH_RUNNING, static::DEFERRED_VIEW_FETCH_SECONDS)) {
            // the fetch after the last response failed (or no cache holds the mark): fetch here, its error is answered
            $this->deleteCachedValue($deferredViewFetchKey);
            return $this->findOrStartViewMaterialization($driveSpace, $driveReach, $driveExternalItem, $format, $actingAccountId);
        }
        $this->runAfterResponse(function () use ($driveSpace, $driveReach, $driveExternalItem, $format, $actingAccountId, $deferredViewFetchKey): void {
            $this->runDeferredViewFetch($driveSpace, $driveReach, $driveExternalItem, $format, $actingAccountId, $deferredViewFetchKey);
        });
        return null;
    }

    /**
     * The fetch {@see findOrDeferViewMaterialization()} started, after the response: {@see findOrStartViewMaterialization()}
     * writes the rendition row; never throws. Its mark is removed when it is done, or set to
     * {@see DEFERRED_VIEW_FETCH_FAILED} on an error (the next call fetches in its own request).
     */
    public function runDeferredViewFetch(DriveSpace $driveSpace, AgentConnectionDriveReach $driveReach, DriveExternalItem $driveExternalItem, string $format, int $actingAccountId, string $deferredViewFetchKey): void
    {
        try {
            $this->findOrStartViewMaterialization($driveSpace, $driveReach, $driveExternalItem, $format, $actingAccountId);
        } catch (Throwable) {
            $this->storeCachedValue($deferredViewFetchKey, static::DEFERRED_VIEW_FETCH_FAILED, static::DEFERRED_VIEW_FETCH_SECONDS);
            return;
        }
        $this->deleteCachedValue($deferredViewFetchKey);
    }

    /**
     * Whether the first view of bytes of this size is fetched after the response (setting
     * {@see SETTING_DEFER_VIEW_FETCH_ABOVE_BYTES}); a size not known is not deferred
     */
    public function isViewFetchDeferredOfSize(?int $sizeBytes): bool
    {
        $deferAboveBytes = Config::getSetting(static::SETTING_DEFER_VIEW_FETCH_ABOVE_BYTES);
        $deferAboveBytes = is_numeric($deferAboveBytes) ? (int)$deferAboveBytes : static::DEFAULT_DEFER_VIEW_FETCH_ABOVE_BYTES;
        return $deferAboveBytes > 0 && $sizeBytes !== null && $sizeBytes > $deferAboveBytes;
    }

    /**
     * What {@see findOrStartViewMaterialization()} answers without a fetch: bytes our scan decided (or, above the scan
     * skip limit, still scans), else the unscanned view row; null when it would fetch
     */
    protected function findKeptViewMaterialization(DriveExternalItem $driveExternalItem, string $format): ?DriveExternalMaterialization
    {
        $scannedMaterialization = $this->findKeptMaterialization($driveExternalItem, $format);
        if (!$this->isMalwareScanSkippedForViewingOfSize($driveExternalItem->sizeBytes)) {
            return $scannedMaterialization;
        }
        if ($scannedMaterialization !== null && !$scannedMaterialization->isScanPending()) {
            return $scannedMaterialization;
        }
        return $this->findKeptMaterialization($driveExternalItem, DriveExternalRendition::buildUnscannedViewFormat($format));
    }

    /** The cache key of the mark of a deferred fetch: item, revision and format */
    protected function buildDeferredViewFetchKey(DriveExternalItem $driveExternalItem, string $format): string
    {
        return static::DEFERRED_VIEW_FETCH_CACHE_KEY_PREFIX . (int)$driveExternalItem->id . '.' . sha1((string)$driveExternalItem->providerRevision) . '.' . $format;
    }

    /**
     * Runs a call after the response: on `kernel.terminate` (the response is sent by then), or at the end of the
     * process without an event dispatcher (the seam a test replaces)
     */
    protected function runAfterResponse(callable $callback): void
    {
        try {
            $eventDispatcher = DDDService::instance()->getService('event_dispatcher');
        } catch (Throwable) {
            $eventDispatcher = null;
        }
        if ($eventDispatcher instanceof EventDispatcherInterface) {
            $eventDispatcher->addListener(KernelEvents::TERMINATE, static function () use ($callback): void {
                $callback();
            });
            return;
        }
        register_shutdown_function($callback);
    }

    /** A mark of a deferred fetch, null when there is none or no cache answers */
    protected function readCachedValue(string $cacheKey): mixed
    {
        try {
            $cachedValue = Cache::instance()->get($cacheKey);
        } catch (Throwable) {
            return null;
        }
        return $cachedValue === false ? null : $cachedValue;
    }

    /** Stores a mark of a deferred fetch; false when no cache takes it */
    protected function storeCachedValue(string $cacheKey, mixed $value, int $ttlSeconds): bool
    {
        try {
            Cache::instance()->set($cacheKey, $value, $ttlSeconds);
        } catch (Throwable) {
            return false;
        }
        return true;
    }

    protected function deleteCachedValue(string $cacheKey): void
    {
        try {
            Cache::instance()->delete($cacheKey);
        } catch (Throwable) {
        }
    }

    /** Whether the setting {@see SETTING_SKIP_MALWARE_SCAN_FOR_VIEWING} is on (default true) */
    public function isMalwareScanSkippedForViewing(): bool
    {
        return Config::getSetting(static::SETTING_SKIP_MALWARE_SCAN_FOR_VIEWING) !== false;
    }

    /** The setting {@see SETTING_SKIP_MALWARE_SCAN_FOR_VIEWING_UP_TO_BYTES} (unset or not positive: 100 MB) */
    public function findMalwareScanSkippedForViewingUpToBytes(): int
    {
        $upToBytes = Config::getSetting(static::SETTING_SKIP_MALWARE_SCAN_FOR_VIEWING_UP_TO_BYTES);
        return is_numeric($upToBytes) && (int)$upToBytes > 0 ? (int)$upToBytes : static::DEFAULT_SKIP_MALWARE_SCAN_FOR_VIEWING_UP_TO_BYTES;
    }

    /** Whether bytes of this size are shown without our malware scan (a size not known yet counts as within the limit) */
    public function isMalwareScanSkippedForViewingOfSize(?int $sizeBytes): bool
    {
        return $this->isMalwareScanSkippedForViewing() && ($sizeBytes === null || $sizeBytes <= $this->findMalwareScanSkippedForViewingUpToBytes());
    }

    /**
     * How long the intake of bytes shown without our scan waits for the type check (K11 `scanWaitSeconds`,
     * {@see UNSCANNED_VIEW_INGEST_WAIT_SECONDS})
     */
    protected function getUnscannedViewIngestWaitSeconds(): int
    {
        return static::UNSCANNED_VIEW_INGEST_WAIT_SECONDS;
    }

    /**
     * @throws BadRequestException a folder, a native type without a view, a format the item has not
     */
    protected static function requireFormatOfItem(DriveExternalItem $driveExternalItem, string $format): void
    {
        $viewFormat = static::findViewFormat($driveExternalItem);
        $isPdfExport = $format === DriveExternalRendition::FORMAT_PDF && $driveExternalItem->isNativeDocument();
        if ($format !== $viewFormat && !$isPdfExport) {
            throw new BadRequestException(sprintf('"%s" has no %s form.', $driveExternalItem->displayName, strtolower($format)));
        }
    }

    /**
     * The stored rendition of the item's revision in a stored format with its blob's state; null when there is none
     * or its blob is gone, its upload failed or it is purged (the row is dropped: the bytes are fetched once more)
     */
    protected function findKeptMaterialization(DriveExternalItem $driveExternalItem, string $storedFormat): ?DriveExternalMaterialization
    {
        $existingRendition = $this->findRendition($driveExternalItem, $storedFormat);
        if ($existingRendition === null) {
            return null;
        }
        $existingBlob = $this->getExternalDriveBlobsService()->findBlob((int)$existingRendition->driveBlobId);
        if ($existingBlob !== null && DriveExternalMaterialization::isBlobKeptAsRendition($existingBlob)) {
            return DriveExternalMaterialization::fromRenditionAndBlob($existingRendition, $existingBlob, false);
        }
        $this->deleteWithoutRights($existingRendition);
        return null;
    }

    /**
     * Fetched bytes through the intake into a blob of the space (scanned, or for viewing only without the malware
     * scan) and the rendition row of the item's revision in `$storedFormat`, written whatever the intake answered
     * unless the upload failed.
     */
    protected function storeFetchedMaterialization(DriveSpace $driveSpace, DriveExternalItem $driveExternalItem, string $storedFormat, AgentConnectionDriveDownload $driveDownload, bool $isScanned): DriveExternalMaterialization
    {
        $isPdfExport = DriveExternalRendition::findBaseFormat($storedFormat) === DriveExternalRendition::FORMAT_PDF && $driveExternalItem->isNativeDocument();
        $renditionFileName = $isPdfExport ? mb_substr((string)$driveExternalItem->displayName, 0, 250) . '.pdf' : (string)$driveExternalItem->filesystemName;
        $content = $driveDownload->content;
        $externalDriveBlobsService = $this->getExternalDriveBlobsService();
        $driveBlob = $isScanned
            ? $externalDriveBlobsService->storeThroughIntake((int)$driveSpace->id, $content, $driveDownload->contentType, $renditionFileName)
            : $externalDriveBlobsService->storeThroughIntakeWithoutMalwareScan((int)$driveSpace->id, $content, $driveDownload->contentType, $renditionFileName, $this->getUnscannedViewIngestWaitSeconds());
        $driveExternalRendition = DriveExternalRendition::newInstance();
        $driveExternalRendition->driveExternalItemId = (int)$driveExternalItem->id;
        $driveExternalRendition->providerRevision = (string)$driveExternalItem->providerRevision;
        $driveExternalRendition->format = $storedFormat;
        $driveExternalRendition->contentType = $driveBlob->contentType;
        $driveExternalRendition->sha256 = $driveBlob->sha256;
        $driveExternalRendition->sizeBytes = strlen($content);
        $driveExternalRendition->driveBlobId = (int)$driveBlob->id;
        $driveExternalRendition->fileName = $renditionFileName;
        if (!DriveExternalMaterialization::isBlobKeptAsRendition($driveBlob)) {
            return DriveExternalMaterialization::fromRenditionAndBlob($driveExternalRendition, $driveBlob, true);
        }
        /** @var DriveExternalRendition $storedRendition */
        $storedRendition = $this->storeWithoutRights($driveExternalRendition);
        return DriveExternalMaterialization::fromRenditionAndBlob($storedRendition, $driveBlob, true);
    }

    /**
     * The bytes of an item at its current revision in `$format` (its view format, {@see findViewFormat()}), fetched from
     * the provider for a copy into one of OUR spaces: the item is read at the provider and proved inside the roots
     * first ({@see requireItemInsideRoots()}), as for every read. The bytes do NOT pass this space's intake and are
     * never stored here or shown: the copy's own ingest in its target decides them (type policy, our scan or the
     * provider's verdict), after the copy's call. Nothing waits for a scan.
     *
     * @throws BadRequestException a folder, a native type without a view, a format the item has not
     * @throws NotFoundException an item that no longer lies inside the roots
     */
    public function fetchContentForCopy(DriveSpace $driveSpace, AgentConnectionDriveReach $driveReach, DriveExternalItem $driveExternalItem, string $format, int $actingAccountId): AgentConnectionDriveDownload
    {
        static::requireFormatOfItem($driveExternalItem, $format);
        $driveExternalItem = $this->requireItemInsideRoots($driveSpace, $driveReach, $driveExternalItem, $actingAccountId);
        return $this->fetchContent($driveReach, $driveExternalItem, $format, $actingAccountId);
    }

    /** The content of an item for the agent's document tools: the native view as text, a binary's released bytes */
    public function readForAgent(DriveSpace $driveSpace, AgentConnectionDriveReach $driveReach, DriveExternalItem $driveExternalItem, int $maximumBytes, int $actingAccountId): AgentDriveFileContent
    {
        $driveExternalRendition = $this->materialize($driveSpace, $driveReach, $driveExternalItem, $actingAccountId);
        if ((int)$driveExternalRendition->sizeBytes > $maximumBytes) {
            throw new BadRequestException(sprintf('"%s" has %d MB; the agent reads documents up to %d MB.', $driveExternalItem->displayName, (int)ceil((int)$driveExternalRendition->sizeBytes / 1048576), intdiv($maximumBytes, 1048576)));
        }
        try {
            $contentBytes = $this->getExternalDriveBlobsService()->readBlobContent((int)$driveExternalRendition->driveBlobId, $maximumBytes);
        } catch (DriveServiceNotFoundException) {
            throw new NotFoundException(sprintf('The stored content of "%s" is missing.', $driveExternalItem->displayName));
        }
        $agentDriveFileContent = AgentDriveFileContent::fromBytes($contentBytes, (string)$driveExternalRendition->fileName, $driveExternalRendition->contentType);
        $agentDriveFileContent->reference = $driveExternalItem->buildReference();
        return $agentDriveFileContent;
    }

    public function findOrCreateRootItem(DriveSpace $driveSpace): DriveExternalItem
    {
        $rootItemId = $this->getSpacesService()->findRootItemIdOfSpace($driveSpace);
        if ($rootItemId === null) {
            throw new NotFoundException('This space is no external drive.');
        }
        $rootItem = $this->findItemByProviderId($driveSpace, $rootItemId);
        if ($rootItem !== null) {
            return $rootItem;
        }
        $rootItem = DriveExternalItem::newInstance();
        $rootItem->driveSpaceId = (int)$driveSpace->id;
        $rootItem->providerItemId = $rootItemId;
        $rootItem->parentProviderItemId = null;
        $rootItem->displayName = (string)$driveSpace->title;
        $rootItem->filesystemName = '';
        $rootItem->path = '';
        $rootItem->kind = AgentConnectionDriveItem::KIND_FOLDER;
        /** @var DriveExternalItem $storedRoot */
        $storedRoot = $this->storeWithoutRights($rootItem);
        return $storedRoot;
    }

    public function findChildren(DriveSpace $driveSpace, string $parentProviderItemId): DriveExternalItems
    {
        $repository = $this->getItemsService()->getEntitySetRepoClassInstance();
        $alias = $repository::getBaseModelAlias();
        $queryBuilder = $repository::createQueryBuilder(true);
        $queryBuilder->andWhere("$alias.driveSpaceId = :driveSpaceId")->setParameter('driveSpaceId', (int)$driveSpace->id)
            ->andWhere("$alias.parentProviderItemId = :parentProviderItemId")->setParameter('parentProviderItemId', $parentProviderItemId)
            ->orderBy("$alias.filesystemName", 'ASC')->setMaxResults(static::MAXIMUM_FOLDER_ITEMS);
        $children = $this->findWithoutRights($repository, $queryBuilder);
        return $children instanceof DriveExternalItems ? $children : DriveExternalItems::newInstance();
    }

    /** Every mirrored item of the space (the sandbox base map), folders first */
    public function findAllItems(DriveSpace $driveSpace, int $maximumItems): DriveExternalItems
    {
        $repository = $this->getItemsService()->getEntitySetRepoClassInstance();
        $alias = $repository::getBaseModelAlias();
        $queryBuilder = $repository::createQueryBuilder(true);
        $queryBuilder->andWhere("$alias.driveSpaceId = :driveSpaceId")->setParameter('driveSpaceId', (int)$driveSpace->id)
            ->andWhere("$alias.parentProviderItemId IS NOT NULL")
            ->orderBy("$alias.path", 'ASC')->setMaxResults($maximumItems);
        $items = $this->findWithoutRights($repository, $queryBuilder);
        return $items instanceof DriveExternalItems ? $items : DriveExternalItems::newInstance();
    }

    /** Every folder the mirror knows of the space, the root included, by path (a folder appears once its parent was listed) */
    public function findKnownFolders(DriveSpace $driveSpace, int $maximumItems): DriveExternalItems
    {
        $repository = $this->getItemsService()->getEntitySetRepoClassInstance();
        $alias = $repository::getBaseModelAlias();
        $queryBuilder = $repository::createQueryBuilder(true);
        $queryBuilder->andWhere("$alias.driveSpaceId = :driveSpaceId")->setParameter('driveSpaceId', (int)$driveSpace->id)
            ->andWhere("$alias.kind = :folderKind")->setParameter('folderKind', AgentConnectionDriveItem::KIND_FOLDER)
            ->orderBy("$alias.path", 'ASC')->setMaxResults($maximumItems);
        $folders = $this->findWithoutRights($repository, $queryBuilder);
        return $folders instanceof DriveExternalItems ? $folders : DriveExternalItems::newInstance();
    }

    /** The renditions that keep a blob (a blob one of them holds is never purged) */
    public function isBlobHeldByRendition(int $driveBlobId): bool
    {
        $repository = $this->getRenditionsService()->getEntitySetRepoClassInstance();
        $alias = $repository::getBaseModelAlias();
        $queryBuilder = $repository::createQueryBuilder(true);
        $queryBuilder->andWhere("$alias.driveBlobId = :driveBlobId")->setParameter('driveBlobId', $driveBlobId)->setMaxResults(1);
        $renditions = $this->findWithoutRights($repository, $queryBuilder);
        return $renditions?->first() instanceof DriveExternalRendition;
    }

    /**
     * Keeps bytes this server already holds as the item's rendition at its current revision (an upload that just
     * became that revision at the provider): nothing is fetched again for its first preview or download.
     */
    public function storeRenditionOfBlob(DriveExternalItem $driveExternalItem, DriveBlob $driveBlob, string $format): DriveExternalRendition
    {
        $existingRendition = $this->findRendition($driveExternalItem, $format);
        if ($existingRendition !== null) {
            return $existingRendition;
        }
        $driveExternalRendition = DriveExternalRendition::newInstance();
        $driveExternalRendition->driveExternalItemId = (int)$driveExternalItem->id;
        $driveExternalRendition->providerRevision = (string)$driveExternalItem->providerRevision;
        $driveExternalRendition->format = $format;
        $driveExternalRendition->contentType = $driveBlob->contentType;
        $driveExternalRendition->sha256 = $driveBlob->sha256;
        $driveExternalRendition->sizeBytes = (int)$driveBlob->sizeBytes;
        $driveExternalRendition->driveBlobId = (int)$driveBlob->id;
        $driveExternalRendition->fileName = $driveExternalItem->filesystemName;
        /** @var DriveExternalRendition $storedRendition */
        $storedRendition = $this->storeWithoutRights($driveExternalRendition);
        return $storedRendition;
    }

    public function findRendition(DriveExternalItem $driveExternalItem, string $format): ?DriveExternalRendition
    {
        $repository = $this->getRenditionsService()->getEntitySetRepoClassInstance();
        $alias = $repository::getBaseModelAlias();
        $queryBuilder = $repository::createQueryBuilder(true);
        $queryBuilder->andWhere("$alias.driveExternalItemId = :driveExternalItemId")->setParameter('driveExternalItemId', (int)$driveExternalItem->id)
            ->andWhere("$alias.providerRevision = :providerRevision")->setParameter('providerRevision', (string)$driveExternalItem->providerRevision)
            ->andWhere("$alias.format = :format")->setParameter('format', $format)->setMaxResults(1);
        $renditions = $this->findWithoutRights($repository, $queryBuilder);
        $rendition = $renditions?->first();
        return $rendition instanceof DriveExternalRendition ? $rendition : null;
    }

    /** `$folderNames`: the filesystem names given in this folder during this pass; the item's name is added */
    protected function upsertMirrorItem(DriveSpace $driveSpace, AgentConnectionDriveItem $driveItem, DriveExternalItem $parentItem, DriveExternalFolderNames $folderNames): DriveExternalItem
    {
        $driveExternalItem = $this->findItemByProviderId($driveSpace, $driveItem->itemId) ?? DriveExternalItem::newInstance();
        $isNew = !isset($driveExternalItem->id);
        $previousRevision = (string)$driveExternalItem->providerRevision;
        $driveExternalItem->driveSpaceId = (int)$driveSpace->id;
        $driveExternalItem->providerItemId = $driveItem->itemId;
        $driveExternalItem->parentProviderItemId = (string)$parentItem->providerItemId;
        $driveExternalItem->displayName = mb_substr($driveItem->name, 0, 512);
        $driveExternalItem->filesystemName = $this->buildUniqueFilesystemName($driveItem, $folderNames);
        $folderNames->take($driveExternalItem->filesystemName);
        $driveExternalItem->path = ltrim((string)$parentItem->path . '/' . $driveExternalItem->filesystemName, '/');
        $driveExternalItem->mimeType = mb_substr($driveItem->mimeType, 0, 255);
        $driveExternalItem->kind = $driveItem->kind;
        $driveExternalItem->sizeBytes = $driveItem->sizeBytes;
        $driveExternalItem->md5Checksum = $driveItem->md5Checksum;
        $driveExternalItem->providerRevision = $driveItem->getRevisionKey();
        $driveExternalItem->surrogateVersion = $isNew ? 1 : ((int)$driveExternalItem->surrogateVersion + ($previousRevision !== $driveExternalItem->providerRevision ? 1 : 0));
        $driveExternalItem->canEdit = $driveItem->canEdit;
        $driveExternalItem->canComment = $driveItem->canComment;
        $driveExternalItem->canShare = $driveItem->canShare;
        $driveExternalItem->canTrash = $driveItem->canTrash;
        $driveExternalItem->webViewLink = $driveItem->webViewLink;
        $driveExternalItem->modifiedAt = $driveItem->modifiedAt;
        $driveExternalItem->modifiedByName = $this->findModifiedByNameOfProviderItem($driveItem);
        /** @var DriveExternalItem $storedItem */
        $storedItem = $this->storeWithoutRights($driveExternalItem);
        return $storedItem;
    }

    /**
     * Who changed the item last as the provider names that person (Google: `lastModifyingUser.displayName`), from
     * the field `modifiedByName` of the drive item; null while the adapter does not deliver it.
     */
    protected function findModifiedByNameOfProviderItem(AgentConnectionDriveItem $driveItem): ?string
    {
        $modifiedByName = property_exists($driveItem, 'modifiedByName') ? trim((string)$driveItem->modifiedByName) : '';
        return $modifiedByName !== '' ? mb_substr($modifiedByName, 0, 255) : null;
    }

    /**
     * The name in the filesystem: the provider's name made safe, a native view's suffix, a short id on a clash. A name
     * the character rule of new names refuses ({@see DriveNode::findUnsafeNameCharactersReason()}: a text-direction or
     * invisible character, a name of joiners only) is written with those characters visible as `<U+202E>`
     * ({@see DriveNode::escapeUnsafeNameCharacters()}): the path the agent lists, reads and names back never renders
     * reversed or hidden. Other names (joiners inside a name included) stay as the provider has them.
     */
    protected function buildUniqueFilesystemName(AgentConnectionDriveItem $driveItem, DriveExternalFolderNames $folderNames): string
    {
        $providerName = DriveNode::findUnsafeNameCharactersReason($driveItem->name) !== null ? DriveNode::escapeUnsafeNameCharacters($driveItem->name) : $driveItem->name;
        $safeName = trim((string)preg_replace('/[\/\\\\\x00-\x1F]+/', '_', $providerName));
        $safeName = $safeName === '' || $safeName === '.' || $safeName === '..' ? 'unnamed' : mb_substr($safeName, 0, 200);
        $suffix = static::VIEW_SUFFIX_BY_KIND[$driveItem->kind] ?? '';
        $candidate = $safeName . $suffix;
        if ($folderNames->isTaken($candidate)) {
            $shortId = substr(hash('sha256', $driveItem->itemId), 0, 6);
            $extensionPosition = $suffix === '' ? strrpos($safeName, '.') : false;
            $candidate = $extensionPosition !== false && $extensionPosition > 0
                ? substr($safeName, 0, $extensionPosition) . ' (' . $shortId . ')' . substr($safeName, $extensionPosition)
                : $safeName . ' (' . $shortId . ')' . $suffix;
        }
        return $candidate;
    }

    protected function deleteMirrorSubtree(DriveSpace $driveSpace, DriveExternalItem $driveExternalItem): void
    {
        foreach ($this->findChildren($driveSpace, (string)$driveExternalItem->providerItemId)->getElements() as $childItem) {
            $this->deleteMirrorSubtree($driveSpace, $childItem);
        }
        $this->deleteRenditionsOfItem($driveExternalItem);
        $this->deleteWithoutRights($driveExternalItem);
    }

    /**
     * The renditions of an item that leaves the mirror (no foreign key cascades them): the rows here, their blobs in
     * the service by K16 (a blob a version or another rendition still uses stays)
     */
    protected function deleteRenditionsOfItem(DriveExternalItem $driveExternalItem): void
    {
        $repository = $this->getRenditionsService()->getEntitySetRepoClassInstance();
        $alias = $repository::getBaseModelAlias();
        $queryBuilder = $repository::createQueryBuilder(true);
        $queryBuilder->andWhere("$alias.driveExternalItemId = :driveExternalItemId")->setParameter('driveExternalItemId', (int)$driveExternalItem->id);
        $renditions = $this->findWithoutRights($repository, $queryBuilder);
        if (!$renditions instanceof DriveExternalRenditions) {
            return;
        }
        foreach ($renditions->getElements() as $driveExternalRendition) {
            $driveBlobId = (int)$driveExternalRendition->driveBlobId;
            $this->deleteWithoutRights($driveExternalRendition);
            if ($driveBlobId > 0 && !$this->isBlobHeldByRendition($driveBlobId)) {
                $this->getExternalDriveBlobsService()->purgeBlob($driveBlobId);
            }
        }
    }

    /** The bytes of the item and their content type: a native document's view, a binary as the provider holds it */
    protected function fetchContent(AgentConnectionDriveReach $driveReach, DriveExternalItem $driveExternalItem, string $format, int $actingAccountId): AgentConnectionDriveDownload
    {
        $providerItemId = (string)$driveExternalItem->providerItemId;
        if ($format !== DriveExternalRendition::FORMAT_PDF && ($driveExternalItem->kind === AgentConnectionDriveItem::KIND_GOOGLE_DOC || $driveExternalItem->kind === AgentConnectionDriveItem::KIND_GOOGLE_SLIDES)) {
            $methodName = $driveExternalItem->kind === AgentConnectionDriveItem::KIND_GOOGLE_DOC ? 'readGoogleDoc' : 'readSlides';
            /** @var AgentConnectionDocumentRead $documentRead */
            $documentRead = $this->runProviderRead($driveReach, $actingAccountId, AgentConnectionAction::OPERATION_READ, 'drive.materialize', $providerItemId, $driveReach->documentsAdapter, $methodName, [$providerItemId, static::MAXIMUM_READ_CHARACTERS]);
            $documentDownload = AgentConnectionDriveDownload::newInstance();
            $documentDownload->itemId = $providerItemId;
            $documentDownload->revisionKey = (string)$documentRead->revisionId;
            $documentDownload->fileName = (string)$driveExternalItem->filesystemName;
            $documentDownload->contentType = 'text/markdown';
            $documentDownload->content = "# {$documentRead->title}\n\nrevision: {$documentRead->revisionId}\n\n" . $documentRead->markdown;
            return $documentDownload;
        }
        $exportMimeType = match ($format) {
            DriveExternalRendition::FORMAT_CSV => 'text/csv',
            DriveExternalRendition::FORMAT_PDF => static::PDF_CONTENT_TYPE,
            default => null,
        };
        /** @var AgentConnectionDriveDownload $driveDownload */
        $driveDownload = $this->runProviderRead($driveReach, $actingAccountId, AgentConnectionAction::OPERATION_READ, 'drive.materialize', $providerItemId, $driveReach->driveAdapter, 'downloadDriveItem', [$providerItemId, $exportMimeType, ExternalDriveSpacesService::EXTERNAL_MAXIMUM_FILE_BYTES]);
        return $driveDownload;
    }

    /**
     * The gated operation of one provider read: it carries the tool call the reach serves, so the space of the call
     * decides which release counts and the audience rule sees the conversation. A person's reach (the file manager,
     * {@see ExternalDriveSpacesService::requireReachOfSpaceForPerson()}) serves no call: its operation is checked
     * with the reach the drive reach carries.
     */
    public function buildReadOperation(AgentConnectionDriveReach $driveReach, int $actingAccountId, string $operation, string $toolName): AgentConnectionOperation
    {
        if ($driveReach->agentConnectionReach !== null) {
            return AgentConnectionOperation::createForPerson($driveReach->agentConnection, AgentConnectionPermission::CAPABILITY_FILES, $operation, $toolName, $actingAccountId, $driveReach->agentConnectionReach);
        }
        return AgentConnectionOperation::create($driveReach->agentConnection, AgentConnectionPermission::CAPABILITY_FILES, $operation, $toolName, $actingAccountId, $driveReach->callProvenance);
    }

    /** @param array<int, mixed> $arguments */
    protected function runProviderRead(AgentConnectionDriveReach $driveReach, int $actingAccountId, string $operation, string $toolName, ?string $itemId, object $callTarget, string $methodName, array $arguments): mixed
    {
        $agentConnectionOperation = $this->buildReadOperation($driveReach, $actingAccountId, $operation, $toolName);
        /** @var AgentConnectionOperationsService $agentConnectionOperationsService */
        $agentConnectionOperationsService = DDDService::instance()->getService(AgentConnectionOperationsService::class);
        /** @var AgentConnectionDriveScopeService $agentConnectionDriveScopeService */
        $agentConnectionDriveScopeService = DDDService::instance()->getService(AgentConnectionDriveScopeService::class);
        return $agentConnectionOperationsService->runRead(
            $agentConnectionOperation,
            new AgentConnectionRootedDriveCall($agentConnectionDriveScopeService, $driveReach->driveAdapter, $driveReach->agentConnection, $driveReach->agentConnectionAccess, $itemId, $callTarget, $methodName, $arguments),
            (string)$itemId
        );
    }

    public function findItemByProviderId(DriveSpace $driveSpace, string $providerItemId): ?DriveExternalItem
    {
        $repository = $this->getItemsService()->getEntitySetRepoClassInstance();
        $alias = $repository::getBaseModelAlias();
        $queryBuilder = $repository::createQueryBuilder(true);
        $queryBuilder->andWhere("$alias.driveSpaceId = :driveSpaceId")->setParameter('driveSpaceId', (int)$driveSpace->id)
            ->andWhere("$alias.providerItemId = :providerItemId")->setParameter('providerItemId', $providerItemId)->setMaxResults(1);
        $items = $this->findWithoutRights($repository, $queryBuilder);
        $item = $items?->first();
        return $item instanceof DriveExternalItem ? $item : null;
    }

    /** When a folder was listed last (null = never, or its listing was dropped) */
    protected function storeSyncTime(DriveExternalItem $folderItem, ?DateTime $syncedAt): void
    {
        $folderItem->syncedAt = $syncedAt;
        $folderItem->updatePartialIgnoringRights('syncedAt');
    }

    protected function findChildByFilesystemName(DriveSpace $driveSpace, string $parentProviderItemId, string $filesystemName): ?DriveExternalItem
    {
        foreach ($this->findChildren($driveSpace, $parentProviderItemId)->getElements() as $childItem) {
            if ((string)$childItem->filesystemName === $filesystemName) {
                return $childItem;
            }
        }
        return null;
    }

    /*
     * The mirror tables are system rows (their DB rights refuse everyone): the space was authorized through its
     * connection before any of these calls.
     */

    protected function findWithoutRights(DBEntitySet $repository, DoctrineQueryBuilder $queryBuilder): ?EntitySet
    {
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            return $repository->find($queryBuilder, false);
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
    }

    protected function findItemWithoutRights(int $driveExternalItemId): ?DriveExternalItem
    {
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            return $this->getItemsService()->find($driveExternalItemId, false);
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
    }

    protected function storeWithoutRights(Entity $entity): Entity
    {
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            return $entity->update();
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
    }

    protected function deleteWithoutRights(Entity $entity): void
    {
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            $entity->delete();
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
    }

    protected function getSpacesService(): ExternalDriveSpacesService
    {
        /** @var ExternalDriveSpacesService $externalDriveSpacesService */
        $externalDriveSpacesService = DDDService::instance()->getService(ExternalDriveSpacesService::class);
        return $externalDriveSpacesService;
    }

    protected function getItemsService(): DriveExternalItemsService
    {
        /** @var DriveExternalItemsService $driveExternalItemsService */
        $driveExternalItemsService = DDDService::instance()->getService(DriveExternalItemsService::class);
        return $driveExternalItemsService;
    }

    protected function getRenditionsService(): DriveExternalRenditionsService
    {
        /** @var DriveExternalRenditionsService $driveExternalRenditionsService */
        $driveExternalRenditionsService = DDDService::instance()->getService(DriveExternalRenditionsService::class);
        return $driveExternalRenditionsService;
    }

    protected function getExternalDriveBlobsService(): ExternalDriveBlobsService
    {
        /** @var ExternalDriveBlobsService $externalDriveBlobsService */
        $externalDriveBlobsService = DDDService::instance()->getService(ExternalDriveBlobsService::class);
        return $externalDriveBlobsService;
    }
}
