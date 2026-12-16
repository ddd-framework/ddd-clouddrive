<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services;

use DDD\Domain\Base\Services\EntitiesService;
use DDD\Domain\CloudDrive\Entities\Contexts\DriveScopeGrant;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveFileFamily;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveLocationReference;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveLocationResolution;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeAiDescription;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeBulkResult;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeDetails;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItem;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItems;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListPage;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListQuery;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodes;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveUploader;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveUploaders;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveUploadersPage;
use DDD\Domain\CloudDrive\Entities\Contexts\DriveCallContext;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileCopyOrigin;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileVersions;
use DDD\Domain\CloudDrive\Entities\Versions\DriveNodeWriteAnswer;
use DDD\Domain\CloudDrive\Exceptions\DriveLocationNotFoundException;
use DDD\Domain\CloudDrive\Repo\Remote\Nodes\RemoteDriveNode;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceNotFoundException;
use DDD\Domain\CloudDrive\Services\Content\DriveHostUrlsService;
use DDD\Domain\CloudDrive\Entities\Remote\DriveServiceCall;
use DDD\Domain\CloudDrive\Entities\Remote\DriveServiceCalls;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceCallsTrait;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceResponse;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\Exception;
use DDD\Infrastructure\Exceptions\NotFoundException;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Services\DDDService;
use Throwable;

/**
 * Files and folders of the drive service's spaces (contract C1–C17, G1–G3) for the host. Every read and write is a
 * route of the service under the current call context; the client adds what is the host's: the names beside the
 * principal keys ({@see DriveActorNamesService}), the content URLs of thumbnails (minted by
 * {@see DriveHostUrlsService}), the admin deep link
 * (`CloudDrive.settings.adminLinkTemplate`) and the mount names of `drivespaces/<mount>/…` locations (decision 5).
 */
class DriveNodesService extends EntitiesService
{
    use DriveServiceCallsTrait;

    public const DEFAULT_ENTITY_CLASS = DriveNode::class;

    public const int MAX_PATH_DEPTH = 64;
    public const int MAX_LIST_LIMIT = 1000;

    /** @var int The most folders one folder tree (C2) answers */
    public const int MAX_FOLDER_TREE_SIZE = 5000;

    /** @var string The cursor of a filtered or reordered list: the offset */
    public const string OFFSET_CURSOR_PREFIX = 'o:';

    public const string BULK_ACTION_MOVE = 'MOVE';
    public const string BULK_ACTION_TRASH = 'TRASH';
    public const string BULK_ACTION_RESTORE = 'RESTORE';

    /** @var string[] The families a list filters by ({@see DriveFileFamily}; OTHER = what no other family takes) */
    public const array FILTERABLE_FAMILIES = DriveFileFamily::FAMILIES;

    /** @var string The cursor of a listing: the last name of the previous page */
    public const string LIST_CURSOR_PREFIX = 'n:';

    /** @var int The words of a name search that are matched; further words are ignored */
    public const int MAX_NAME_SEARCH_WORDS = 8;

    /** @var int C1 takes at most this many node ids per call */
    public const int MAX_NODE_IDS_PER_CALL = DriveNodeListQuery::MAX_NODE_IDS;

    /** C7: a node by id (trashed ones too) as the current caller may read it, null when it cannot */
    public function find(string|int|null $entityId, bool $useEntityRegistrCache = true): ?DriveNode
    {
        if ($entityId === null || $entityId === '' || (int)$entityId <= 0) {
            return null;
        }
        $driveNode = (new RemoteDriveNode())->find($entityId, $useEntityRegistrCache);
        return $driveNode instanceof DriveNode ? $driveNode : null;
    }

    /** The root folder of the space */
    public function findRootNode(DriveSpace $driveSpace): ?DriveNode
    {
        if (($driveSpace->rootNodeId ?? null) !== null) {
            $rootNode = $this->findNodeOfSpace($driveSpace, (int)$driveSpace->rootNodeId);
            if ($rootNode !== null) {
                return $rootNode;
            }
        }
        return $this->findNodeByPath($driveSpace, '');
    }

    /** A node of the space by id (trashed ones too), as the current caller may read it (C7) */
    public function findNodeOfSpace(DriveSpace $driveSpace, int $driveNodeId): ?DriveNode
    {
        $driveNode = $this->find($driveNodeId, false);
        return $driveNode instanceof DriveNode && (int)$driveNode->driveSpaceId === (int)$driveSpace->id ? $driveNode : null;
    }

    /**
     * C7: the node with its path, ancestors, newest versions, copy origin and list item (names filled); null when the
     * caller cannot read it
     *
     * @throws Exception
     */
    public function findNodeDetails(int $driveNodeId): ?DriveNodeDetails
    {
        try {
            return $this->hydrateNodeDetails($this->readFromService('GET', '/nodes/' . $driveNodeId));
        } catch (DriveServiceNotFoundException) {
            return null;
        }
    }

    /** @var int The node reads {@see prefetchNodeDetails()} sends at once, at most */
    public const int MAX_SIDE_BY_SIDE_NODE_READS = 10;

    /**
     * Reads the details (C7) of these nodes side by side into the client's read memo, so the next
     * {@see findNodeDetails()} and {@see buildPath()} of each answers from it instead of a round trip of its own (the
     * paths of a search's hits: one window of reads instead of one read after another). Nothing when the memo keeps no
     * node reads (`readMemoEnabled` false, the route set to 0 seconds). Never throws: a failed read is read again by
     * its own call.
     *
     * @param int[] $driveNodeIds
     */
    public function prefetchNodeDetails(array $driveNodeIds): void
    {
        $driveNodeIds = array_values(array_unique(array_filter(array_map('intval', $driveNodeIds), static fn(int $driveNodeId): bool => $driveNodeId > 0)));
        $driveServiceClient = $this->getDriveServiceClient();
        if (count($driveNodeIds) < 2 || $driveServiceClient->findReadMemoSeconds('GET', '/nodes/' . $driveNodeIds[0]) <= 0) {
            return;
        }
        $driveServiceCalls = new DriveServiceCalls();
        foreach ($driveNodeIds as $driveNodeId) {
            $driveServiceCall = DriveServiceCall::create('GET', '/nodes/' . $driveNodeId);
            $driveServiceCalls->add($driveServiceCall);
        }
        try {
            $driveServiceClient->requestJsonSideBySide($driveServiceCalls, static::MAX_SIDE_BY_SIDE_NODE_READS);
        } catch (Throwable) {
        }
    }

    /** The live child of a folder with exactly this name (case-sensitive) */
    public function findChildByName(DriveNode $folderNode, string $name): ?DriveNode
    {
        if (DriveNode::findInvalidNameReason($name) !== null) {
            return null;
        }
        $folderPath = $this->buildPath($folderNode);
        $driveNode = $this->resolvePathInSpace((int)$folderNode->driveSpaceId, ($folderPath !== '' ? $folderPath . '/' : '') . $name)?->driveNode;
        return $driveNode instanceof DriveNode && $driveNode->name === $name && (int)$driveNode->parentNodeId === (int)$folderNode->id ? $driveNode : null;
    }

    /**
     * The live node at a path below the root ('' = the root); null when a segment is missing (C6)
     *
     * @throws BadRequestException
     */
    public function findNodeByPath(DriveSpace $driveSpace, string $path): ?DriveNode
    {
        $path = implode('/', static::splitPath($path));
        return $this->resolvePathInSpace((int)$driveSpace->id, $path)?->driveNode;
    }

    /**
     * The id of the live node at a path below the root (C6 alone: no C7 of the node); null when a segment is missing or
     * for the root ('')
     *
     * @throws BadRequestException
     */
    public function findNodeIdByPath(DriveSpace $driveSpace, string $path): ?int
    {
        $path = implode('/', static::splitPath($path));
        if ($path === '') {
            return null;
        }
        try {
            $driveServiceResponse = $this->readFromService('GET', '/spaces/' . (int)$driveSpace->id . '/resolve', ['path' => $path]);
        } catch (DriveLocationNotFoundException|DriveServiceNotFoundException) {
            return null;
        }
        $driveNodeListItem = $driveServiceResponse->hydrate('item', DriveNodeListItem::class);
        return $driveNodeListItem instanceof DriveNodeListItem && $driveNodeListItem->id > 0 ? (int)$driveNodeListItem->id : null;
    }

    /**
     * C9: the folder at the path, created with every missing parent. `$actorPrincipalKey` and `$workingCopyKey` are
     * kept for the callers of 0.9: the service takes the actor from the call context.
     *
     * @throws BadRequestException
     * @throws NotFoundException
     */
    public function findOrCreateFolderPath(DriveSpace $driveSpace, string $path, ?string $actorPrincipalKey = null, ?string $workingCopyKey = null): DriveNode
    {
        $path = implode('/', static::splitPath($path));
        return $this->hydrateNodeAnswer($this->writeToService('POST', '/spaces/' . (int)$driveSpace->id . '/folderPaths', ['path' => $path]));
    }

    /**
     * C8: a new folder in a folder
     *
     * @throws BadRequestException
     */
    public function createFolder(DriveSpace $driveSpace, DriveNode $parentNode, string $name, ?string $actorPrincipalKey = null, ?string $workingCopyKey = null): DriveNode
    {
        $invalidNameReason = DriveNode::findInvalidNameReason($name);
        if ($invalidNameReason !== null) {
            throw new BadRequestException(sprintf('"%s": %s.', $name, $invalidNameReason));
        }
        return $this->hydrateNodeAnswer($this->writeToService('POST', '/spaces/' . (int)$driveSpace->id . '/folders', [
            'parentNodeId' => (int)$parentNode->id,
            'name' => $name,
        ]));
    }

    /**
     * One page of a folder's live children (C1): folders first, then files, by name; `$cursor` continues after the
     * last name of the previous page. System nodes (`work/`, `.agent/`) are left out unless `$includeSystem` (default
     * false since 0.15.0; before, true showed them to every caller).
     */
    public function findChildren(DriveNode $folderNode, ?string $cursor = null, int $limit = 100, bool $includeSystem = false): DriveNodes
    {
        return $this->requestNodeListPage((int)$folderNode->driveSpaceId, [
            'folderNodeId' => (int)$folderNode->id,
            'cursor' => $cursor,
            'limit' => max(1, min(self::MAX_LIST_LIMIT, $limit)),
            'includeSystem' => $includeSystem,
        ], false)->driveNodes;
    }

    /** The cursor that continues a listing after this node */
    public static function buildListCursor(DriveNode $driveNode): string
    {
        return self::LIST_CURSOR_PREFIX . $driveNode->nodeType . "\t" . $driveNode->nameSlot;
    }

    /** The path of a node below its space's root, e.g. `reports/Plan.md` ('' for the root; C7 `path`) */
    public function buildPath(DriveNode $driveNode): string
    {
        if ($driveNode->isRoot()) {
            return '';
        }
        $driveNodeDetails = $this->findNodeDetails((int)$driveNode->id);
        return $driveNodeDetails?->path ?? (string)$driveNode->name;
    }

    /** The folders above a node, the root first and the node's own folder last (C7 `ancestors`) */
    public function findAncestors(DriveNode $driveNode): DriveNodes
    {
        if ($driveNode->isRoot()) {
            return new DriveNodes();
        }
        return $this->findNodeDetails((int)$driveNode->id)?->ancestors ?? new DriveNodes();
    }

    /**
     * C10: renames and/or moves a node inside its space (`$targetFolderNode` null = its folder)
     *
     * @throws BadRequestException
     */
    public function moveNode(DriveNode $driveNode, ?DriveNode $targetFolderNode, ?string $newName, ?string $workingCopyKey = null): DriveNode
    {
        if ($newName !== null) {
            $invalidNameReason = DriveNode::findInvalidNameReason($newName);
            if ($invalidNameReason !== null) {
                throw new BadRequestException(sprintf('"%s": %s.', $newName, $invalidNameReason));
            }
        }
        return $this->hydrateNodeAnswer($this->writeToService('POST', '/nodes/' . (int)$driveNode->id . '/move', [
            'targetFolderNodeId' => $targetFolderNode !== null ? (int)$targetFolderNode->id : null,
            'name' => $newName,
        ]));
    }

    /**
     * C11: replaces tags and/or the description (null leaves one)
     *
     * @param string[]|null $tags
     */
    public function updateMetadata(DriveNode $driveNode, ?array $tags, ?string $description): DriveNode
    {
        return $this->updateMetadataWithWriteAnswer($driveNode, $tags, $description)->driveNode;
    }

    /**
     * C11 as {@see updateMetadata()}, with the node's list item of the same answer (its `scanStatus`: a caller that
     * needs the state of the file after the change reads it here instead of another call; names and URLs not filled)
     *
     * @param string[]|null $tags
     * @throws NotFoundException when the answer carries no node
     */
    public function updateMetadataWithWriteAnswer(DriveNode $driveNode, ?array $tags, ?string $description): DriveNodeWriteAnswer
    {
        $driveServiceResponse = $this->writeToService('POST', '/nodes/' . (int)$driveNode->id . '/metadata', [
            'tags' => $tags !== null ? array_values(array_map('strval', $tags)) : null,
            'description' => $description,
        ]);
        $driveNodeWriteAnswer = new DriveNodeWriteAnswer();
        $driveNodeWriteAnswer->driveNode = $this->hydrateNodeAnswer($driveServiceResponse);
        $driveNodeListItem = $driveServiceResponse->hydrate('item', DriveNodeListItem::class);
        $driveNodeWriteAnswer->item = $driveNodeListItem instanceof DriveNodeListItem ? $driveNodeListItem : null;
        return $driveNodeWriteAnswer;
    }

    /** C12: moves a node to the trash (409 `NODE_LOCKED_BY_TRANSFER` while a transfer holds it) */
    public function trashNode(DriveNode $driveNode, ?string $workingCopyKey = null): DriveNode
    {
        return $this->hydrateNodeAnswer($this->writeToService('POST', '/nodes/' . (int)$driveNode->id . '/trash', []));
    }

    /** C13: restores a trashed node */
    public function restoreNode(DriveNode $driveNode, ?string $workingCopyKey = null): DriveNode
    {
        return $this->hydrateNodeAnswer($this->writeToService('POST', '/nodes/' . (int)$driveNode->id . '/restore', []));
    }

    /** C17: the name, or `name (2).ext`, `name (3).ext` … when it is taken in the folder */
    public function findFreeName(?DriveNode $folderNode, string $name): string
    {
        if ($folderNode === null) {
            return $name;
        }
        return (string)$this->readFromService('GET', '/nodes/' . (int)$folderNode->id . '/freeName', ['name' => $name])->get('name');
    }

    /**
     * Live nodes of the given spaces whose name contains every word of the query, files before folders, then by name
     * (C3 per space, at most `$limit` over all); system nodes (`work/`, `.agent/`) only with `$includeSystem`, which
     * is sent to the service (a service from 0.5.0 applies it, an older one never answers system nodes)
     *
     * @param int[] $driveSpaceIds
     */
    public function searchNodesByName(array $driveSpaceIds, string $query, int $limit = 50, bool $includeSystem = false): DriveNodes
    {
        $driveNodes = new DriveNodes();
        if (DriveNode::foldName($query) === '') {
            return $driveNodes;
        }
        foreach (array_values(array_unique(array_map('intval', $driveSpaceIds))) as $driveSpaceId) {
            $remaining = $limit - $driveNodes->count();
            if ($remaining <= 0) {
                break;
            }
            try {
                $driveServiceResponse = $this->readFromService('GET', '/spaces/' . $driveSpaceId . '/search', ['query' => $query, 'limit' => max(1, min(200, $remaining)), 'includeSystem' => $includeSystem]);
            } catch (DriveServiceNotFoundException) {
                continue;
            }
            foreach ($driveServiceResponse->hydrate('driveNodes', DriveNodes::class)?->getElements() ?? [] as $driveNode) {
                if ($includeSystem || !(bool)($driveNode->isSystem ?? false)) {
                    $driveNodes->add($driveNode);
                }
            }
        }
        return $driveNodes;
    }

    /**
     * One page of a file list (C1; with search filters C3): a folder or the whole space, filtered by name, family,
     * creation window, creator, node ids, change window, size and folder, ordered by name, creation or size
     *
     * @throws BadRequestException
     * @throws NotFoundException
     */
    public function findNodesByListQuery(DriveSpace $driveSpace, DriveNodeListQuery $driveNodeListQuery, ?string $cursor = null): DriveNodes
    {
        return $this->findNodeListPage($driveSpace, $driveNodeListQuery, $cursor)->driveNodes;
    }

    /**
     * {@see self::findNodesByListQuery()} with the list items, the next cursor and the approximate count. `tags` is no
     * filter of the service: tagged nodes are filtered on the page the service answered (a page may then be shorter).
     *
     * @throws BadRequestException
     * @throws NotFoundException
     */
    public function findNodeListPage(DriveSpace $driveSpace, DriveNodeListQuery $driveNodeListQuery, ?string $cursor = null): DriveNodeListPage
    {
        $usesSearchRoute = $driveNodeListQuery->hasSearchFilters() && ($driveNodeListQuery->modifiedFrom !== null || $driveNodeListQuery->modifiedTo !== null
            || $driveNodeListQuery->minSizeBytes !== null || $driveNodeListQuery->maxSizeBytes !== null || $driveNodeListQuery->belowFolderNodeId !== null
            || $driveNodeListQuery->kinds !== []);
        $cursor ??= $driveNodeListQuery->offset > 0 ? static::buildOffsetCursor($driveNodeListQuery->offset) : null;
        $query = [
            'limit' => max(1, min($usesSearchRoute ? 200 : self::MAX_LIST_LIMIT, $driveNodeListQuery->limit)),
            'cursor' => $cursor,
            'family' => $driveNodeListQuery->family,
            'createdFrom' => $driveNodeListQuery->createdFrom?->format('Y-m-d'),
            'createdTo' => $driveNodeListQuery->createdTo?->format('Y-m-d'),
            'createdByMe' => $driveNodeListQuery->createdByPrincipalKey !== null ? true : null,
            'families' => $driveNodeListQuery->families !== [] ? implode(',', $driveNodeListQuery->families) : null,
            'uploadedBy' => $driveNodeListQuery->uploadedByPrincipalKey,
            'origin' => $driveNodeListQuery->origins !== [] ? implode(',', $driveNodeListQuery->origins) : null,
            'uploaderOrder' => $driveNodeListQuery->orderBy === DriveNodeListQuery::ORDER_BY_UPLOADER
                ? implode(',', $this->findUploaderOrder((int)$driveSpace->id)) : null,
            'orderBy' => $driveNodeListQuery->orderBy,
            'orderDirection' => $driveNodeListQuery->orderDirection,
            'driveNodeIds' => $driveNodeListQuery->driveNodeIds !== [] ? implode(',', array_map('intval', $driveNodeListQuery->driveNodeIds)) : null,
        ];
        if ($usesSearchRoute) {
            $query += [
                'query' => (string)($driveNodeListQuery->nameQuery ?? ''),
                'modifiedFrom' => $driveNodeListQuery->modifiedFrom?->format('Y-m-d'),
                'modifiedTo' => $driveNodeListQuery->modifiedTo?->format('Y-m-d'),
                'minSizeBytes' => $driveNodeListQuery->minSizeBytes,
                'maxSizeBytes' => $driveNodeListQuery->maxSizeBytes,
                'inFolderId' => $driveNodeListQuery->belowFolderNodeId,
                'kinds' => $driveNodeListQuery->kinds !== [] ? implode(',', $driveNodeListQuery->kinds) : null,
                // always sent: a service from 0.5.0 shows system nodes to a manager when it is not given
                'includeSystem' => $driveNodeListQuery->includeSystem,
            ];
        } else {
            $query += [
                'folderNodeId' => $driveNodeListQuery->folderNodeId,
                'recursive' => $driveNodeListQuery->isRecursive ? true : null,
                'query' => $driveNodeListQuery->nameQuery,
                'includeSystem' => $driveNodeListQuery->includeSystem,
            ];
        }
        $driveNodeListPage = $this->requestNodeListPage((int)$driveSpace->id, $query, $usesSearchRoute);
        if ($driveNodeListQuery->tags !== []) {
            $this->keepTaggedNodes($driveNodeListPage, $driveNodeListQuery->tags);
        }
        return $driveNodeListPage;
    }

    /**
     * The nodes of several spaces by one list query (one page per space, each up to the query's limit)
     *
     * @param int[] $driveSpaceIds
     */
    public function findNodesOfSpacesByListQuery(array $driveSpaceIds, DriveNodeListQuery $driveNodeListQuery): DriveNodes
    {
        $driveNodes = new DriveNodes();
        foreach (array_values(array_unique(array_map('intval', $driveSpaceIds))) as $driveSpaceId) {
            $driveSpace = $this->getDriveSpacesService()->findSpaceWithRight($driveSpaceId, DriveScopeGrant::RIGHT_READ);
            if ($driveSpace === null) {
                continue;
            }
            foreach ($this->findNodesByListQuery($driveSpace, $driveNodeListQuery)->getElements() as $driveNode) {
                $driveNodes->add($driveNode);
            }
        }
        return $driveNodes;
    }

    /** @var int The most creators one uploaders answer holds (the service's limit) */
    public const int MAX_UPLOADERS = 500;

    /**
     * The creators of the live files and folders of a space (no folder), of a folder's children or with `$isRecursive`
     * of a folder and everything below it (C18): names filled for the current audience, by name (deleted accounts after
     * the named creators under {@see self::buildDeletedUploaderLabel()}, unnamed last, then by key); the SHARED audience
     * gets names only. `isTruncated` of the answer: {@see self::findUploaderPage()}.
     */
    public function findUploaders(int $driveSpaceId, ?int $folderNodeId = null, bool $isRecursive = false, bool $includeSystem = false): DriveUploaders
    {
        return $this->findUploaderPage($driveSpaceId, $folderNodeId, $isRecursive, $includeSystem)->uploaders;
    }

    /**
     * {@see self::findUploaders()} with the service's `isTruncated`
     */
    public function findUploaderPage(int $driveSpaceId, ?int $folderNodeId = null, bool $isRecursive = false, bool $includeSystem = false): DriveUploadersPage
    {
        $driveServiceResponse = $this->readFromService('GET', '/spaces/' . $driveSpaceId . '/uploaders', [
            'folderNodeId' => $folderNodeId,
            'recursive' => $isRecursive ? true : null,
            'includeSystem' => $includeSystem,
        ]);
        $driveUploaders = $driveServiceResponse->hydrate('items', DriveUploaders::class) ?? new DriveUploaders();
        $audience = $this->getDriveCallContextsService()->buildCurrentCallContext()->audience;
        $sortedDriveUploaders = $this->buildNamedUploadersInOrder($driveUploaders, $audience);
        if ($audience === DriveCallContext::AUDIENCE_SHARED) {
            // after the set is built: its unique keys are the principal keys
            foreach ($sortedDriveUploaders->getElements() as $driveUploader) {
                $driveUploader->principalKey = null;
            }
        }
        $driveUploadersPage = new DriveUploadersPage();
        $driveUploadersPage->uploaders = $sortedDriveUploaders;
        $driveUploadersPage->isTruncated = (bool)$driveServiceResponse->get('isTruncated');
        return $driveUploadersPage;
    }

    /**
     * The creators of a whole space as principal keys in the order of their names: the `uploaderOrder` of a list with
     * `orderBy=uploader` (the service knows no names)
     *
     * @return string[]
     */
    public function findUploaderOrder(int $driveSpaceId): array
    {
        $driveServiceResponse = $this->readFromService('GET', '/spaces/' . $driveSpaceId . '/uploaders', ['includeSystem' => true]);
        $driveUploaders = $driveServiceResponse->hydrate('items', DriveUploaders::class) ?? new DriveUploaders();
        // the order follows the names of the current audience (a host may name its staff differently for partners)
        $sortedDriveUploaders = $this->buildNamedUploadersInOrder(
            $driveUploaders,
            $this->getDriveCallContextsService()->buildCurrentCallContext()->audience
        );
        $elements = $sortedDriveUploaders->getElements();
        // a GET carries the order in its query: the first MAX_UPLOADER_ORDER_KEYS, the rest by key after them
        return array_slice(array_values(array_map(static fn(DriveUploader $driveUploader): string => (string)$driveUploader->principalKey, $elements)), 0, DriveNodeListQuery::MAX_UPLOADER_ORDER_KEYS);
    }

    /** @var string The label of an uploader whose account no longer resolves ({@see self::buildDeletedUploaderLabel()}) */
    public const string LABEL_DELETED_UPLOADER = 'Deleted account';

    /** @var int Order ranks of {@see self::compareUploaders()}: named creators, then deleted accounts, then unnamed */
    public const int UPLOADER_RANK_NAMED = 0;
    public const int UPLOADER_RANK_DELETED_ACCOUNT = 1;
    public const int UPLOADER_RANK_UNNAMED = 2;

    /**
     * The uploaders with the names `$audience` sees, by {@see self::compareUploaders()}. An account whose name no longer
     * resolves (deleted, or unknown to the host) is `isDeletedAccount` and named by {@see self::buildDeletedUploaderLabel()},
     * never by its principal key; a system job stays unnamed.
     */
    protected function buildNamedUploadersInOrder(DriveUploaders $driveUploaders, string $audience): DriveUploaders
    {
        $principalKeys = [];
        foreach ($driveUploaders->getElements() as $driveUploader) {
            $principalKeys[] = (string)$driveUploader->principalKey;
        }
        $actorDisplayNames = $this->getDriveActorNamesService()->findActorDisplayNames($principalKeys, $audience);
        $elements = $driveUploaders->getElements();
        foreach ($elements as $driveUploader) {
            $driveUploader->name = $actorDisplayNames[(string)$driveUploader->principalKey] ?? null;
            $driveUploader->isDeletedAccount = $driveUploader->name === null
                && DriveCallContext::accountIdOfPrincipalKey($driveUploader->principalKey) !== null;
            if ($driveUploader->isDeletedAccount) {
                $deletedUploaderLabel = trim($this->buildDeletedUploaderLabel($driveUploader));
                $driveUploader->name = $deletedUploaderLabel !== '' ? $deletedUploaderLabel : static::LABEL_DELETED_UPLOADER;
            }
        }
        usort($elements, static fn(DriveUploader $driveUploader, DriveUploader $otherDriveUploader): int => static::compareUploaders($driveUploader, $otherDriveUploader));
        $sortedDriveUploaders = new DriveUploaders();
        foreach ($elements as $driveUploader) {
            $sortedDriveUploaders->add($driveUploader);
        }
        return $sortedDriveUploaders;
    }

    /**
     * The name an uploader whose account no longer resolves shows in the uploader filter (`isDeletedAccount`; the
     * principal key is never shown). Default: {@see self::LABEL_DELETED_UPLOADER} in English, which the npm screen
     * translates; a host overrides it for its own label (its translation, "Former employee", the stored name of the
     * account). An empty answer falls back to the default.
     */
    protected function buildDeletedUploaderLabel(DriveUploader $driveUploader): string
    {
        return static::LABEL_DELETED_UPLOADER;
    }

    /**
     * By rank (named creators, then deleted accounts, then unnamed such as system jobs), then by name (case and accents
     * do not matter, digits by number), then by principal key
     */
    public static function compareUploaders(DriveUploader $driveUploader, DriveUploader $otherDriveUploader): int
    {
        $rankComparison = static::findUploaderRank($driveUploader) <=> static::findUploaderRank($otherDriveUploader);
        if ($rankComparison !== 0) {
            return $rankComparison;
        }
        $nameComparison = static::compareNamesNaturally($driveUploader->name ?? '', $otherDriveUploader->name ?? '');
        return $nameComparison !== 0 ? $nameComparison : strcmp((string)$driveUploader->principalKey, (string)$otherDriveUploader->principalKey);
    }

    /** The order rank of an uploader ({@see self::UPLOADER_RANK_NAMED} and the others) */
    public static function findUploaderRank(DriveUploader $driveUploader): int
    {
        if ($driveUploader->isDeletedAccount) {
            return self::UPLOADER_RANK_DELETED_ACCOUNT;
        }
        return ($driveUploader->name ?? '') === '' ? self::UPLOADER_RANK_UNNAMED : self::UPLOADER_RANK_NAMED;
    }

    /** Natural, case- and accent-insensitive (the drive service's order of names); intl's collator when present */
    public static function compareNamesNaturally(string $name, string $otherName): int
    {
        if (class_exists(\Collator::class)) {
            $collator = new \Collator('root');
            $collator->setStrength(\Collator::PRIMARY);
            $collator->setAttribute(\Collator::NUMERIC_COLLATION, \Collator::ON);
            return (int)$collator->compare($name, $otherName);
        }
        return strnatcasecmp(DriveNode::foldName($name), DriveNode::foldName($otherName));
    }

    /** The approximate size of a list (C1 `approximateTotalCount`), null when the service does not know it */
    public function findApproximateTotalCount(DriveSpace $driveSpace, DriveNodeListQuery $driveNodeListQuery): ?int
    {
        $countQuery = clone $driveNodeListQuery;
        $countQuery->limit = 1;
        return $this->findNodeListPage($driveSpace, $countQuery)->approximateTotalCount;
    }

    /** One page of the space's trash, most recently trashed first (C5) */
    public function findTrashedNodes(DriveSpace $driveSpace, int $offset = 0, int $limit = 100): DriveNodes
    {
        return $this->findTrashPage($driveSpace, $offset > 0 ? static::buildOffsetCursor($offset) : null, $limit)->driveNodes;
    }

    /** C5 with the list items (`trashedByName` filled) and the next cursor */
    public function findTrashPage(DriveSpace $driveSpace, ?string $cursor = null, int $limit = 100): DriveNodeListPage
    {
        $driveServiceResponse = $this->readFromService('GET', '/spaces/' . (int)$driveSpace->id . '/trash', [
            'cursor' => $cursor,
            'limit' => max(1, min(self::MAX_LIST_LIMIT, $limit)),
        ]);
        return $this->buildListPageOfAnswer($driveServiceResponse);
    }

    /**
     * Every live folder of a space, flat (C2), as nodes built from the service's folder items (id, space, folder,
     * name, flags, child count; no versions). At most `$limit` (≤ 5000); more are cut.
     */
    public function findFoldersOfSpace(DriveSpace $driveSpace, int $limit = self::MAX_FOLDER_TREE_SIZE, bool $includeSystem = false): DriveNodes
    {
        $driveNodes = new DriveNodes();
        foreach (array_slice($this->findFolderItemsOfSpace($driveSpace, $includeSystem)->getElements(), 0, max(1, $limit)) as $driveNodeListItem) {
            $folderNode = static::buildNodeOfListItem($driveNodeListItem);
            $driveNodes->add($folderNode);
        }
        return $driveNodes;
    }

    /** C2 as list items (names filled); `isTruncated` of the answer is lost here: use {@see self::isFolderTreeTruncated()} */
    public function findFolderItemsOfSpace(DriveSpace $driveSpace, bool $includeSystem = false): DriveNodeListItems
    {
        $driveServiceResponse = $this->readFromService('GET', '/spaces/' . (int)$driveSpace->id . '/folders', ['includeSystem' => $includeSystem]);
        $driveNodeListItems = $driveServiceResponse->hydrate('items', DriveNodeListItems::class) ?? new DriveNodeListItems();
        $this->getDriveActorNamesService()->fillNames([$driveNodeListItems]);
        return $driveNodeListItems;
    }

    /** Whether the space holds more folders than C2 answers (5000) */
    public function isFolderTreeTruncated(DriveSpace $driveSpace, bool $includeSystem = false): bool
    {
        return (bool)$this->readFromService('GET', '/spaces/' . (int)$driveSpace->id . '/folders', ['includeSystem' => $includeSystem])->get('isTruncated');
    }

    /**
     * The list entries of nodes for a file manager (C1 with `driveNodeIds`, at most 500 per call): family, scan
     * status, pending version, working-copy changes, people's names (filled here), thumbnail URLs of released raster
     * images (minted here) and, for trashed nodes, the purge date. Nodes the caller cannot read are left out.
     */
    public function buildListItems(DriveNodes $driveNodes, DriveSpace $driveSpace): DriveNodeListItems
    {
        $driveNodeIds = [];
        $trashedNodeIds = [];
        foreach ($driveNodes->getElements() as $driveNode) {
            $driveNodeIds[] = (int)$driveNode->id;
            if ($driveNode->isTrashed()) {
                $trashedNodeIds[(int)$driveNode->id] = true;
            }
        }
        $itemsById = [];
        foreach (array_chunk(array_values(array_unique($driveNodeIds)), self::MAX_NODE_IDS_PER_CALL) as $driveNodeIdsChunk) {
            $driveNodeListPage = $this->requestNodeListPage((int)$driveSpace->id, [
                'driveNodeIds' => implode(',', $driveNodeIdsChunk),
                'recursive' => true,
                'includeSystem' => true,
                'limit' => count($driveNodeIdsChunk),
            ], false);
            foreach ($driveNodeListPage->items->getElements() as $driveNodeListItem) {
                $itemsById[$driveNodeListItem->id] = $driveNodeListItem;
            }
        }
        $driveNodeListItems = new DriveNodeListItems();
        $missingTrashedNodes = new DriveNodes();
        foreach ($driveNodes->getElements() as $driveNode) {
            if (isset($itemsById[(int)$driveNode->id])) {
                $driveNodeListItems->add($itemsById[(int)$driveNode->id]);
            } elseif (isset($trashedNodeIds[(int)$driveNode->id])) {
                $missingTrashedNodes->add($driveNode);
            }
        }
        if ($missingTrashedNodes->count() > 0) {
            // C1 lists live nodes only: a trashed node's item comes from its C7 answer
            foreach ($missingTrashedNodes->getElements() as $trashedNode) {
                $driveNodeListItem = $this->findNodeDetails((int)$trashedNode->id)?->item;
                if ($driveNodeListItem !== null) {
                    $driveNodeListItems->add($driveNodeListItem);
                }
            }
        }
        return $driveNodeListItems;
    }

    /** One node as a file manager draws it (its C7 item) */
    public function buildListItemOfNode(DriveNode $driveNode, DriveSpace $driveSpace): ?DriveNodeListItem
    {
        return $this->findNodeDetails((int)$driveNode->id)?->item;
    }

    /**
     * Display names of accounts (creator, uploader, who trashed, actors of the history), keyed by account id. The
     * package knows no names: an application overrides this (same-path subclass of the service) with its own; an
     * account without an entry shows no name. {@see DriveActorNamesService::findAccountDisplayNames()} asks it.
     *
     * @param int[] $accountIds
     * @return string[] Display names keyed by account id
     */
    public function findAccountDisplayNames(array $accountIds): array
    {
        return [];
    }

    /**
     * G1: moves up to {@see DriveNodeBulkResult::MAX_NODES} nodes of one space into a folder of it; a node that cannot
     * move is skipped with its reason
     *
     * @param int[] $driveNodeIds
     * @throws BadRequestException
     */
    public function moveNodes(DriveSpace $driveSpace, array $driveNodeIds, DriveNode $targetFolderNode): DriveNodeBulkResult
    {
        return $this->applyBulkAction($driveSpace, 'move', static::normalizeBulkNodeIds($driveNodeIds), (int)$targetFolderNode->id);
    }

    /**
     * G2: moves up to 200 nodes of one space to its trash (folders with their subtree)
     *
     * @param int[] $driveNodeIds
     * @throws BadRequestException
     */
    public function trashNodes(DriveSpace $driveSpace, array $driveNodeIds): DriveNodeBulkResult
    {
        return $this->applyBulkAction($driveSpace, 'trash', static::normalizeBulkNodeIds($driveNodeIds));
    }

    /**
     * G3: restores up to 200 trashed nodes of one space
     *
     * @param int[] $driveNodeIds
     * @throws BadRequestException
     */
    public function restoreNodes(DriveSpace $driveSpace, array $driveNodeIds): DriveNodeBulkResult
    {
        return $this->applyBulkAction($driveSpace, 'restore', static::normalizeBulkNodeIds($driveNodeIds));
    }

    /**
     * The ids of a bulk request, each once, ids ≤ 0 left out, at most {@see DriveNodeBulkResult::MAX_NODES}
     *
     * @param array<int|string> $driveNodeIds
     * @return int[]
     * @throws BadRequestException
     */
    public static function normalizeBulkNodeIds(array $driveNodeIds): array
    {
        $normalizedNodeIds = [];
        foreach ($driveNodeIds as $driveNodeId) {
            if ((int)$driveNodeId > 0) {
                $normalizedNodeIds[(int)$driveNodeId] = (int)$driveNodeId;
            }
        }
        $normalizedNodeIds = array_values($normalizedNodeIds);
        if ($normalizedNodeIds === []) {
            throw new BadRequestException('No nodes given.');
        }
        if (count($normalizedNodeIds) > DriveNodeBulkResult::MAX_NODES) {
            throw new BadRequestException(sprintf('At most %d nodes per request (%d given).', DriveNodeBulkResult::MAX_NODES, count($normalizedNodeIds)));
        }
        return $normalizedNodeIds;
    }

    /**
     * The file or folder a pasted location names, under the caller's rights ({@see DriveLocationReference}): a path in
     * `$requestedDriveSpace`, `drive/<nodeId>` (C7) or `drivespaces/<mount>/…` of another space: the client maps the
     * mount to its space ({@see DriveSpacesService::findReadableSpaceByMountName()}, decision 5) and resolves the
     * plain path there (C6). A trashed node is resolved by reference for the INTERNAL audience only.
     *
     * @throws DriveLocationNotFoundException the walk stopped: the missing segment and the deepest existing folder
     * @throws BadRequestException a path that leaves its folder (`..`) or is nested too deep
     */
    public function resolveLocation(DriveSpace $requestedDriveSpace, string $location): DriveLocationResolution
    {
        $driveLocationReference = DriveLocationReference::fromLocation($location);
        if ($driveLocationReference->isNodeReference()) {
            return $this->resolveNodeReference($driveLocationReference);
        }
        $driveSpace = $requestedDriveSpace;
        $path = $driveLocationReference->path;
        if ($driveLocationReference->mountName !== null) {
            $mountedDriveSpace = $this->getDriveSpacesService()->findReadableSpaceByMountName($driveLocationReference->mountName);
            if ($mountedDriveSpace !== null) {
                $driveSpace = $mountedDriveSpace;
            } elseif ($driveLocationReference->pathWhenMountIsUnknown !== null) {
                $path = $driveLocationReference->pathWhenMountIsUnknown;
            } else {
                throw DriveLocationNotFoundException::forMissingSegment(null, $path, $driveLocationReference->mountName, null);
            }
        }
        $path = implode('/', static::splitPath($path));
        $driveServiceResponse = $this->readFromService('GET', '/spaces/' . (int)$driveSpace->id . '/resolve', ['path' => $path]);
        $driveLocationResolution = new DriveLocationResolution();
        $driveLocationResolution->driveSpace = $driveSpace;
        $driveLocationResolution->path = (string)($driveServiceResponse->get('path') ?? $path);
        $driveLocationResolution->item = $driveServiceResponse->hydrate('item', DriveNodeListItem::class);
        $driveLocationResolution->ancestorItems = $driveServiceResponse->hydrate('ancestors', DriveNodeListItems::class);
        $this->getDriveActorNamesService()->fillNames([$driveLocationResolution->item, $driveLocationResolution->ancestorItems]);
        $driveNodeDetails = $driveLocationResolution->item !== null ? $this->findNodeDetails($driveLocationResolution->item->id) : null;
        if ($driveNodeDetails === null) {
            throw DriveLocationNotFoundException::forMissingSegment((int)$driveSpace->id, $path, $path !== '' ? $path : '/', null);
        }
        $driveLocationResolution->driveNode = $driveNodeDetails->driveNode;
        return $driveLocationResolution;
    }

    /**
     * The node of a reference `drive/<nodeId>` in any space the caller may read (C7)
     *
     * @throws DriveLocationNotFoundException
     */
    protected function resolveNodeReference(DriveLocationReference $driveLocationReference): DriveLocationResolution
    {
        $reference = 'drive/' . $driveLocationReference->driveNodeId;
        $driveNodeDetails = $this->findNodeDetails((int)$driveLocationReference->driveNodeId);
        $driveSpace = $driveNodeDetails !== null
            ? $this->getDriveSpacesService()->findSpaceWithRight((int)$driveNodeDetails->driveNode->driveSpaceId, DriveScopeGrant::RIGHT_READ)
            : null;
        $isHiddenFromAudience = $driveNodeDetails !== null && $driveNodeDetails->driveNode->isTrashed()
            && $this->getDriveSpacesService()->getCurrentAudience() !== DriveSpace::AUDIENCE_INTERNAL;
        if ($driveNodeDetails === null || $driveSpace === null || $isHiddenFromAudience) {
            throw DriveLocationNotFoundException::forMissingSegment(null, null, $reference, null);
        }
        $driveLocationResolution = new DriveLocationResolution();
        $driveLocationResolution->driveSpace = $driveSpace;
        $driveLocationResolution->driveNode = $driveNodeDetails->driveNode;
        $driveLocationResolution->path = $driveNodeDetails->path;
        $driveLocationResolution->item = $driveNodeDetails->item;
        $driveLocationResolution->ancestorItems = $driveNodeDetails->ancestors !== null ? $this->buildListItems($driveNodeDetails->ancestors, $driveSpace) : null;
        return $driveLocationResolution;
    }

    /**
     * The host's deep link into its drive screen for a file or folder (`CloudDrive.settings.adminLinkTemplate`); null
     * when no template is set. A file links to its folder with the file opened.
     *
     * @param string|null $path the node's path when the caller has it already
     */
    public function buildAdminLink(DriveNode $driveNode, ?string $path = null): ?string
    {
        $adminLinkTemplate = $this->getAdminLinkTemplate();
        if ($adminLinkTemplate === null) {
            return null;
        }
        $folderNodeId = $driveNode->isFolder() ? (int)$driveNode->id : ($driveNode->parentNodeId !== null ? (int)$driveNode->parentNodeId : null);
        return static::fillAdminLinkTemplate(
            $adminLinkTemplate,
            (int)$driveNode->driveSpaceId,
            (int)$driveNode->id,
            $folderNodeId,
            $path ?? $this->buildPath($driveNode)
        );
    }

    /** `CloudDrive.settings.adminLinkTemplate`, null when unset or empty */
    public function getAdminLinkTemplate(): ?string
    {
        $adminLinkTemplate = Config::get('CloudDrive.settings.adminLinkTemplate');
        return is_string($adminLinkTemplate) && trim($adminLinkTemplate) !== '' ? trim($adminLinkTemplate) : null;
    }

    /** Fills a link template; the rule of every deep link is {@see DriveHostUrlsService::fillAdminLinkTemplate()} */
    public static function fillAdminLinkTemplate(string $adminLinkTemplate, int $driveSpaceId, ?int $driveNodeId, ?int $folderNodeId, string $path): string
    {
        return DriveHostUrlsService::fillAdminLinkTemplate($adminLinkTemplate, $driveSpaceId, $driveNodeId, $folderNodeId, $path);
    }

    /**
     * @return string[] The names of a path, without empty segments
     * @throws BadRequestException
     */
    public static function splitPath(string $path): array
    {
        $pathSegments = [];
        foreach (explode('/', str_replace('\\', '/', $path)) as $pathSegment) {
            if ($pathSegment === '' || $pathSegment === '.') {
                continue;
            }
            if ($pathSegment === '..') {
                throw new BadRequestException(sprintf('"%s" leaves its folder (..).', $path));
            }
            $pathSegments[] = $pathSegment;
        }
        if (count($pathSegments) > self::MAX_PATH_DEPTH) {
            throw new BadRequestException(sprintf('"%s" is nested deeper than %d folders.', $path, self::MAX_PATH_DEPTH));
        }
        return $pathSegments;
    }

    public static function buildOffsetCursor(int $offset): string
    {
        return self::OFFSET_CURSOR_PREFIX . $offset;
    }

    /** The offset of an offset cursor, null for none or a name cursor */
    public static function parseOffsetCursor(?string $cursor): ?int
    {
        if ($cursor === null || !str_starts_with($cursor, self::OFFSET_CURSOR_PREFIX)) {
            return null;
        }
        $offset = substr($cursor, strlen(self::OFFSET_CURSOR_PREFIX));
        return ctype_digit($offset) ? (int)$offset : null;
    }

    /** True for a system folder name of the drive service (`work`, L2 `systemFolders`) */
    public function isSystemFolderName(string $name): bool
    {
        return in_array($name, $this->getDriveServiceSettingsService()->getSystemFolderNames(), true);
    }

    /**
     * The node of an answer shaped like `DriveNodeGetResponseDto` (C7–C13, D2, F5, F7)
     *
     * @throws NotFoundException when the answer carries none
     */
    public function hydrateNodeAnswer(DriveServiceResponse $driveServiceResponse): DriveNode
    {
        $driveNode = $driveServiceResponse->hydrate('driveNode', DriveNode::class);
        if (!$driveNode instanceof DriveNode) {
            throw new NotFoundException('The drive service answered no node.');
        }
        return $driveNode;
    }

    /**
     * The whole answer of a `DriveNodeGetResponseDto`-shaped route, with the names of its item and copy origin filled
     * and the item's thumbnail URL minted
     *
     * @throws NotFoundException when the answer carries no node
     */
    public function hydrateNodeDetails(DriveServiceResponse $driveServiceResponse): DriveNodeDetails
    {
        $driveNodeDetails = new DriveNodeDetails();
        $driveNodeDetails->driveNode = $this->hydrateNodeAnswer($driveServiceResponse);
        $driveNodeDetails->item = $driveServiceResponse->hydrate('item', DriveNodeListItem::class);
        $driveNodeDetails->path = (string)($driveServiceResponse->get('path') ?? '');
        $driveNodeDetails->ancestors = $driveServiceResponse->hydrate('ancestors', DriveNodes::class);
        $driveNodeDetails->driveFileVersions = $driveServiceResponse->hydrate('driveFileVersions', DriveFileVersions::class);
        $driveNodeDetails->copyOrigin = $driveServiceResponse->hydrate('copyOrigin', DriveFileCopyOrigin::class);
        $driveNodeDetails->aiDescription = $driveServiceResponse->hydrate('aiDescription', DriveNodeAiDescription::class);
        $driveNodeDetails->isConflict = (bool)$driveServiceResponse->get('isConflict');
        $driveNodeDetails->conflictReason = $driveServiceResponse->get('conflictReason');
        $this->getDriveActorNamesService()->fillNames([$driveNodeDetails->item, $driveNodeDetails->copyOrigin]);
        if ($driveNodeDetails->item !== null) {
            $driveNodes = new DriveNodes();
            $driveNodes->add($driveNodeDetails->driveNode);
            $this->applyThumbnailUrls($driveNodes, $this->wrapItem($driveNodeDetails->item));
        }
        return $driveNodeDetails;
    }

    /**
     * C1 (or C3 with `$usesSearchRoute`) of a space as a page: nodes, items with names and thumbnails, cursors
     *
     * @param array<string, mixed> $query
     */
    protected function requestNodeListPage(int $driveSpaceId, array $query, bool $usesSearchRoute): DriveNodeListPage
    {
        $path = '/spaces/' . $driveSpaceId . ($usesSearchRoute ? '/search' : '/children');
        return $this->buildListPageOfAnswer($this->readFromService('GET', $path, $query));
    }

    /** A `DriveNodesGetResponseDto`-shaped answer as a page, names filled and thumbnail URLs minted */
    public function buildListPageOfAnswer(DriveServiceResponse $driveServiceResponse): DriveNodeListPage
    {
        $driveNodeListPage = new DriveNodeListPage();
        $driveNodeListPage->driveNodes = $driveServiceResponse->hydrate('driveNodes', DriveNodes::class) ?? new DriveNodes();
        $driveNodeListPage->items = $driveServiceResponse->hydrate('items', DriveNodeListItems::class) ?? new DriveNodeListItems();
        $driveNodeListPage->nextCursor = $driveServiceResponse->get('nextCursor');
        $driveNodeListPage->nextContinuation = $driveServiceResponse->get('nextContinuation');
        $approximateTotalCount = $driveServiceResponse->get('approximateTotalCount');
        $driveNodeListPage->approximateTotalCount = $approximateTotalCount !== null ? (int)$approximateTotalCount : null;
        $driveNodeListPage->supportedSearchFilters = array_values(array_map('strval', (array)($driveServiceResponse->get('supportedSearchFilters') ?? [])));
        $driveNodeListPage->unsupportedFilters = array_values(array_map('strval', (array)($driveServiceResponse->get('unsupportedFilters') ?? [])));
        $driveNodeListPage->isContentSearchAvailable = (bool)$driveServiceResponse->get('isContentSearchAvailable');
        $driveNodeListPage->isMeaningSearchAvailable = (bool)$driveServiceResponse->get('isMeaningSearchAvailable');
        $driveNodeListPage->isMeaningSkipped = DriveSearchService::isMeaningSkippedInAnswer($driveServiceResponse);
        $driveNodeListPage->addServiceSearchTimings(DriveSearchService::findServiceSearchTimingsOfAnswer($driveServiceResponse));
        $this->getDriveActorNamesService()->fillNames([$driveNodeListPage->items]);
        $this->applyThumbnailUrls($driveNodeListPage->driveNodes, $driveNodeListPage->items);
        return $driveNodeListPage;
    }

    /**
     * The host's thumbnail URL of every item of a live file whose shown content is released and an inline picture type
     * (the service answers no URL, decision 3; {@see DriveHostUrlsService::applyToListItems()}); the fetch checks
     * rights and state again
     */
    public function applyThumbnailUrls(DriveNodes $driveNodes, DriveNodeListItems $driveNodeListItems): void
    {
        $this->getDriveHostUrlsService()->applyToListItems($driveNodeListItems);
    }

    /** A node built from a folder item (C2 answers items only) */
    public static function buildNodeOfListItem(DriveNodeListItem $driveNodeListItem): DriveNode
    {
        $driveNode = DriveNode::newInstance();
        $driveNode->id = $driveNodeListItem->id;
        $driveNode->driveSpaceId = $driveNodeListItem->driveSpaceId;
        $driveNode->parentNodeId = $driveNodeListItem->parentNodeId;
        $driveNode->nodeType = $driveNodeListItem->nodeType;
        $driveNode->name = $driveNodeListItem->name;
        $driveNode->nameSlot = $driveNodeListItem->name;
        $driveNode->description = $driveNodeListItem->description;
        $driveNode->setTagList($driveNodeListItem->tags);
        $driveNode->isSystem = $driveNodeListItem->isSystem;
        $driveNode->isContentUntrusted = $driveNodeListItem->isContentUntrusted;
        $driveNode->childCount = (int)($driveNodeListItem->childCount ?? 0);
        $driveNode->createdByPrincipalKey = $driveNodeListItem->createdByPrincipalKey;
        return $driveNode;
    }

    /**
     * G1–G3
     *
     * @param int[] $driveNodeIds
     */
    protected function applyBulkAction(DriveSpace $driveSpace, string $action, array $driveNodeIds, ?int $targetFolderNodeId = null): DriveNodeBulkResult
    {
        $body = ['driveNodeIds' => $driveNodeIds];
        if ($targetFolderNodeId !== null) {
            $body['targetFolderNodeId'] = $targetFolderNodeId;
        }
        $driveServiceResponse = $this->writeToService('POST', '/spaces/' . (int)$driveSpace->id . '/nodes/' . $action, $body);
        return $driveServiceResponse->hydrate('result', DriveNodeBulkResult::class) ?? new DriveNodeBulkResult();
    }

    /** C6 of a plain path in a space; null when a segment is missing or the space is not readable */
    protected function resolvePathInSpace(int $driveSpaceId, string $path): ?DriveNodeDetails
    {
        try {
            $driveServiceResponse = $this->readFromService('GET', '/spaces/' . $driveSpaceId . '/resolve', ['path' => $path]);
        } catch (DriveLocationNotFoundException|DriveServiceNotFoundException) {
            return null;
        }
        $driveNodeListItem = $driveServiceResponse->hydrate('item', DriveNodeListItem::class);
        return $driveNodeListItem instanceof DriveNodeListItem ? $this->findNodeDetails($driveNodeListItem->id) : null;
    }

    /**
     * Keeps the nodes carrying every tag (the service filters no tags)
     *
     * @param string[] $tags
     */
    protected function keepTaggedNodes(DriveNodeListPage $driveNodeListPage, array $tags): void
    {
        $tags = array_values(array_map(static fn(string $tag): string => mb_strtolower(trim($tag)), $tags));
        $keptNodes = new DriveNodes();
        $keptNodeIds = [];
        foreach ($driveNodeListPage->driveNodes->getElements() as $driveNode) {
            if (array_diff($tags, $driveNode->getTagList()) === []) {
                $keptNodes->add($driveNode);
                $keptNodeIds[(int)$driveNode->id] = true;
            }
        }
        $keptItems = new DriveNodeListItems();
        foreach ($driveNodeListPage->items->getElements() as $driveNodeListItem) {
            if (isset($keptNodeIds[$driveNodeListItem->id])) {
                $keptItems->add($driveNodeListItem);
            }
        }
        $driveNodeListPage->driveNodes = $keptNodes;
        $driveNodeListPage->items = $keptItems;
    }

    protected function wrapItem(DriveNodeListItem $driveNodeListItem): DriveNodeListItems
    {
        $driveNodeListItems = new DriveNodeListItems();
        $driveNodeListItems->add($driveNodeListItem);
        return $driveNodeListItems;
    }

    public function getDriveSpacesService(): DriveSpacesService
    {
        /** @var DriveSpacesService $driveSpacesService */
        $driveSpacesService = DDDService::instance()->getService(DriveSpacesService::class);
        return $driveSpacesService;
    }

    public function getDriveHostUrlsService(): DriveHostUrlsService
    {
        /** @var DriveHostUrlsService $driveHostUrlsService */
        $driveHostUrlsService = DDDService::instance()->getService(DriveHostUrlsService::class);
        return $driveHostUrlsService;
    }

    public function getDriveServiceSettingsService(): DriveServiceSettingsService
    {
        /** @var DriveServiceSettingsService $driveServiceSettingsService */
        $driveServiceSettingsService = DDDService::instance()->getService(DriveServiceSettingsService::class);
        return $driveServiceSettingsService;
    }
}
