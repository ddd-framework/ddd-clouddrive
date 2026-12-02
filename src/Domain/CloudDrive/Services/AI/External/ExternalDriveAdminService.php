<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\AI\External;

use DDD\Domain\AI\Libs\Connections\AgentConnectionDriveSearchFilters;
use DDD\Domain\AI\Entities\Connections\Adapters\AgentConnectionDriveItem;
use DDD\Domain\AI\Entities\Connections\Adapters\AgentConnectionDriveItems;
use DDD\Domain\AI\Entities\Connections\Adapters\AgentConnectionSendResult;
use DDD\Domain\AI\Entities\Connections\AgentConnection;
use DDD\Domain\AI\Entities\Connections\AgentConnectionAction;
use DDD\Domain\AI\Entities\Connections\AgentConnectionDriveRoot;
use DDD\Domain\AI\Entities\Connections\AgentConnectionPermission;
use DDD\Domain\AI\Entities\Connections\AgentConnectionProviderCall;
use DDD\Domain\AI\Entities\Connections\AgentConnectionStepArguments;
use DDD\Domain\AI\Entities\Connections\AgentConnectionsConfiguration;
use DDD\Domain\AI\Entities\Drives\AgentDriveMount;
use DDD\Domain\AI\Exceptions\Connections\AgentConnectionProviderException;
use DDD\Domain\AI\Exceptions\Connections\AgentConnectionRefusedException;
use DDD\Domain\AI\Libs\Connections\AgentConnectionDriveReach;
use DDD\Domain\AI\Services\Connections\AgentConnectionDriveReleasesService;
use DDD\Domain\AI\Services\Connections\AgentConnectionDriveScopeService;
use DDD\Domain\AI\Services\Connections\AgentConnectionDriveStepsService;
use DDD\Domain\AI\Services\Connections\AgentConnectionOperation;
use DDD\Domain\AI\Services\Connections\AgentConnectionOperationsService;
use DDD\Domain\AI\Services\Connections\AgentConnectionReach;
use DDD\Domain\AI\Services\Connections\AgentConnectionsService;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\Content\DriveContentDelivery;
use DDD\Domain\CloudDrive\Entities\Content\DriveContentGrant;
use DDD\Domain\CloudDrive\Entities\Content\DriveExternalContentToken;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalConnectionListItem;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalContentDelivery;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalConnectionListItems;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalItem;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalItems;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalItemDetails;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalItemsPage;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalNodeListItem;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalNodeListItems;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalRendition;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalSpace;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalSpaceFacts;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalSpaceListItem;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalSpaceListItems;
use DDD\Domain\CloudDrive\Entities\Imports\DriveImportOptions;
use DDD\Domain\CloudDrive\Entities\Imports\DriveImportResult;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveFileFamily;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileCopyOrigin;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileVersion;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchRequest;
use DDD\Domain\CloudDrive\Entities\Renditions\DriveOfficeRendition;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpaces;
use DDD\Domain\CloudDrive\Exceptions\DriveExternalSpaceUnavailableException;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceNotFoundException;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpaceQuota;
use DDD\Domain\CloudDrive\Entities\Uploads\DriveTransferSettings;
use DDD\Domain\CloudDrive\Entities\Uploads\DriveUploadRequest;
use DDD\Domain\CloudDrive\Entities\Uploads\DriveUploadReservation;
use DDD\Domain\CloudDrive\Services\DriveContentGrantsService;
use DDD\Domain\CloudDrive\Services\DriveContentTokensService;
use DDD\Domain\CloudDrive\Services\DriveImportsService;
use DDD\Domain\CloudDrive\Services\DriveServiceSettingsService;
use DDD\Domain\CloudDrive\Services\DriveNodesService;
use DDD\Domain\CloudDrive\Services\External\DriveExternalItemsService;
use DDD\Domain\Common\Entities\Files\Sources\FileAudience;
use DDD\Domain\Common\Entities\Files\Sources\FileContent;
use DDD\Domain\Common\Entities\Files\Sources\FileFacts;
use DDD\Domain\Common\Entities\Files\Sources\FileFamily;
use DDD\Domain\Common\Entities\Files\Sources\FileReference;
use DDD\Infrastructure\Base\DateTime\DateTime;
use DDD\Infrastructure\Cache\Cache;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\ForbiddenException;
use DDD\Infrastructure\Exceptions\InternalErrorException;
use DDD\Infrastructure\Exceptions\NotFoundException;
use DDD\Infrastructure\ObjectStorage\ObjectStorageUploadedPart;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;
use Throwable;

/**
 * An EXTERNAL space (a released root of a drive connection) for a person in the file manager: the spaces with their
 * facts, folders, items, search, content, uploads, new folder, rename, move, trash and the copy into one of our own
 * spaces.
 *
 * Who may do what is the connection's answer alone, never the drive's space rights: every method takes the acting
 * account and first asks {@see ExternalDriveSpacesService::requireReachOfSpaceForPerson()} (the owner, or a release —
 * to an agent space the account is a member of — whose roots hold the space's root). Every provider call runs through
 * the AgentConnections gate with that reach: reads through `runRead` (level READ, roots, audit), writes through
 * `runPersonStep` (the level of the operation, roots, stage guard, audit; the person's click is the yes). The mirror
 * and the blobs are system rows: they are written with the rights switched off after that check.
 */
class ExternalDriveAdminService extends Service
{
    public const int DEFAULT_CHILDREN_LIMIT = 200;

    public const int MAX_CHILDREN_LIMIT = 1000;

    public const int MAX_KNOWN_FOLDERS = 5000;

    public const int DEFAULT_SEARCH_LIMIT = 50;

    public const int MAX_SEARCH_LIMIT = 100;

    public const int MAX_PATH_DEPTH = 60;

    /** @var int How long the path above a folder root is kept before it is read at the provider again */
    public const int ROOT_PATH_CACHE_SECONDS = 600;

    public const string ROOT_PATH_CACHE_KEY_PREFIX = 'clouddrive_external_root_path_';

    /** @var int Between two scans of an upload whose scan could not run yet */
    public const int SCAN_RETRY_MICROSECONDS = 2000000;

    /**
     * @var int Lifetime of the lock one completion of an upload holds (it is released when the completion ends; a
     * request that died frees the upload after this time)
     */
    public const int COMPLETION_LOCK_SECONDS = 300;

    /** @var float How long a second completion of the same upload waits for the running one before it is refused */
    public const float COMPLETION_LOCK_WAIT_SECONDS = 20.0;

    public const int COMPLETION_LOCK_RETRY_MICROSECONDS = 250000;

    public const string COMPLETION_LOCK_KEY_PREFIX = 'clouddrive_external_upload_completion_';

    /** @var string The token of a completion that runs without a lock (no cache that locks across hosts) */
    public const string NO_COMPLETION_LOCK = '';

    /** @var string What a completion answers for an upload that is closed and not recognisable as arrived */
    public const string CLOSED_UPLOAD_MESSAGE = 'This upload is closed: it may already have arrived. Reload the folder; if the file is missing or still shows the old content, upload it again.';

    /** @var string Labels where a copy came from (`external/<mirror item id>`): no file source of that name is registered */
    public const string ORIGIN_SOURCE_NAME = DriveFileVersion::IMPORT_SOURCE_NAME_EXTERNAL;

    /** @var string[] The purposes a person is granted external content for */
    public const array CONTENT_PURPOSES = [DriveContentGrant::PURPOSE_DOWNLOAD, DriveContentGrant::PURPOSE_INLINE];

    /** @var array<string, string> The family of a native document in a list */
    public const array FAMILY_BY_NATIVE_KIND = [
        AgentConnectionDriveItem::KIND_GOOGLE_DOC => DriveFileFamily::FAMILY_DOCUMENT,
        AgentConnectionDriveItem::KIND_GOOGLE_SHEET => DriveFileFamily::FAMILY_SPREADSHEET,
        AgentConnectionDriveItem::KIND_GOOGLE_SLIDES => DriveFileFamily::FAMILY_PRESENTATION,
        AgentConnectionDriveItem::KIND_GOOGLE_OTHER => DriveFileFamily::FAMILY_OTHER,
    ];

    /** @var string[] The extensions of Office files the drive service converts to a PDF (K14) */
    public const array OFFICE_RENDITION_EXTENSIONS = ['docx', 'odt', 'xlsx', 'ods', 'pptx', 'odp'];

    /** @var string[] The native kinds the provider exports as a PDF */
    public const array KINDS_WITH_PDF_EXPORT = [
        AgentConnectionDriveItem::KIND_GOOGLE_DOC,
        AgentConnectionDriveItem::KIND_GOOGLE_SHEET,
        AgentConnectionDriveItem::KIND_GOOGLE_SLIDES,
    ];

    /** @var array<string, string> A filter of a person's search ({@see DriveSearchRequest}) → the provider search's filter it becomes */
    public const array PROVIDER_FILTERS_BY_REQUEST_FILTER = [
        DriveSearchRequest::FILTER_KINDS => AgentConnectionDriveSearchFilters::FILTER_TYPES,
        DriveSearchRequest::FILTER_CHANGED_SINCE => AgentConnectionDriveSearchFilters::FILTER_MODIFIED_FROM,
        DriveSearchRequest::FILTER_CHANGED_UNTIL => AgentConnectionDriveSearchFilters::FILTER_MODIFIED_TO,
        DriveSearchRequest::FILTER_MIN_SIZE_BYTES => AgentConnectionDriveSearchFilters::FILTER_MIN_SIZE_BYTES,
        DriveSearchRequest::FILTER_MAX_SIZE_BYTES => AgentConnectionDriveSearchFilters::FILTER_MAX_SIZE_BYTES,
    ];

    /** @var array<int, array<int, string>> The agent's mount names of the account's places for this request, by account id and space id (per-request cache, never serialised or returned) */
    protected array $agentMountNamesByAccountId = [];

    // ── spaces ──────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * The external spaces the account reaches, by display name: its own drive connections and the ones released to an
     * agent space it is a member of, each root the release that holds it allows. A connection that is expired or
     * paused is listed with its status (nothing of it can be read until it is connected again).
     */
    public function findSpaceListItemsOfAccount(int $accountId, bool $managesSystemConnections = false): DriveExternalSpaceListItems
    {
        $driveExternalSpaceListItems = new DriveExternalSpaceListItems();
        // the list also shows the places of a connection in ERROR (locked, with the way to connect it again); the agent's
        // mount names stay those of the places it reaches
        $listedSpaces = $this->getSpacesService()->findListedSpacesOfAccount($accountId, AgentConnectionReach::ofPerson());
        $this->rememberAgentMountNames($accountId, $this->getSpacesService()->findReachableSpacesOfAccount($accountId, AgentConnectionReach::ofPerson()));
        foreach ($listedSpaces->getElements() as $driveSpace) {
            $driveExternalSpaceListItem = $this->findSpaceListItem($driveSpace, $accountId, $managesSystemConnections);
            if ($driveExternalSpaceListItem !== null) {
                $driveExternalSpaceListItems->add($driveExternalSpaceListItem);
            }
        }
        $driveExternalSpaceListItems->sort([static::class, 'compareSpaceListItems']);
        return $driveExternalSpaceListItems;
    }

    /**
     * One external space with its facts for the account.
     *
     * @throws NotFoundException no external space of that id
     * @throws ForbiddenException the account does not reach it
     */
    public function requireSpaceListItem(int $driveSpaceId, int $accountId, bool $managesSystemConnections = false): DriveExternalSpaceListItem
    {
        $driveSpace = $this->requireSpace($driveSpaceId);
        $this->rememberAgentMountNames($accountId, $this->getSpacesService()->findReachableSpacesOfAccount($accountId, AgentConnectionReach::ofPerson()));
        // a place of a connection in ERROR opens too (locked); its content routes refuse it before any provider call
        foreach ($this->getSpacesService()->findListedSpacesOfAccount($accountId, AgentConnectionReach::ofPerson())->getElements() as $reachableSpace) {
            if ((int)$reachableSpace->id !== (int)$driveSpace->id) {
                continue;
            }
            $driveExternalSpaceListItem = $this->findSpaceListItem($reachableSpace, $accountId, $managesSystemConnections);
            if ($driveExternalSpaceListItem !== null) {
                return $driveExternalSpaceListItem;
            }
        }
        throw new ForbiddenException('This external drive is not released for you.');
    }

    /**
     * The external space of an id (read without the drive's rights: they never reach an external space; the caller
     * asks the connection next).
     *
     * @throws NotFoundException
     */
    public function requireSpace(int $driveSpaceId): DriveSpace
    {
        $driveSpace = $this->findSpace($driveSpaceId);
        if ($driveSpace === null) {
            throw new NotFoundException(sprintf('External drive space %d not found.', $driveSpaceId));
        }
        return $driveSpace;
    }

    /** The space as a picker draws it, or null when its binding or connection is gone or the account's level is OFF */
    protected function findSpaceListItem(DriveSpace $driveSpace, int $accountId, bool $managesSystemConnections = false): ?DriveExternalSpaceListItem
    {
        $driveExternalSpace = $this->getSpacesService()->findBindingOfSpace((int)$driveSpace->id);
        $agentConnection = $driveExternalSpace !== null ? $this->getAgentConnectionsService()->findIgnoringRights((int)$driveExternalSpace->agentConnectionId) : null;
        if ($driveExternalSpace === null || !$agentConnection instanceof AgentConnection) {
            return null;
        }
        $driveExternalSpaceFacts = $this->buildSpaceFacts($driveSpace, $driveExternalSpace, $agentConnection, $accountId, $managesSystemConnections);
        if ($driveExternalSpaceFacts->level === AgentConnectionPermission::LEVEL_OFF) {
            return null;
        }
        $rootItem = $this->getContentService()->findOrCreateRootItem($driveSpace);
        $driveExternalSpaceListItem = new DriveExternalSpaceListItem();
        $driveExternalSpaceListItem->id = (int)$driveSpace->id;
        $driveExternalSpaceListItem->title = $driveSpace->title;
        $driveExternalSpaceListItem->displayName = $this->buildSpaceDisplayName($driveSpace, $driveExternalSpaceFacts);
        $driveExternalSpaceListItem->groupLabel = $this->buildSpaceGroupLabel();
        $driveExternalSpaceListItem->displayGroup = DriveExternalSpaceListItem::DISPLAY_GROUP;
        $driveExternalSpaceListItem->spaceKind = $driveSpace->spaceKind;
        $driveExternalSpaceListItem->audience = $driveSpace->audience;
        $driveExternalSpaceListItem->rootNodeId = (int)$rootItem->id;
        // an external space holds no versions: its used bytes are cached renditions, nothing to split
        $driveExternalSpaceListItem->quota = static::buildSpaceQuota($driveSpace);
        $driveExternalSpaceListItem->canWrite = $driveExternalSpaceFacts->canWrite;
        $driveExternalSpaceListItem->canManage = false;
        $driveExternalSpaceListItem->external = $driveExternalSpaceFacts;
        return $driveExternalSpaceListItem;
    }

    /** The name a picker shows: the stored title (the connection, with the root's name when it has several roots). A host overrides it. */
    protected function buildSpaceDisplayName(DriveSpace $driveSpace, DriveExternalSpaceFacts $driveExternalSpaceFacts): string
    {
        return trim((string)$driveSpace->title) !== '' ? (string)$driveSpace->title : $driveExternalSpaceFacts->rootName;
    }

    /** The group external spaces are listed under (English; a host overrides it or translates by the group code) */
    protected function buildSpaceGroupLabel(): string
    {
        return DriveExternalSpaceListItem::GROUP_LABEL;
    }

    /**
     * The facts of a space for the account: the connection, the root, and the level the account's reach has for this
     * root (the release that holds the root decides it). The root is read at the provider once (its link, whether it
     * is a shared drive) and kept on its mirror row.
     */
    protected function buildSpaceFacts(DriveSpace $driveSpace, DriveExternalSpace $driveExternalSpace, AgentConnection $agentConnection, int $accountId, bool $managesSystemConnections = false): DriveExternalSpaceFacts
    {
        $rootItemId = (string)$driveExternalSpace->externalRootItemId;
        $level = $this->getAgentConnectionsService()->getEffectiveLevel($agentConnection, AgentConnectionPermission::CAPABILITY_FILES, $accountId, AgentConnectionReach::ofPerson($rootItemId));
        $agentConnectionDriveRoot = $this->findDriveRoot($agentConnection, $rootItemId);
        $driveExternalSpaceFacts = new DriveExternalSpaceFacts();
        $driveExternalSpaceFacts->provider = (string)$agentConnection->provider;
        $driveExternalSpaceFacts->agentConnectionId = (int)$agentConnection->id;
        $driveExternalSpaceFacts->connectionName = $agentConnection->getLabel();
        $driveExternalSpaceFacts->accountLabel = $agentConnection->externalAddress;
        $driveExternalSpaceFacts->driveRootId = isset($agentConnectionDriveRoot->id) ? (int)$agentConnectionDriveRoot->id : null;
        $driveExternalSpaceFacts->rootItemId = $rootItemId;
        $driveExternalSpaceFacts->level = $level;
        $driveExternalSpaceFacts->status = (string)$agentConnection->status;
        $isUsable = $agentConnection->isUsable();
        $driveExternalSpaceFacts->canWrite = $isUsable && static::isLevelEnoughFor($level, AgentConnectionAction::OPERATION_CREATE);
        $driveExternalSpaceFacts->canTrash = $isUsable && static::isLevelEnoughFor($level, AgentConnectionAction::OPERATION_DELETE);
        $rootItem = $this->getContentService()->findOrCreateRootItem($driveSpace);
        if ($isUsable && $level !== AgentConnectionPermission::LEVEL_OFF && ($rootItem->mimeType ?? null) === null) {
            $rootItem = $this->readRootFacts($driveSpace, $rootItem, $accountId);
        }
        $driveExternalSpaceFacts->rootKind = ($rootItem->mimeType ?? null) === ExternalDriveContentService::SHARED_DRIVE_ROOT_MIME_TYPE
            ? DriveExternalSpaceFacts::ROOT_KIND_SHARED_DRIVE
            : DriveExternalSpaceFacts::ROOT_KIND_FOLDER;
        $driveExternalSpaceFacts->webViewLink = $rootItem->webViewLink ?? null;
        $rootName = trim((string)($agentConnectionDriveRoot->itemName ?? ''));
        $driveExternalSpaceFacts->rootName = $rootName !== '' ? $rootName : (string)($rootItem->displayName ?? $driveSpace->title);
        $driveExternalSpaceFacts->visibility = $this->getAgentConnectionsService()->getVisibility($agentConnection);
        $driveExternalSpaceFacts->ownerLabel = $this->findOwnerLabel($agentConnection);
        $driveExternalSpaceFacts->statusSince = $this->findStatusSince($agentConnection);
        $driveExternalSpaceFacts->canReconnect = $this->mayAccountManageConnection($agentConnection, $accountId, $managesSystemConnections);
        $driveExternalSpaceFacts->agentMountName = $this->findAgentMountName($driveSpace, $accountId);
        // the folders above a released folder are the owner's: only the owner or a manager of the connection sees their names
        if ($isUsable && $level !== AgentConnectionPermission::LEVEL_OFF
            && $driveExternalSpaceFacts->rootKind === DriveExternalSpaceFacts::ROOT_KIND_FOLDER
            && ($rootItem->mimeType ?? null) !== null
            && $this->mayAccountSeeRootPath($agentConnection, $accountId, $managesSystemConnections)
        ) {
            $driveExternalSpaceFacts->rootPath = $this->findRootPath($driveSpace, $rootItemId, $accountId);
        }
        return $driveExternalSpaceFacts;
    }

    /**
     * Whether the account sees the path above a released folder root: the owner of a connection an account owns, or
     * an account that manages the agent's system connections (the same two cases as the manage check of the
     * connections admin; `$managesSystemConnections` is the mount's answer for the signed-in account).
     */
    protected function mayAccountSeeRootPath(AgentConnection $agentConnection, int $accountId, bool $managesSystemConnections): bool
    {
        if ($agentConnection->isAgentOwned()) {
            return $managesSystemConnections;
        }
        return (int)$agentConnection->accountId === $accountId;
    }

    /** The owning account's name for a connection an account owns (the drive's own names hook), else null */
    protected function findOwnerLabel(AgentConnection $agentConnection): ?string
    {
        if ($agentConnection->isAgentOwned() || ($agentConnection->accountId ?? null) === null) {
            return null;
        }
        $ownerAccountId = (int)$agentConnection->accountId;
        $ownerLabel = trim((string)($this->findAccountDisplayNames([$ownerAccountId])[$ownerAccountId] ?? ''));
        return $ownerLabel !== '' ? $ownerLabel : null;
    }

    /**
     * Display names of accounts by id: the host's names hook of the drive (`DriveNodesService::findAccountDisplayNames()`,
     * which a host overrides); none while the client offers no such hook
     *
     * @param int[] $accountIds
     * @return string[]
     */
    protected function findAccountDisplayNames(array $accountIds): array
    {
        $driveNodesService = DDDService::instance()->getService(DriveNodesService::class);
        return is_object($driveNodesService) && method_exists($driveNodesService, 'findAccountDisplayNames') ? (array)$driveNodesService->findAccountDisplayNames($accountIds) : [];
    }

    /**
     * Since when a connection is not usable: its last error (`lastErrorAt`, stamped when it expired or was paused
     * after errors) while it is not CONNECTED; null while it is, and when nothing was stamped (a manual pause).
     */
    protected function findStatusSince(AgentConnection $agentConnection): ?DateTime
    {
        return $agentConnection->status !== AgentConnection::STATUS_CONNECTED ? ($agentConnection->lastErrorAt ?? null) : null;
    }

    /**
     * Whether the account may manage (and connect again) a connection: the owner of a connection an account owns; for
     * a system connection an account that manages the agent's system connections. The status does not matter.
     */
    protected function mayAccountManageConnection(AgentConnection $agentConnection, int $accountId, bool $managesSystemConnections): bool
    {
        if ($agentConnection->isAgentOwned()) {
            return $managesSystemConnections;
        }
        return ($agentConnection->accountId ?? null) !== null && (int)$agentConnection->accountId === $accountId;
    }

    // ── connections ─────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Every drive connection the account reaches as a person ({@see AgentConnectionReach::ofPerson()}: its own, and
     * the ones released to an agent space it is a member of), also one with no released root and one that is expired
     * or paused, each with its number of places. A connection is a drive connection when the account's FILES level
     * is not OFF. Another account's private connection (no release) is never in it, whatever the account's role.
     * Built from the stored rows only, no provider call. `$driveExternalSpaceListItems` (the account's listed spaces)
     * gives the number of places; without it the reachable spaces are counted.
     */
    public function findConnectionListItemsOfAccount(int $accountId, bool $managesSystemConnections = false, ?DriveExternalSpaceListItems $driveExternalSpaceListItems = null): DriveExternalConnectionListItems
    {
        $driveExternalConnectionListItems = new DriveExternalConnectionListItems();
        if (!AgentConnectionsConfiguration::current()->isEnabled()) {
            return $driveExternalConnectionListItems;
        }
        $placeCountsByConnectionId = $driveExternalSpaceListItems !== null
            ? static::countPlacesOfListItems($driveExternalSpaceListItems)
            : $this->countReachablePlaces($accountId);
        $agentConnectionsService = $this->getAgentConnectionsService();
        // a connection in ERROR is listed too: the screen shows it as a locked place with "Reconnect"
        foreach ($agentConnectionsService->findListedConnectionsOfAccount($accountId, AgentConnectionReach::ofPerson())->getElements() as $agentConnection) {
            if (!$this->isConnectionShownToAccount($agentConnection, $accountId)) {
                continue;
            }
            $driveExternalConnectionListItem = $this->buildConnectionListItem($agentConnection, $accountId, $managesSystemConnections, $placeCountsByConnectionId[(int)$agentConnection->id] ?? 0);
            $driveExternalConnectionListItems->add($driveExternalConnectionListItem);
        }
        $driveExternalConnectionListItems->sort([static::class, 'compareConnectionListItems']);
        return $driveExternalConnectionListItems;
    }

    /**
     * One connection as the list of connected drives shows it to the account, or null when the list would not show it
     * (gone, not released to the account, files OFF, another stage): the same filter as
     * {@see findConnectionListItemsOfAccount()}.
     */
    public function findReachableConnectionListItem(int $agentConnectionId, int $accountId, bool $managesSystemConnections = false): ?DriveExternalConnectionListItem
    {
        if (!AgentConnectionsConfiguration::current()->isEnabled()) {
            return null;
        }
        foreach ($this->getAgentConnectionsService()->findListedConnectionsOfAccount($accountId, AgentConnectionReach::ofPerson())->getElements() as $agentConnection) {
            if ((int)$agentConnection->id !== $agentConnectionId) {
                continue;
            }
            return $this->isConnectionShownToAccount($agentConnection, $accountId)
                ? $this->buildConnectionListItem($agentConnection, $accountId, $managesSystemConnections, 0)
                : null;
        }
        return null;
    }

    /** Whether the list of connected drives shows the (listed) connection to the account: a reach with files not OFF */
    protected function isConnectionShownToAccount(AgentConnection $agentConnection, int $accountId): bool
    {
        $agentConnectionsService = $this->getAgentConnectionsService();
        $agentConnectionAccess = $agentConnectionsService->getAccessOfAccount($agentConnection, $accountId, AgentConnectionReach::ofPerson(), AgentConnectionPermission::CAPABILITY_FILES);
        return $agentConnectionAccess !== null
            && $agentConnectionsService->getEffectiveLevel($agentConnection, AgentConnectionPermission::CAPABILITY_FILES, $accountId, AgentConnectionReach::ofPerson()) !== AgentConnectionPermission::LEVEL_OFF;
    }

    /**
     * Completes the origin of a copy from a connected drive for the account: the connection's name and account while
     * the account still reaches the connection ({@see findReachableConnectionListItem()}), the original name, path and
     * link while the copied item is still mirrored in a place the account has listed. Otherwise the origin keeps the
     * provider snapshot only.
     */
    public function completeCopyOrigin(DriveFileCopyOrigin $driveFileCopyOrigin, DriveFileVersion $driveFileVersion, int $accountId): void
    {
        if ($driveFileVersion->importAgentConnectionId === null) {
            return;
        }
        $agentConnectionId = (int)$driveFileVersion->importAgentConnectionId;
        $driveExternalConnectionListItem = $this->findReachableConnectionListItem($agentConnectionId, $accountId);
        if ($driveExternalConnectionListItem === null) {
            return;
        }
        $driveFileCopyOrigin->isConnectionReachable = true;
        $driveFileCopyOrigin->agentConnectionId = $agentConnectionId;
        $driveFileCopyOrigin->connectionName = $driveExternalConnectionListItem->connectionName;
        $driveFileCopyOrigin->accountLabel = $driveExternalConnectionListItem->accountLabel;
        $driveExternalItem = $this->findMirroredItemOfCopy($driveFileVersion);
        if ($driveExternalItem === null || $driveExternalItem->driveSpaceId === null) {
            return;
        }
        $driveExternalSpace = $this->getSpacesService()->findBindingOfSpace((int)$driveExternalItem->driveSpaceId);
        if ($driveExternalSpace === null || (int)$driveExternalSpace->agentConnectionId !== $agentConnectionId) {
            return;
        }
        foreach ($this->getSpacesService()->findListedSpacesOfAccount($accountId, AgentConnectionReach::ofPerson())->getElements() as $listedSpace) {
            if ((int)$listedSpace->id === (int)$driveExternalItem->driveSpaceId) {
                $driveFileCopyOrigin->originalName = $driveExternalItem->displayName;
                $driveFileCopyOrigin->originalPath = $driveExternalItem->path;
                $driveFileCopyOrigin->webViewLink = $driveExternalItem->webViewLink;
                return;
            }
        }
    }

    /** The mirror row the copy was made from (its id is the version's import reference), read without the drive's rights */
    protected function findMirroredItemOfCopy(DriveFileVersion $driveFileVersion): ?DriveExternalItem
    {
        $importSourceReference = (string)($driveFileVersion->importSourceReference ?? '');
        if ($driveFileVersion->importSourceName !== static::ORIGIN_SOURCE_NAME || !ctype_digit($importSourceReference)) {
            return null;
        }
        /** @var DriveExternalItemsService $driveExternalItemsService */
        $driveExternalItemsService = DDDService::instance()->getService(DriveExternalItemsService::class);
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            $driveExternalItem = $driveExternalItemsService->find((int)$importSourceReference, false);
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
        return $driveExternalItem instanceof DriveExternalItem ? $driveExternalItem : null;
    }

    protected function buildConnectionListItem(AgentConnection $agentConnection, int $accountId, bool $managesSystemConnections, int $placeCount): DriveExternalConnectionListItem
    {
        $driveExternalConnectionListItem = new DriveExternalConnectionListItem();
        $driveExternalConnectionListItem->agentConnectionId = (int)$agentConnection->id;
        $driveExternalConnectionListItem->provider = (string)$agentConnection->provider;
        $driveExternalConnectionListItem->connectionName = $agentConnection->getLabel();
        $driveExternalConnectionListItem->accountLabel = $agentConnection->externalAddress;
        $driveExternalConnectionListItem->status = (string)$agentConnection->status;
        $driveExternalConnectionListItem->statusSince = $this->findStatusSince($agentConnection);
        $driveExternalConnectionListItem->visibility = $this->getAgentConnectionsService()->getVisibility($agentConnection);
        $driveExternalConnectionListItem->ownerLabel = $this->findOwnerLabel($agentConnection);
        $driveExternalConnectionListItem->isOwn = !$agentConnection->isAgentOwned() && ($agentConnection->accountId ?? null) !== null && (int)$agentConnection->accountId === $accountId;
        $driveExternalConnectionListItem->canReconnect = $this->mayAccountManageConnection($agentConnection, $accountId, $managesSystemConnections);
        $driveExternalConnectionListItem->canManage = $driveExternalConnectionListItem->canReconnect;
        $driveExternalConnectionListItem->placeCount = $placeCount;
        return $driveExternalConnectionListItem;
    }

    /** @return array<int, int> the listed places by connection id */
    protected static function countPlacesOfListItems(DriveExternalSpaceListItems $driveExternalSpaceListItems): array
    {
        $placeCountsByConnectionId = [];
        foreach ($driveExternalSpaceListItems->getElements() as $driveExternalSpaceListItem) {
            $agentConnectionId = $driveExternalSpaceListItem->external->agentConnectionId;
            $placeCountsByConnectionId[$agentConnectionId] = ($placeCountsByConnectionId[$agentConnectionId] ?? 0) + 1;
        }
        return $placeCountsByConnectionId;
    }

    /** @return array<int, int> the reachable external spaces of the account by connection id (bindings only, no provider call) */
    protected function countReachablePlaces(int $accountId): array
    {
        $placeCountsByConnectionId = [];
        $spacesService = $this->getSpacesService();
        foreach ($spacesService->findListedSpacesOfAccount($accountId, AgentConnectionReach::ofPerson())->getElements() as $driveSpace) {
            $driveExternalSpace = $spacesService->findBindingOfSpace((int)$driveSpace->id);
            if ($driveExternalSpace !== null) {
                $agentConnectionId = (int)$driveExternalSpace->agentConnectionId;
                $placeCountsByConnectionId[$agentConnectionId] = ($placeCountsByConnectionId[$agentConnectionId] ?? 0) + 1;
            }
        }
        return $placeCountsByConnectionId;
    }

    // ── the agent's paths ───────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Keeps the agent's mount names of the account's places for this request: the names the agent's mounts take
     * ({@see ExternalDriveAgentStoreService::buildReadableMountNames()}: the released folder's name, else the whole
     * title, else the numbered name) over every place the account reaches.
     */
    protected function rememberAgentMountNames(int $accountId, DriveSpaces $reachableSpaces): void
    {
        $titlesBySpaceId = [];
        $numberedNamesBySpaceId = [];
        foreach ($reachableSpaces->getElements() as $reachableSpace) {
            $titlesBySpaceId[(int)$reachableSpace->id] = (string)$reachableSpace->title;
            $numberedNamesBySpaceId[(int)$reachableSpace->id] = $this->getSpacesService()->buildMountName($reachableSpace);
        }
        $this->agentMountNamesByAccountId[$accountId] = ExternalDriveAgentStoreService::buildReadableMountNames($titlesBySpaceId, $numberedNamesBySpaceId);
    }

    /**
     * The mount the agent reads a space under (`drivespaces/<name>/`), as its mounts name it for the account's places;
     * the numbered name for a space the account does not reach (it never sees that space's content).
     */
    public function findAgentMountName(DriveSpace $driveSpace, int $accountId): string
    {
        if (!isset($this->agentMountNamesByAccountId[$accountId][(int)$driveSpace->id])) {
            $this->rememberAgentMountNames($accountId, $this->getSpacesService()->findReachableSpacesOfAccount($accountId, AgentConnectionReach::ofPerson()));
        }
        return $this->agentMountNamesByAccountId[$accountId][(int)$driveSpace->id] ?? $this->getSpacesService()->buildMountName($driveSpace);
    }

    /** The agent's path of a mirror item: the mount, then the filesystem names below the root (its stored `path`) */
    public static function buildAgentPath(string $agentMountName, DriveExternalItem $driveExternalItem): string
    {
        return rtrim(AgentDriveMount::MOUNTED_SPACES_FOLDER . '/' . $agentMountName . '/' . trim((string)$driveExternalItem->path, '/'), '/');
    }

    // ── unusable connections ────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Why the content of a space cannot be read without asking the provider: the connection is EXPIRED, PAUSED or in
     * ERROR, or its root was found gone at the provider (root row LOST); null when nothing stored says so.
     */
    public function findUnavailableReasonCode(AgentConnection $agentConnection, string $rootItemId): ?string
    {
        $reasonCode = match ((string)$agentConnection->status) {
            AgentConnection::STATUS_EXPIRED => DriveExternalSpaceUnavailableException::REASON_CONNECTION_EXPIRED,
            AgentConnection::STATUS_PAUSED => DriveExternalSpaceUnavailableException::REASON_CONNECTION_PAUSED,
            AgentConnection::STATUS_ERROR => DriveExternalSpaceUnavailableException::REASON_CONNECTION_ERROR,
            default => null,
        };
        if ($reasonCode !== null || !$agentConnection->isUsable()) {
            return $reasonCode;
        }
        /** @var AgentConnectionDriveReleasesService $agentConnectionDriveReleasesService */
        $agentConnectionDriveReleasesService = DDDService::instance()->getService(AgentConnectionDriveReleasesService::class);
        $agentConnectionDriveRoot = $agentConnectionDriveReleasesService->findRoot($agentConnection, $rootItemId);
        return $agentConnectionDriveRoot !== null && $agentConnectionDriveRoot->status === AgentConnectionDriveRoot::STATUS_LOST
            ? DriveExternalSpaceUnavailableException::REASON_ROOT_GONE
            : null;
    }

    /**
     * Refuses a space whose content cannot be read with its reason, BEFORE any provider call: only for an account that
     * reaches the connection (anyone else gets the plain refusal of the reach check).
     *
     * @throws DriveExternalSpaceUnavailableException
     */
    protected function throwIfSpaceUnavailable(DriveSpace $driveSpace, int $accountId): void
    {
        if (!AgentConnectionsConfiguration::current()->isEnabled() || !$driveSpace->isExternal()) {
            return;
        }
        $driveExternalSpace = $this->getSpacesService()->findBindingOfSpace((int)$driveSpace->id);
        $agentConnection = $driveExternalSpace !== null ? $this->getAgentConnectionsService()->findIgnoringRights((int)$driveExternalSpace->agentConnectionId) : null;
        if ($driveExternalSpace === null || !$agentConnection instanceof AgentConnection) {
            return;
        }
        $reasonCode = $this->findUnavailableReasonCode($agentConnection, (string)$driveExternalSpace->externalRootItemId);
        if ($reasonCode === null
            || $this->getAgentConnectionsService()->getAccessOfAccount($agentConnection, $accountId, AgentConnectionReach::ofPerson(), AgentConnectionPermission::CAPABILITY_FILES) === null) {
            return;
        }
        $message = match ($reasonCode) {
            DriveExternalSpaceUnavailableException::REASON_CONNECTION_EXPIRED => sprintf('The connection "%s" has expired: it must be connected again before its files can be read.', $agentConnection->getLabel()),
            DriveExternalSpaceUnavailableException::REASON_CONNECTION_PAUSED => sprintf('The connection "%s" is paused: nothing of it is read until it is resumed.', $agentConnection->getLabel()),
            DriveExternalSpaceUnavailableException::REASON_ROOT_GONE => sprintf('The released folder of the connection "%s" no longer exists at the provider.', $agentConnection->getLabel()),
            default => sprintf('The connection "%s" is in error: it must be connected again before its files can be read.', $agentConnection->getLabel()),
        };
        throw DriveExternalSpaceUnavailableException::forReason($reasonCode, $message, (int)$agentConnection->id, (int)$driveSpace->id);
    }

    /**
     * The display names from the top of the connected account down to a FOLDER root (`My Drive/Clients/Reports`), or
     * null when a folder above the root is not readable or nothing lies above it. Read at the provider through the
     * gate (level, audit) and kept for {@see ROOT_PATH_CACHE_SECONDS}; a provider or gate refusal answers null. Only
     * ever asked for a root the account's access holds ({@see requireReach()}), and only for an account that may see
     * it ({@see mayAccountSeeRootPath()}).
     */
    protected function findRootPath(DriveSpace $driveSpace, string $rootItemId, int $accountId): ?string
    {
        $cachedRootPath = $this->findCachedRootPath((int)$driveSpace->id, $rootItemId);
        if ($cachedRootPath !== null) {
            return $cachedRootPath !== '' ? $cachedRootPath : null;
        }
        try {
            $driveReach = $this->requireReach($driveSpace, $accountId);
            /** @var string|null $rootPath */
            $rootPath = $this->getAgentConnectionOperationsService()->runRead(
                $this->getContentService()->buildReadOperation($driveReach, $accountId, AgentConnectionAction::OPERATION_READ, 'drive.readRootPath'),
                AgentConnectionProviderCall::of($this, 'readRootPathAtProvider', $driveReach, $rootItemId),
                $rootItemId
            );
        } catch (AgentConnectionRefusedException|AgentConnectionProviderException|ForbiddenException) {
            return null;
        }
        $this->storeCachedRootPath((int)$driveSpace->id, $rootItemId, (string)$rootPath);
        return $rootPath;
    }

    /**
     * The provider call of {@see findRootPath()}: walks the parents of a released root upwards and answers the names
     * from the top down to the root, or null when a parent is not readable or the root has none. It names folders
     * ABOVE the released root, so it proves nothing inside the roots: it must run only for a root of the given reach
     * (checked here) and its answer goes only to the connection's owner or manager.
     *
     * @throws AgentConnectionRefusedException a root the reach does not hold
     */
    public function readRootPathAtProvider(AgentConnectionDriveReach $driveReach, string $rootItemId): ?string
    {
        $rootIds = $this->getDriveScopeService()->requireRootIds($driveReach->agentConnection, $driveReach->agentConnectionAccess);
        if (!in_array($rootItemId, $rootIds, true)) {
            throw new AgentConnectionRefusedException('This folder is not released for you.');
        }
        $names = [];
        $currentItemId = $rootItemId;
        for ($depth = 0; $depth <= AgentConnectionDriveScopeService::MAXIMUM_ANCESTRY_DEPTH; $depth++) {
            try {
                $driveItem = $driveReach->driveAdapter->getDriveItem($currentItemId);
            } catch (AgentConnectionRefusedException) {
                return null;
            }
            array_unshift($names, $driveItem->name);
            $parentItemId = $driveItem->parentIds[0] ?? null;
            if ($parentItemId === null) {
                return count($names) > 1 ? implode('/', $names) : null;
            }
            $currentItemId = (string)$parentItemId;
        }
        return null;
    }

    /** The cached path above a root: null = not cached, '' = cached as "none" */
    protected function findCachedRootPath(int $driveSpaceId, string $rootItemId): ?string
    {
        $cachedRootPath = Cache::instance()->get(static::ROOT_PATH_CACHE_KEY_PREFIX . $driveSpaceId . '_' . sha1($rootItemId));
        return is_string($cachedRootPath) ? $cachedRootPath : null;
    }

    protected function storeCachedRootPath(int $driveSpaceId, string $rootItemId, string $rootPath): void
    {
        Cache::instance()->set(static::ROOT_PATH_CACHE_KEY_PREFIX . $driveSpaceId . '_' . sha1($rootItemId), $rootPath, static::ROOT_PATH_CACHE_SECONDS);
    }

    /**
     * Reads the root at the provider once for its facts. A provider or gate refusal leaves the facts without them:
     * one unreachable drive never empties the list of spaces (the next listing asks again).
     */
    protected function readRootFacts(DriveSpace $driveSpace, DriveExternalItem $rootItem, int $accountId): DriveExternalItem
    {
        try {
            $driveReach = $this->getSpacesService()->requireReachOfSpaceForPerson($driveSpace, $accountId);
            return $this->getContentService()->refreshItem($driveSpace, $driveReach, $rootItem, $accountId) ?? $rootItem;
        } catch (AgentConnectionRefusedException|AgentConnectionProviderException|ForbiddenException) {
            return $rootItem;
        }
    }

    /** Whether a FILES level is enough for an operation (CREATE and UPDATE write, DELETE trashes) */
    public static function isLevelEnoughFor(string $level, string $operation): bool
    {
        return AgentConnectionPermission::rankOfLevel($level) >= AgentConnectionPermission::rankOfLevel(AgentConnectionPermission::levelNeededFor($operation, false));
    }

    // ── reads ───────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * One page of a folder (the root when no folder is named): folders first, then by name. The folder is listed at
     * the provider again when the mirror is older than {@see ExternalDriveContentService::FOLDER_REFRESH_SECONDS}.
     *
     * @throws NotFoundException
     * @throws ForbiddenException
     * @throws BadRequestException
     */
    public function listChildren(DriveSpace $driveSpace, int $accountId, ?int $parentItemId = null, ?string $cursor = null, ?int $limit = null): DriveExternalItemsPage
    {
        $driveReach = $this->requireReach($driveSpace, $accountId);
        $folderItem = $this->requireFolderOfSpace($driveSpace, $driveReach, $accountId, $parentItemId);
        $children = array_values($this->findFreshChildren($driveSpace, $driveReach, $folderItem, $accountId)->getElements());
        usort($children, [static::class, 'compareChildItems']);
        $limit = max(1, min(static::MAX_CHILDREN_LIMIT, $limit ?? static::DEFAULT_CHILDREN_LIMIT));
        $offset = static::parseOffsetCursor($cursor);
        $pageItems = array_slice($children, $offset, $limit);
        $driveExternalItemsPage = new DriveExternalItemsPage();
        $driveExternalItemsPage->items = $this->buildListItems($driveSpace, static::toItemSet($pageItems), $this->findLevel($driveReach, $accountId), $this->findAgentMountName($driveSpace, $accountId));
        if ($offset + count($pageItems) < count($children)) {
            $driveExternalItemsPage->nextCursor = (string)($offset + count($pageItems));
        }
        return $driveExternalItemsPage;
    }

    /**
     * Every folder the mirror knows of the space, the root included, flat (a folder tree in one call; no provider
     * call beyond the first read of the root). A folder is known once its parent was listed or it was met by a search.
     *
     * @throws ForbiddenException
     */
    public function listKnownFolders(DriveSpace $driveSpace, int $accountId): DriveExternalItemsPage
    {
        $driveReach = $this->requireReach($driveSpace, $accountId);
        $contentService = $this->getContentService();
        $this->findRootItemWithFacts($driveSpace, $driveReach, $accountId);
        $folderItems = array_values($contentService->findKnownFolders($driveSpace, static::MAX_KNOWN_FOLDERS + 1)->getElements());
        $driveExternalItemsPage = new DriveExternalItemsPage();
        $driveExternalItemsPage->isTruncated = count($folderItems) > static::MAX_KNOWN_FOLDERS;
        $driveExternalItemsPage->items = $this->buildListItems($driveSpace, static::toItemSet(array_slice($folderItems, 0, static::MAX_KNOWN_FOLDERS)), $this->findLevel($driveReach, $accountId), $this->findAgentMountName($driveSpace, $accountId));
        return $driveExternalItemsPage;
    }

    /**
     * One item, read fresh at the provider and proved inside the roots, with its path and the folders above it.
     *
     * @throws NotFoundException the item does not exist (any more) or left the released folders
     * @throws ForbiddenException
     */
    public function getItemDetails(int $driveExternalItemId, int $accountId): DriveExternalItemDetails
    {
        $driveExternalItem = $this->requireItem($driveExternalItemId);
        $driveSpace = $this->requireSpace((int)$driveExternalItem->driveSpaceId);
        $driveReach = $this->requireReach($driveSpace, $accountId);
        $driveExternalItem = $this->getContentService()->requireItemInsideRoots($driveSpace, $driveReach, $driveExternalItem, $accountId);
        return $this->buildItemDetails($driveSpace, $driveExternalItem, $this->findLevel($driveReach, $accountId), $this->findAgentMountName($driveSpace, $accountId));
    }

    /**
     * The provider's id of a folder of this space, by its mirror item id (the search's `inFolderId`): the folder must
     * lie inside the space's root.
     *
     * @throws NotFoundException
     * @throws ForbiddenException
     * @throws BadRequestException
     */
    public function requireProviderFolderIdOfItem(DriveSpace $driveSpace, int $accountId, int $folderItemId): string
    {
        $driveReach = $this->requireReach($driveSpace, $accountId);
        return (string)$this->requireFolderOfSpace($driveSpace, $driveReach, $accountId, $folderItemId)->providerItemId;
    }

    /**
     * The filter names the search of this space applies (the provider's item search), for `supportedSearchFilters`.
     *
     * @return string[]
     * @throws ForbiddenException
     */
    public function findSupportedSearchFilters(DriveSpace $driveSpace, int $accountId): array
    {
        return $this->requireReach($driveSpace, $accountId)->driveAdapter->getSupportedDriveItemSearchFilters();
    }

    /**
     * The filter names a person's search of this space applies: the provider's names ({@see findSupportedSearchFilters()},
     * `modifiedFrom`, `types`, `inFolderId` …) and the names of the one request shape they stand for ({@see DriveSearchRequest}:
     * `kinds`, `changedSince`, …, `inContent` when the provider searches the content).
     *
     * @return string[]
     * @throws ForbiddenException
     */
    public function findSupportedSearchRequestFilters(DriveSpace $driveSpace, int $accountId): array
    {
        $driveReach = $this->requireReach($driveSpace, $accountId);
        $providerFilterNames = $driveReach->driveAdapter->getSupportedDriveItemSearchFilters();
        $filterNames = $providerFilterNames;
        foreach (static::PROVIDER_FILTERS_BY_REQUEST_FILTER as $requestFilterName => $providerFilterName) {
            if (in_array($providerFilterName, $providerFilterNames, true)) {
                $filterNames[] = $requestFilterName;
            }
        }
        if ($this->isContentSearchedByProvider($driveReach)) {
            $filterNames[] = DriveSearchRequest::FILTER_IN_CONTENT;
        }
        return array_values(array_unique($filterNames));
    }

    /**
     * A search of the provider inside this space's root only, files first. Every hit is written to the mirror with
     * the folders above it, so it has an id and a path. `nextCursor` of the answer continues behind the last hit.
     *
     * @throws BadRequestException
     * @throws ForbiddenException
     */
    public function search(DriveSpace $driveSpace, int $accountId, string $query, ?string $continuation = null, ?int $limit = null, ?AgentConnectionDriveSearchFilters $searchFilters = null): DriveExternalItemsPage
    {
        $query = trim($query);
        $searchFilters = $searchFilters !== null && !$searchFilters->isEmpty() ? $searchFilters : null;
        if ($query === '' && $searchFilters === null) {
            throw new BadRequestException('A search needs words or a filter.');
        }
        $driveReach = $this->requireReach($driveSpace, $accountId);
        if ($searchFilters !== null) {
            try {
                $searchFilters->requireSupported($driveReach->driveAdapter->getSupportedDriveItemSearchFilters());
            } catch (AgentConnectionRefusedException $refused) {
                throw new BadRequestException($refused->getMessage());
            }
        }
        $contentService = $this->getContentService();
        $rootItem = $this->findRootItemWithFacts($driveSpace, $driveReach, $accountId);
        $knownInsideItemIds = [];
        foreach ($contentService->findKnownFolders($driveSpace, static::MAX_KNOWN_FOLDERS)->getElements() as $knownFolderItem) {
            $knownInsideItemIds[] = (string)$knownFolderItem->providerItemId;
        }
        $limit = max(1, min(static::MAX_SEARCH_LIMIT, $limit ?? static::DEFAULT_SEARCH_LIMIT));
        /** @var AgentConnectionDriveItems $foundItems */
        $foundItems = $this->getAgentConnectionOperationsService()->runRead(
            $contentService->buildReadOperation($driveReach, $accountId, AgentConnectionAction::OPERATION_SEARCH, 'drive.search'),
            AgentConnectionProviderCall::of(
                $this->getDriveScopeService(),
                'searchInsideRoots',
                $driveReach->driveAdapter,
                $driveReach->agentConnection,
                $driveReach->agentConnectionAccess,
                $query,
                $limit,
                $continuation !== null && $continuation !== '' ? $continuation : null,
                (string)$rootItem->providerItemId,
                $knownInsideItemIds,
                $searchFilters
            ),
            'search'
        );
        $fileItems = [];
        $folderItems = [];
        foreach ($foundItems->getElements() as $foundItem) {
            if ($foundItem->isTrashed || $foundItem->itemId === (string)$rootItem->providerItemId) {
                continue;
            }
            $driveExternalItem = $contentService->mirrorItemWithAncestors($driveSpace, $driveReach, $foundItem, $accountId);
            if ($driveExternalItem === null) {
                continue;
            }
            if ($driveExternalItem->isFolder()) {
                $folderItems[] = $driveExternalItem;
            } else {
                $fileItems[] = $driveExternalItem;
            }
        }
        $driveExternalItemsPage = new DriveExternalItemsPage();
        $driveExternalItemsPage->items = $this->buildListItems($driveSpace, static::toItemSet([...$fileItems, ...$folderItems]), $this->findLevel($driveReach, $accountId), $this->findAgentMountName($driveSpace, $accountId));
        $driveExternalItemsPage->nextCursor = $foundItems->nextPageToken;
        return $driveExternalItemsPage;
    }

    /**
     * A person's search of this space in the one request shape of every drive search ({@see DriveSearchRequest}):
     * the filters the provider's search applies are applied, every other filter that was set is answered in
     * `unsupportedFilters` instead of refusing the search. `$placeFilters` carries what only this route knows (the
     * creation window, a folder as the provider's id, the SHARED_DRIVE type). Kinds become the provider's types
     * (FILE = every file: folders are left out of the answer). `inContent`: the provider's item search reads name and
     * content ({@see isContentSearchedByProvider()}); `false` keeps the hits whose name holds every word.
     * `isCut`: the provider search stopped before the page was full and goes on with `nextCursor`.
     *
     * @throws BadRequestException
     * @throws ForbiddenException
     */
    public function searchPlace(DriveSpace $driveSpace, int $accountId, DriveSearchRequest $driveSearchRequest, ?AgentConnectionDriveSearchFilters $placeFilters = null): DriveExternalItemsPage
    {
        $driveSearchRequest->requireValidSizes();
        $driveReach = $this->requireReach($driveSpace, $accountId);
        $supportedFilterNames = $driveReach->driveAdapter->getSupportedDriveItemSearchFilters();
        $unsupportedFilterNames = [];
        $appliedFilterNames = [];
        foreach ($driveSearchRequest->getGivenFilterNames() as $requestFilterName) {
            if ($requestFilterName === DriveSearchRequest::FILTER_IN_CONTENT) {
                if ($driveSearchRequest->inContent === true && !$this->isContentSearchedByProvider($driveReach)) {
                    $unsupportedFilterNames[] = $requestFilterName;
                }
                continue;
            }
            $providerFilterName = static::PROVIDER_FILTERS_BY_REQUEST_FILTER[$requestFilterName] ?? $requestFilterName;
            if (in_array($providerFilterName, $supportedFilterNames, true)) {
                $appliedFilterNames[] = $requestFilterName;
            } else {
                $unsupportedFilterNames[] = $requestFilterName;
            }
        }
        $kindsApplied = in_array(DriveSearchRequest::FILTER_KINDS, $appliedFilterNames, true);
        $leavesFoldersOut = $kindsApplied && in_array(DriveSearchRequest::KIND_FILE, $driveSearchRequest->kinds, true)
            && !in_array(DriveSearchRequest::KIND_FOLDER, $driveSearchRequest->kinds, true);
        $providerTypes = $kindsApplied && !in_array(DriveSearchRequest::KIND_FILE, $driveSearchRequest->kinds, true) ? $driveSearchRequest->kinds : [];
        $placeFilterNames = $placeFilters?->getGivenFilterNames() ?? [];
        foreach ($placeFilterNames as $placeFilterName) {
            if (!in_array($placeFilterName, $supportedFilterNames, true)) {
                $unsupportedFilterNames[] = $placeFilterName;
            }
        }
        $appliedPlaceFilterNames = array_values(array_intersect($placeFilterNames, $supportedFilterNames));
        if ($placeFilters !== null && !$leavesFoldersOut && in_array(AgentConnectionDriveSearchFilters::FILTER_TYPES, $appliedPlaceFilterNames, true)
            && !in_array(DriveSearchRequest::KIND_FILE, $driveSearchRequest->kinds, true)) {
            $providerTypes = array_values(array_unique([...$providerTypes, ...$placeFilters->types]));
        }
        try {
            $searchFilters = new AgentConnectionDriveSearchFilters(
                modifiedFrom: in_array(DriveSearchRequest::FILTER_CHANGED_SINCE, $appliedFilterNames, true) ? $driveSearchRequest->changedSince?->format('Y-m-d') : null,
                modifiedTo: in_array(DriveSearchRequest::FILTER_CHANGED_UNTIL, $appliedFilterNames, true) ? $driveSearchRequest->changedUntil?->format('Y-m-d') : null,
                createdFrom: in_array(AgentConnectionDriveSearchFilters::FILTER_CREATED_FROM, $appliedPlaceFilterNames, true) ? $placeFilters?->createdFrom : null,
                createdTo: in_array(AgentConnectionDriveSearchFilters::FILTER_CREATED_TO, $appliedPlaceFilterNames, true) ? $placeFilters?->createdTo : null,
                types: $providerTypes,
                minSizeBytes: in_array(DriveSearchRequest::FILTER_MIN_SIZE_BYTES, $appliedFilterNames, true) ? $driveSearchRequest->minSizeBytes : null,
                maxSizeBytes: in_array(DriveSearchRequest::FILTER_MAX_SIZE_BYTES, $appliedFilterNames, true) ? $driveSearchRequest->maxSizeBytes : null,
                inFolderId: in_array(AgentConnectionDriveSearchFilters::FILTER_IN_FOLDER_ID, $appliedPlaceFilterNames, true) ? $placeFilters?->inFolderId : null,
            );
        } catch (AgentConnectionRefusedException $refused) {
            throw new BadRequestException($refused->getMessage());
        }
        if (trim($driveSearchRequest->query) === '' && $searchFilters->isEmpty()) {
            throw new BadRequestException($unsupportedFilterNames !== []
                ? sprintf('This drive cannot apply %s; a search here needs words or another filter.', implode(', ', $unsupportedFilterNames))
                : 'A search needs words or a filter.');
        }
        $limit = max(1, min(static::MAX_SEARCH_LIMIT, $driveSearchRequest->limit ?? static::DEFAULT_SEARCH_LIMIT));
        $driveExternalItemsPage = $this->search($driveSpace, $accountId, $driveSearchRequest->query, $driveSearchRequest->continuation, $limit, $searchFilters);
        $foundCount = $driveExternalItemsPage->items->count();
        $driveExternalItemsPage->items = $this->filterSearchHits($driveExternalItemsPage->items, $leavesFoldersOut, $driveSearchRequest->inContent === false ? $driveSearchRequest->query : null);
        $driveExternalItemsPage->unsupportedFilters = array_values(array_unique($unsupportedFilterNames));
        $driveExternalItemsPage->isCut = $foundCount < $limit && $driveExternalItemsPage->nextCursor !== null;
        return $driveExternalItemsPage;
    }

    /**
     * Whether the provider's item search reads the content too: the drive adapters search name and content (Google:
     * `name contains … or fullText contains …`). A host with an adapter that searches names only overrides it.
     */
    protected function isContentSearchedByProvider(AgentConnectionDriveReach $driveReach): bool
    {
        return true;
    }

    /** The hits without folders (`$leavesFoldersOut`) and, with `$nameQuery`, only those whose name holds every word */
    protected function filterSearchHits(DriveExternalNodeListItems $driveExternalNodeListItems, bool $leavesFoldersOut, ?string $nameQuery): DriveExternalNodeListItems
    {
        $nameWords = [];
        foreach (explode(' ', DriveNode::foldName((string)$nameQuery)) as $nameWord) {
            if ($nameWord !== '') {
                $nameWords[] = $nameWord;
            }
        }
        $keptListItems = new DriveExternalNodeListItems();
        foreach ($driveExternalNodeListItems->getElements() as $driveExternalNodeListItem) {
            if ($leavesFoldersOut && $driveExternalNodeListItem->nodeType === DriveNode::NODE_TYPE_FOLDER) {
                continue;
            }
            $foldedName = DriveNode::foldName($driveExternalNodeListItem->name);
            $holdsEveryWord = true;
            foreach ($nameWords as $nameWord) {
                if (!str_contains($foldedName, $nameWord)) {
                    $holdsEveryWord = false;
                    break;
                }
            }
            if ($holdsEveryWord) {
                $keptListItems->add($driveExternalNodeListItem);
            }
        }
        return $keptListItems;
    }

    // ── content ─────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * A short-lived content URL of an item: DOWNLOAD (the original as an attachment; a Google Doc, Sheet or Slides as
     * the provider's PDF export) or INLINE (a preview: raster images, PDF and plain texts inline; a native document
     * as its text view). The bytes are fetched once per revision through the gate, pass the drive's intake and are
     * served from the released blob by the backend; the URL carries a signed token
     * ({@see DriveExternalContentToken}) and every fetch checks reach, roots and revision again
     * ({@see resolveContentDelivery()}).
     *
     * @throws NotFoundException
     * @throws ForbiddenException
     * @throws BadRequestException a folder, a native type without a view, content the intake did not release
     * @throws InternalErrorException
     */
    public function createContentGrant(int $driveExternalItemId, int $accountId, string $purpose = DriveContentGrant::PURPOSE_DOWNLOAD): DriveContentGrant
    {
        if (!in_array($purpose, static::CONTENT_PURPOSES, true)) {
            throw new BadRequestException('Content of an external drive is granted for DOWNLOAD or INLINE.');
        }
        $driveExternalItem = $this->requireItem($driveExternalItemId);
        $driveSpace = $this->requireSpace((int)$driveExternalItem->driveSpaceId);
        $driveReach = $this->requireReach($driveSpace, $accountId);
        $viewFormat = ExternalDriveContentService::findViewFormat($driveExternalItem);
        $format = $purpose === DriveContentGrant::PURPOSE_DOWNLOAD && in_array((string)$driveExternalItem->kind, static::KINDS_WITH_PDF_EXPORT, true)
            ? DriveExternalRendition::FORMAT_PDF
            : $viewFormat;
        $driveExternalRendition = $this->getContentService()->materializeAs($driveSpace, $driveReach, $driveExternalItem, $format, $accountId);
        $driveExternalItem = $this->requireItem($driveExternalItemId);
        $driveContentDelivery = $this->buildContentDelivery($driveExternalItem, $driveExternalRendition, $purpose, false);
        return $this->buildContentGrant($driveExternalItem, $driveExternalRendition, $driveContentDelivery, $accountId, false);
    }

    /**
     * Where the PDF rendition of an item stands: an Office file is fetched once and converted by the worker
     * (K14 of the drive service: READY, PENDING or FAILED); a Google Doc, Sheet
     * or Slides is the provider's PDF export, READY at once.
     *
     * @throws NotFoundException
     * @throws ForbiddenException
     * @throws BadRequestException an item the server offers no rendition for
     * @throws InternalErrorException
     */
    public function requestRendition(int $driveExternalItemId, int $accountId): DriveOfficeRendition
    {
        $driveExternalItem = $this->requireItem($driveExternalItemId);
        $driveSpace = $this->requireSpace((int)$driveExternalItem->driveSpaceId);
        $driveReach = $this->requireReach($driveSpace, $accountId);
        if (!$this->isPdfRenditionOffered($driveExternalItem)) {
            throw new BadRequestException('This file has no PDF rendition.');
        }
        $contentService = $this->getContentService();
        if ($driveExternalItem->isNativeDocument()) {
            $driveExternalRendition = $contentService->materializeAs($driveSpace, $driveReach, $driveExternalItem, DriveExternalRendition::FORMAT_PDF, $accountId);
            $driveExternalItem = $this->requireItem($driveExternalItemId);
            $driveContentDelivery = $this->buildContentDelivery($driveExternalItem, $driveExternalRendition, DriveContentGrant::PURPOSE_RENDITION, false);
            return DriveOfficeRendition::create(DriveOfficeRendition::STATE_READY, null, $this->buildContentGrant($driveExternalItem, $driveExternalRendition, $driveContentDelivery, $accountId, false));
        }
        $driveExternalRendition = $contentService->materializeAs($driveSpace, $driveReach, $driveExternalItem, DriveExternalRendition::FORMAT_ORIGINAL, $accountId);
        $driveExternalItem = $this->requireItem($driveExternalItemId);
        $driveOfficeRendition = $this->getExternalDriveBlobsService()->requestRendition((int)$this->requireReleasedBlob($driveExternalRendition)->id, (string)$driveExternalItem->displayName);
        if ($driveOfficeRendition->state !== DriveOfficeRendition::STATE_READY) {
            // the service's grant (if any) is never handed on: its URL is the service's internal path
            return DriveOfficeRendition::create($driveOfficeRendition->state, $driveOfficeRendition->reason);
        }
        $driveContentDelivery = $this->buildContentDelivery($driveExternalItem, $driveExternalRendition, DriveContentGrant::PURPOSE_RENDITION, true);
        return DriveOfficeRendition::create(DriveOfficeRendition::STATE_READY, null, $this->buildContentGrant($driveExternalItem, $driveExternalRendition, $driveContentDelivery, $accountId, true));
    }

    /**
     * What to stream for a content token of an external item, checked again on EVERY fetch for the account of the
     * token: its reach of the space through the connection (a revoked release, a connection that is no longer usable
     * or a level switched off answers forbidden), the item read at the provider and proved inside the released roots,
     * the revision the token was made for, and the blob still released. Answers the
     * blob's facts as a {@see DriveExternalContentDelivery} (`driveBlobId`, name, type, `isOfficeRendition`); the
     * host's content route then asks K13 for the delivery and streams it (the service's path never reaches a browser).
     *
     * @throws ForbiddenException
     * @throws NotFoundException
     * @throws InternalErrorException
     */
    public function resolveContentDelivery(DriveExternalContentToken $driveExternalContentToken): DriveContentDelivery
    {
        $driveExternalItem = $this->findItem($driveExternalContentToken->driveExternalItemId);
        $driveSpace = $driveExternalItem !== null ? $this->findSpace((int)$driveExternalItem->driveSpaceId) : null;
        if ($driveExternalItem === null || $driveSpace === null) {
            throw new NotFoundException('The file of this content link no longer exists.');
        }
        $accountId = $driveExternalContentToken->accountId;
        $driveReach = $this->getSpacesService()->requireReachOfSpaceForPerson($driveSpace, $accountId);
        try {
            $driveExternalItem = $this->getContentService()->refreshItem($driveSpace, $driveReach, $driveExternalItem, $accountId);
        } catch (AgentConnectionRefusedException $refused) {
            throw new ForbiddenException('This content link is no longer allowed: ' . $refused->getMessage());
        }
        if ($driveExternalItem === null) {
            throw new ForbiddenException('This content link is no longer allowed: the file no longer lies inside the released folders of the drive.');
        }
        if ((string)$driveExternalItem->providerRevision !== $driveExternalContentToken->providerRevision) {
            throw new ForbiddenException('The file changed since this content link was made; open it again.');
        }
        $driveExternalRendition = $this->getContentService()->findRendition($driveExternalItem, $driveExternalContentToken->format);
        if ($driveExternalRendition === null) {
            throw new NotFoundException('The stored content of this content link no longer exists; open the file again.');
        }
        return $this->buildContentDelivery($driveExternalItem, $driveExternalRendition, $driveExternalContentToken->purpose, $driveExternalContentToken->isOfficeRendition);
    }

    /**
     * What the backend streams for a rendition whose item was proved just now: the released blob, or the PDF a worker
     * stored next to it.
     *
     * @throws ForbiddenException a blob that is not released (any more)
     * @throws NotFoundException
     * @throws InternalErrorException
     */
    protected function buildContentDelivery(DriveExternalItem $driveExternalItem, DriveExternalRendition $driveExternalRendition, string $purpose, bool $isOfficeRendition): DriveContentDelivery
    {
        $driveBlob = $this->requireReleasedBlob($driveExternalRendition);
        $driveExternalContentDelivery = new DriveExternalContentDelivery();
        $driveExternalContentDelivery->driveNodeId = (int)$driveExternalItem->id;
        $driveExternalContentDelivery->driveBlobId = (int)$driveBlob->id;
        $driveExternalContentDelivery->purpose = $purpose;
        $driveExternalContentDelivery->isOfficeRendition = $isOfficeRendition;
        if ($isOfficeRendition) {
            // the host's content route asks K13 with `isOfficeRendition` (the PDF the service made by K14)
            $driveExternalContentDelivery->purpose = DriveContentGrant::PURPOSE_RENDITION;
            $driveExternalContentDelivery->fileName = static::buildPdfFileName((string)$driveExternalItem->displayName);
            $driveExternalContentDelivery->contentType = ExternalDriveContentService::PDF_CONTENT_TYPE;
            $driveExternalContentDelivery->inlineContentType = ExternalDriveContentService::PDF_CONTENT_TYPE;
            return $driveExternalContentDelivery;
        }
        // the original under the provider's name; a view or an export under the name it was stored with (`Plan.gdoc.md`, `Plan.pdf`)
        $driveExternalContentDelivery->fileName = $driveExternalRendition->format === DriveExternalRendition::FORMAT_ORIGINAL
            ? (string)$driveExternalItem->displayName
            : (string)$driveExternalRendition->fileName;
        $driveExternalContentDelivery->sizeBytes = (int)$driveBlob->sizeBytes;
        $driveExternalContentDelivery->contentType = $driveBlob->contentType;
        $driveExternalContentDelivery->sha256 = $driveBlob->sha256;
        $driveExternalContentDelivery->inlineContentType = $purpose === DriveContentGrant::PURPOSE_DOWNLOAD
            ? null
            : $this->resolveInlineContentType($driveBlob->contentType);
        return $driveExternalContentDelivery;
    }

    /** The quota card of an EXTERNAL space: what the service's K5 answers (a mirror has no versions and no trash) */
    public static function buildSpaceQuota(DriveSpace $driveSpace): DriveSpaceQuota
    {
        $driveSpaceQuota = new DriveSpaceQuota();
        $driveSpaceQuota->usedBytes = (int)($driveSpace->usedBytes ?? 0);
        $driveSpaceQuota->quotaBytes = $driveSpace->getEffectiveQuotaBytes();
        $driveSpaceQuota->effectiveQuotaBytes = $driveSpaceQuota->quotaBytes;
        $driveSpaceQuota->maxFileSizeBytes = $driveSpace->getEffectiveMaxFileSizeBytes();
        $driveSpaceQuota->fileCount = (int)($driveSpace->fileCount ?? 0);
        $driveSpaceQuota->folderCount = (int)($driveSpace->folderCount ?? 0);
        $driveSpaceQuota->trashRetentionDays = $driveSpace->getTrashRetentionDays();
        $driveSpaceQuota->keptVersionCount = $driveSpace->getKeptVersionCount();
        $driveSpaceQuota->versionRetentionDays = $driveSpace->getVersionRetentionDays();
        $driveSpaceQuota->currentVersionBytes = 0;
        $driveSpaceQuota->olderVersionBytes = 0;
        $driveSpaceQuota->trashedBytes = 0;
        $driveSpaceQuota->pendingBytes = $driveSpaceQuota->usedBytes;
        return $driveSpaceQuota;
    }

    /** `Name.pdf` of an Office file's rendition (the name the service's K14 delivery carries) */
    public static function buildPdfFileName(string $fileName): string
    {
        $baseName = preg_replace('/\.[A-Za-z0-9]{1,8}$/', '', $fileName) ?? $fileName;
        return mb_substr(($baseName !== '' ? $baseName : 'document'), 0, 250) . '.pdf';
    }

    /**
     * The type a content is shown inline as, or null (an attachment): the drive's inline allow-list
     * (`DriveContentGrantsService::resolveInlineContentType()`); raster images, PDF and plain text while the client
     * offers no such rule. The service applies its own rule again when it serves the bytes.
     */
    protected function resolveInlineContentType(?string $contentType): ?string
    {
        $driveContentGrantsService = $this->getDriveContentGrantsService();
        if (method_exists($driveContentGrantsService, 'resolveInlineContentType')) {
            return $driveContentGrantsService->resolveInlineContentType($contentType);
        }
        $mediaType = strtolower(trim(explode(';', (string)$contentType)[0]));
        return in_array($mediaType, ['image/png', 'image/jpeg', 'image/gif', 'image/webp', 'application/pdf', 'text/plain'], true) ? $mediaType : null;
    }

    /**
     * The grant of a delivery that was checked for the account just now: the signed URL of the backend's content
     * route and the facts.
     *
     * @throws InternalErrorException without a server secret
     */
    protected function buildContentGrant(DriveExternalItem $driveExternalItem, DriveExternalRendition $driveExternalRendition, DriveContentDelivery $driveContentDelivery, int $accountId, bool $isOfficeRendition): DriveContentGrant
    {
        $driveExternalContentToken = new DriveExternalContentToken();
        $driveExternalContentToken->driveExternalItemId = (int)$driveExternalItem->id;
        $driveExternalContentToken->providerRevision = (string)$driveExternalRendition->providerRevision;
        $driveExternalContentToken->format = (string)$driveExternalRendition->format;
        $driveExternalContentToken->isOfficeRendition = $isOfficeRendition;
        $driveExternalContentToken->purpose = $driveContentDelivery->purpose;
        $driveExternalContentToken->accountId = $accountId;
        $driveExternalContentToken->expiresAt = $this->getCurrentTimestamp() + DriveTransferSettings::fromConfig()->tokenLifetimeSeconds;
        $driveContentTokensService = $this->getDriveContentTokensService();

        $driveContentGrant = new DriveContentGrant();
        $driveContentGrant->purpose = $driveContentDelivery->purpose;
        $driveContentGrant->url = $driveContentTokensService->buildContentUrl($driveContentTokensService->createExternalToken($driveExternalContentToken));
        $driveContentGrant->expiresAt = DateTime::fromTimestamp($driveExternalContentToken->expiresAt);
        $driveContentGrant->fileName = $driveContentDelivery->fileName;
        $driveContentGrant->sizeBytes = $driveContentDelivery->sizeBytes;
        $driveContentGrant->contentType = $driveContentDelivery->contentType;
        $driveContentGrant->sha256 = $driveContentDelivery->sha256;
        $driveContentGrant->isInline = $driveContentDelivery->isInline();
        $driveContentGrant->driveNodeId = (int)$driveExternalItem->id;
        return $driveContentGrant;
    }

    /**
     * @throws ForbiddenException
     */
    public function requireReleasedBlob(DriveExternalRendition $driveExternalRendition): DriveBlob
    {
        $driveBlob = $this->findBlob((int)$driveExternalRendition->driveBlobId);
        if ($driveBlob === null || !$driveBlob->isReadableByPeople()) {
            throw new ForbiddenException('The stored content of this file is not released (any more).');
        }
        return $driveBlob;
    }

    // ── writes ──────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * A new folder in a folder of the space (its root when none is named).
     *
     * @throws NotFoundException
     * @throws ForbiddenException
     * @throws BadRequestException
     */
    public function createFolder(DriveSpace $driveSpace, int $accountId, ?int $parentItemId, string $name): DriveExternalItemDetails
    {
        $driveReach = $this->requireReach($driveSpace, $accountId);
        $level = $this->requireLevelFor($driveReach, $accountId, AgentConnectionAction::OPERATION_CREATE);
        $folderItem = $this->requireFolderOfSpace($driveSpace, $driveReach, $accountId, $parentItemId);
        $this->requireProviderAllowsEdit($folderItem);
        $name = static::requireValidName($name);
        $stepArguments = AgentConnectionStepArguments::forDriveStep(AgentConnectionDriveStepsService::STEP_CREATE_FOLDER);
        $stepArguments->parentFolderId = (string)$folderItem->providerItemId;
        $stepArguments->fileName = $name;
        $sendResult = $this->runPersonStep($driveReach, $accountId, AgentConnectionAction::OPERATION_CREATE, 'drive.createFolder', $stepArguments);
        $createdItem = $this->mirrorWrittenItem($driveSpace, $driveReach, (string)$sendResult->externalId, $folderItem, $accountId);
        return $this->buildItemDetails($driveSpace, $createdItem, $level, $this->findAgentMountName($driveSpace, $accountId));
    }

    /**
     * Renames and/or moves an item inside its own space. The target folder must be an item of the SAME space; the
     * root is never renamed or moved.
     *
     * @throws NotFoundException
     * @throws ForbiddenException
     * @throws BadRequestException
     */
    public function moveItem(int $driveExternalItemId, int $accountId, ?int $targetParentItemId, ?string $name): DriveExternalItemDetails
    {
        $driveExternalItem = $this->requireItem($driveExternalItemId);
        $driveSpace = $this->requireSpace((int)$driveExternalItem->driveSpaceId);
        $driveReach = $this->requireReach($driveSpace, $accountId);
        $level = $this->requireLevelFor($driveReach, $accountId, AgentConnectionAction::OPERATION_UPDATE);
        if ($targetParentItemId === null && $name === null) {
            throw new BadRequestException('Name the new folder, the new name, or both.');
        }
        if (($driveExternalItem->parentProviderItemId ?? null) === null) {
            throw new BadRequestException('The root of an external drive is neither renamed nor moved.');
        }
        $this->requireProviderAllowsEdit($driveExternalItem);
        $providerItemId = (string)$driveExternalItem->providerItemId;
        $targetFolderItem = null;
        if ($targetParentItemId !== null) {
            $targetFolderItem = $this->findItem($targetParentItemId);
            if ($targetFolderItem === null) {
                throw new NotFoundException('Target folder not found.');
            }
            if ((int)$targetFolderItem->driveSpaceId !== (int)$driveExternalItem->driveSpaceId) {
                throw new BadRequestException('The target folder belongs to another space: an item moves only inside its own drive.');
            }
            if (!$targetFolderItem->isFolder()) {
                throw new BadRequestException('The target is no folder.');
            }
            if ($this->isItemInsideFolder($driveSpace, $targetFolderItem, $driveExternalItem)) {
                throw new BadRequestException('A folder is not moved into itself or into one of its own folders.');
            }
            if ((string)$targetFolderItem->providerItemId === (string)$driveExternalItem->parentProviderItemId) {
                $targetFolderItem = null;
            } else {
                $this->requireProviderAllowsEdit($targetFolderItem);
            }
        }
        if ($name !== null) {
            $name = static::requireValidName($name);
            if ($name !== (string)$driveExternalItem->displayName) {
                $stepArguments = AgentConnectionStepArguments::forDriveStep(AgentConnectionDriveStepsService::STEP_RENAME);
                $stepArguments->itemId = $providerItemId;
                $stepArguments->fileName = $name;
                $this->runPersonStep($driveReach, $accountId, AgentConnectionAction::OPERATION_UPDATE, 'drive.rename', $stepArguments);
            }
        }
        if ($targetFolderItem !== null) {
            $stepArguments = AgentConnectionStepArguments::forDriveStep(AgentConnectionDriveStepsService::STEP_MOVE);
            $stepArguments->itemId = $providerItemId;
            $stepArguments->parentFolderId = (string)$targetFolderItem->providerItemId;
            $this->runPersonStep($driveReach, $accountId, AgentConnectionAction::OPERATION_UPDATE, 'drive.move', $stepArguments);
        }
        // the mirror row follows the provider: its name, its folder (the rows below a moved folder are listed again)
        $movedItem = $this->getContentService()->requireItemInsideRoots($driveSpace, $driveReach, $driveExternalItem, $accountId);
        return $this->buildItemDetails($driveSpace, $movedItem, $level, $this->findAgentMountName($driveSpace, $accountId));
    }

    /**
     * Moves an item to the provider's trash (restored there); it leaves the mirror. The root is never trashed.
     *
     * @return int|null the mirror item of the folder it lay in
     * @throws NotFoundException
     * @throws ForbiddenException
     * @throws BadRequestException
     */
    public function trashItem(int $driveExternalItemId, int $accountId): ?int
    {
        $driveExternalItem = $this->requireItem($driveExternalItemId);
        $driveSpace = $this->requireSpace((int)$driveExternalItem->driveSpaceId);
        $driveReach = $this->requireReach($driveSpace, $accountId);
        $this->requireLevelFor($driveReach, $accountId, AgentConnectionAction::OPERATION_DELETE);
        if (($driveExternalItem->parentProviderItemId ?? null) === null) {
            throw new BadRequestException('The root of an external drive is never trashed.');
        }
        if (!($driveExternalItem->canTrash ?? false)) {
            throw new ForbiddenException(sprintf('The drive does not let this connection trash "%s".', $driveExternalItem->displayName));
        }
        $contentService = $this->getContentService();
        $parentItem = $contentService->findItemByProviderId($driveSpace, (string)$driveExternalItem->parentProviderItemId);
        $stepArguments = AgentConnectionStepArguments::forDriveStep(AgentConnectionDriveStepsService::STEP_TRASH);
        $stepArguments->itemId = (string)$driveExternalItem->providerItemId;
        $this->runPersonStep($driveReach, $accountId, AgentConnectionAction::OPERATION_DELETE, 'drive.trash', $stepArguments);
        $contentService->forgetItem($driveSpace, $driveExternalItem);
        return isset($parentItem->id) ? (int)$parentItem->id : null;
    }

    // ── uploads ─────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Reserves an upload into the space: the account's write level first, then the drive's own reserve (largest file,
     * type policy, quota) with the rights switched off. The bytes land in a blob of the space; no node is created.
     *
     * @throws ForbiddenException
     * @throws BadRequestException
     * @throws InternalErrorException
     */
    public function reserveUpload(DriveSpace $driveSpace, int $accountId, DriveUploadRequest $driveUploadRequest): DriveUploadReservation
    {
        $driveReach = $this->requireReach($driveSpace, $accountId);
        $this->requireLevelFor($driveReach, $accountId, AgentConnectionAction::OPERATION_CREATE);
        // K9; the upload token stays with the host (its upload routes stream the bytes, D1)
        return $this->getExternalDriveBlobsService()->reserveUpload((int)$driveSpace->id, $driveUploadRequest)->reservation;
    }

    /**
     * The blob of an upload into an external space, for an account whose reach of that space may write.
     *
     * @throws NotFoundException no such upload into an external space
     * @throws ForbiddenException
     */
    public function requireUpload(int $driveBlobId, int $accountId): DriveBlob
    {
        $driveBlob = $this->findBlob($driveBlobId);
        $driveSpace = $driveBlob !== null ? $this->findSpace((int)$driveBlob->driveSpaceId) : null;
        if ($driveBlob === null || $driveSpace === null) {
            throw new NotFoundException('Upload not found: it may already have arrived (reload the folder) or it expired (upload the file again).');
        }
        $driveReach = $this->requireReach($driveSpace, $accountId);
        $this->requireLevelFor($driveReach, $accountId, AgentConnectionAction::OPERATION_CREATE);
        return $driveBlob;
    }

    /** How to send the bytes of a reserved upload (again): the parts the store holds already */
    public function buildUploadReservation(DriveBlob $driveBlob): DriveUploadReservation
    {
        // K17: the reservation again with the parts the store holds (its fresh token stays with the host)
        return $this->getExternalDriveBlobsService()->reserveParts((int)$driveBlob->id)->reservation;
    }

    /**
     * The whole content of a single-part upload ({@see requireUpload()} checked the account).
     *
     * @param resource $stream
     * @throws BadRequestException
     * @throws InternalErrorException
     */
    public function writeUploadContent(DriveBlob $driveBlob, mixed $stream, int $contentLength): void
    {
        // F3 with the upload token of a fresh K17: the bytes stream through the host, never buffered whole
        $this->getExternalDriveBlobsService()->sendUploadContent((int)$driveBlob->id, $stream, $contentLength);
    }

    /**
     * One part of a multipart upload ({@see requireUpload()} checked the account).
     *
     * @param resource $stream
     * @throws BadRequestException
     * @throws InternalErrorException
     */
    public function writeUploadPart(DriveBlob $driveBlob, int $partNumber, mixed $stream, int $contentLength, ?string $contentMd5 = null): ObjectStorageUploadedPart
    {
        // F4 with the upload token of a fresh K17
        $etag = $this->getExternalDriveBlobsService()->sendUploadPart((int)$driveBlob->id, $partNumber, $stream, $contentLength, $contentMd5);
        $objectStorageUploadedPart = new ObjectStorageUploadedPart();
        $objectStorageUploadedPart->partNumber = $partNumber;
        $objectStorageUploadedPart->etag = (string)$etag;
        $objectStorageUploadedPart->size = $contentLength;
        return $objectStorageUploadedPart;
    }

    /**
     * Completes an upload into a file of the provider: a new file in the folder, or new content of the file of that
     * name when the caller names the revision it replaces (`$expectedRevision`) or asks for it (`$replaceExisting`).
     * Without either, a file of that name is a conflict: nothing is written and the answer shows the file. The bytes
     * pass the drive's intake first (type policy, malware scan; a scan that cannot run yet is tried again within
     * `$scanWaitSeconds`) and reach the provider only when RELEASED, as `driveBlob/<id>` of the step
     * ({@see ExternalDriveStepContentSourceService}). A blob the provider did not take is purged: the space's quota
     * never keeps it. A taken one stays as the file's rendition of its new revision.
     *
     * A completion may be sent again (a client that never saw the answer): one completion of an upload runs at a time
     * (a second one waits up to {@see COMPLETION_LOCK_WAIT_SECONDS} for the running one), and an upload that already is
     * the content of the file of this name in this folder answers that file as a plain success, without a second write
     * at the provider and without a conflict ({@see isUploadContentOfItem()}). Not recognisable, so answered as closed
     * ({@see CLOSED_UPLOAD_MESSAGE}), as not found or as an ordinary name conflict:
     * - the upload's blob lost against equal content of the space at the intake AND the sweep removed its row already;
     * - the file changed again at the provider after the upload arrived (its current revision has other content);
     * - the earlier completion died between the provider's write and the stored rendition.
     *
     * @throws NotFoundException
     * @throws ForbiddenException
     * @throws BadRequestException a name that is taken by a folder or a native document, bytes the intake refused, an
     *     upload that is closed, an upload another request is still completing
     * @throws InternalErrorException
     */
    public function completeUpload(
        DriveBlob $driveBlob,
        int $accountId,
        ?int $parentItemId,
        string $name,
        ?string $expectedRevision = null,
        bool $replaceExisting = false,
        ?float $scanWaitSeconds = null
    ): DriveExternalItemDetails {
        $driveBlobId = (int)$driveBlob->id;
        $lockToken = $this->waitForCompletionLock($driveBlobId);
        try {
            // the upload as it is now: an earlier completion may have ended while this one waited
            $driveBlob = $this->findBlob($driveBlobId);
            if ($driveBlob === null) {
                throw new BadRequestException(static::CLOSED_UPLOAD_MESSAGE);
            }
            return $this->completeLockedUpload($driveBlob, $accountId, $parentItemId, $name, $expectedRevision, $replaceExisting, $scanWaitSeconds);
        } finally {
            $this->releaseCompletionLock($driveBlobId, $lockToken);
        }
    }

    /**
     * {@see completeUpload()} while this request holds the upload's completion lock.
     *
     * @throws NotFoundException
     * @throws ForbiddenException
     * @throws BadRequestException
     * @throws InternalErrorException
     */
    protected function completeLockedUpload(
        DriveBlob $driveBlob,
        int $accountId,
        ?int $parentItemId,
        string $name,
        ?string $expectedRevision,
        bool $replaceExisting,
        ?float $scanWaitSeconds
    ): DriveExternalItemDetails {
        $driveSpace = $this->requireSpace((int)$driveBlob->driveSpaceId);
        $driveReach = $this->requireReach($driveSpace, $accountId);
        $level = $this->requireLevelFor($driveReach, $accountId, AgentConnectionAction::OPERATION_CREATE);
        $folderItem = $this->requireFolderOfSpace($driveSpace, $driveReach, $accountId, $parentItemId);
        $name = static::requireValidName($name);
        $existingItem = null;
        foreach ($this->findFreshChildren($driveSpace, $driveReach, $folderItem, $accountId)->getElements() as $childItem) {
            if ((string)$childItem->displayName === $name) {
                $existingItem = $childItem;
                break;
            }
        }
        if ($existingItem !== null && $this->isUploadContentOfItem($existingItem, $driveBlob)) {
            // this upload arrived already (a completion whose answer the client never saw): the file as it is
            return $this->buildItemDetails($driveSpace, $existingItem, $level, $this->findAgentMountName($driveSpace, $accountId));
        }
        if ($driveBlob->state === DriveBlob::STATE_PURGING) {
            // closed and not the content of a file of this name here: nothing to complete, nothing to conflict with
            throw new BadRequestException(static::CLOSED_UPLOAD_MESSAGE);
        }
        if ($existingItem !== null && (string)$existingItem->kind !== AgentConnectionDriveItem::KIND_FILE) {
            throw new BadRequestException(sprintf('"%s" is a %s in this folder: only the content of a file is replaced. Choose another name.', $name, $existingItem->isFolder() ? 'folder' : 'native document'));
        }
        $conflictReason = match (true) {
            $existingItem === null && $expectedRevision !== null => 'the file to replace is no longer in this folder',
            $existingItem !== null && $expectedRevision === null && !$replaceExisting => 'a file of this name exists in the folder',
            $existingItem !== null && $expectedRevision !== null && $expectedRevision !== (string)$existingItem->providerRevision => 'the file changed since you opened it',
            default => null,
        };
        if ($conflictReason !== null) {
            // nothing was sent anywhere: the upload stays open for the retry and expires like every unfinished upload
            $driveExternalItemDetails = $this->buildItemDetails($driveSpace, $existingItem ?? $folderItem, $level, $this->findAgentMountName($driveSpace, $accountId));
            $driveExternalItemDetails->isConflict = true;
            $driveExternalItemDetails->conflictReason = $conflictReason;
            return $driveExternalItemDetails;
        }
        $this->requireProviderAllowsEdit($existingItem ?? $folderItem);
        $uploadedBlobId = (int)$driveBlob->id;
        $releasedBlob = $this->ingestUpload($driveSpace, $driveBlob, $name, $scanWaitSeconds);
        $isBlobKept = false;
        try {
            if ($existingItem === null) {
                $stepArguments = AgentConnectionStepArguments::forDriveStep(AgentConnectionDriveStepsService::STEP_UPLOAD);
                $stepArguments->parentFolderId = (string)$folderItem->providerItemId;
                $stepArguments->fileName = $name;
                $stepArguments->contentReference = ExternalDriveStepContentSourceService::buildContentReference($releasedBlob);
                $sendResult = $this->runPersonStep($driveReach, $accountId, AgentConnectionAction::OPERATION_CREATE, 'drive.upload', $stepArguments);
                $writtenItem = $this->mirrorWrittenItem($driveSpace, $driveReach, (string)$sendResult->externalId, $folderItem, $accountId);
            } else {
                $stepArguments = AgentConnectionStepArguments::forDriveStep(AgentConnectionDriveStepsService::STEP_REPLACE_CONTENT, (string)$existingItem->providerRevision);
                $stepArguments->itemId = (string)$existingItem->providerItemId;
                $stepArguments->contentReference = ExternalDriveStepContentSourceService::buildContentReference($releasedBlob);
                $this->runPersonStep($driveReach, $accountId, AgentConnectionAction::OPERATION_UPDATE, 'drive.replaceContent', $stepArguments);
                $writtenItem = $this->getContentService()->requireItemInsideRoots($driveSpace, $driveReach, $existingItem, $accountId);
            }
            // the provider's new revision holds exactly these bytes: they are its rendition, nothing is fetched again
            $this->getContentService()->storeRenditionOfBlob($writtenItem, $releasedBlob, DriveExternalRendition::FORMAT_ORIGINAL);
            $isBlobKept = true;
        } finally {
            if (!$isBlobKept) {
                $this->discardUploadedBlob($releasedBlob, $uploadedBlobId);
            }
        }
        return $this->buildItemDetails($driveSpace, $writtenItem, $level, $this->findAgentMountName($driveSpace, $accountId));
    }

    /**
     * Whether the file already carries this upload, by the mirror's own rows: the ORIGINAL rendition of the file's
     * current revision is the upload's blob ({@see completeUpload()} stores it right after the provider's write), or —
     * when equal content released in the space before won at the intake — the upload's blob waits for the sweep with
     * the hash the intake computed (K10 answers it), and that is the hash of this rendition.
     * A file whose current revision has no such rendition (it changed since, or never came from this upload) is not it.
     */
    protected function isUploadContentOfItem(DriveExternalItem $driveExternalItem, DriveBlob $driveBlob): bool
    {
        if ((string)$driveExternalItem->kind !== AgentConnectionDriveItem::KIND_FILE) {
            return false;
        }
        $driveExternalRendition = $this->getContentService()->findRendition($driveExternalItem, DriveExternalRendition::FORMAT_ORIGINAL);
        if ($driveExternalRendition === null) {
            return false;
        }
        if ((int)$driveExternalRendition->driveBlobId === (int)$driveBlob->id) {
            return true;
        }
        $uploadHash = (string)($driveBlob->sha256 ?? '');
        return $driveBlob->state === DriveBlob::STATE_PURGING
            && $uploadHash !== ''
            && hash_equals((string)$driveExternalRendition->sha256, $uploadHash);
    }

    /**
     * Takes the completion lock of an upload, waiting for a completion that runs.
     *
     * @return string the lock's token ({@see NO_COMPLETION_LOCK} where no cache locks)
     * @throws BadRequestException while another request still completes the upload
     */
    protected function waitForCompletionLock(int $driveBlobId): string
    {
        $waitEndsAt = microtime(true) + static::COMPLETION_LOCK_WAIT_SECONDS;
        while (true) {
            $lockToken = $this->acquireCompletionLock($driveBlobId);
            if ($lockToken !== null) {
                return $lockToken;
            }
            if (microtime(true) + static::COMPLETION_LOCK_RETRY_MICROSECONDS / 1000000 >= $waitEndsAt) {
                throw new BadRequestException('This upload is still being completed by an earlier request. Reload the folder in a moment: the file may already have arrived.');
            }
            usleep(static::COMPLETION_LOCK_RETRY_MICROSECONDS);
        }
    }

    /**
     * @return string|null the token of the lock; null while another request holds it; {@see NO_COMPLETION_LOCK} where
     *     no cache locks across hosts (the completion then runs unguarded; a repeated one is still recognised by the
     *     stored rendition)
     */
    protected function acquireCompletionLock(int $driveBlobId): ?string
    {
        try {
            return Cache::instance(Cache::CACHE_GROUP_REDIS)->acquireLock(static::COMPLETION_LOCK_KEY_PREFIX . $driveBlobId, static::COMPLETION_LOCK_SECONDS);
        } catch (Throwable $cacheException) {
            DDDService::instance()->getLogger()->info('[CloudDrive] external upload completed without a lock', ['exception' => $cacheException->getMessage()]);
            return static::NO_COMPLETION_LOCK;
        }
    }

    protected function releaseCompletionLock(int $driveBlobId, string $lockToken): void
    {
        if ($lockToken === static::NO_COMPLETION_LOCK) {
            return;
        }
        // false = the lock ran out and belongs to nobody or to another request by now: nothing of ours to release
        Cache::instance(Cache::CACHE_GROUP_REDIS)->releaseLock(static::COMPLETION_LOCK_KEY_PREFIX . $driveBlobId, $lockToken);
    }

    /**
     * The intake of an upload's bytes: the size check of the store, SHA-256, the space's type policy with the file's
     * name, the malware scan. Answers the RELEASED blob (an equal released blob of the space wins); anything else is
     * refused with the intake's reason and the blob is purged.
     *
     * @throws BadRequestException
     * @throws InternalErrorException
     */
    protected function ingestUpload(DriveSpace $driveSpace, DriveBlob $driveBlob, string $fileName, ?float $scanWaitSeconds): DriveBlob
    {
        $uploadedBlobId = (int)$driveBlob->id;
        $externalDriveBlobsService = $this->getExternalDriveBlobsService();
        $scanWaitEndsAt = microtime(true) + ($scanWaitSeconds ?? DriveImportsService::DEFAULT_SCAN_WAIT_SECONDS);
        while (true) {
            // K11: completion, the space's type policy and the scan inside the call (a RELEASED blob of equal
            // content released before wins and is answered instead; the uploaded one waits for the sweep, keeping the
            // hash the intake computed, so a repeated completion recognises it)
            $driveBlob = $externalDriveBlobsService->ingestBlob($uploadedBlobId, $fileName, $scanWaitSeconds !== null ? (int)ceil($scanWaitSeconds) : null);
            // a scan that could not run (the scanner is starting, busy) is tried again while the wait lasts
            if ($driveBlob->state !== DriveBlob::STATE_SCAN_FAILED || microtime(true) + static::SCAN_RETRY_MICROSECONDS / 1000000 >= $scanWaitEndsAt) {
                break;
            }
            usleep(static::SCAN_RETRY_MICROSECONDS);
        }
        if ($driveBlob->state !== DriveBlob::STATE_RELEASED) {
            $state = strtolower(str_replace('_', ' ', (string)$driveBlob->state));
            $stateReason = trim((string)($driveBlob->stateReason ?? ''));
            $this->discardUploadedBlob($driveBlob, $uploadedBlobId);
            throw new BadRequestException(sprintf('Not uploaded: the drive did not release "%s" (%s)%s.', $fileName, $state, $stateReason !== '' ? ': ' . $stateReason : ''));
        }
        return $driveBlob;
    }

    /**
     * Purges the blob of an upload that became nothing (refused by the intake, refused by the provider): its object,
     * its row, its bytes of the quota. Never a blob the space held before (equal content released earlier) and never
     * one a rendition keeps.
     */
    protected function discardUploadedBlob(DriveBlob $driveBlob, int $uploadedBlobId): void
    {
        if ((int)$driveBlob->id !== $uploadedBlobId || $this->getContentService()->isBlobHeldByRendition($uploadedBlobId)) {
            return;
        }
        // K16; a blob a version still uses (409 BLOB_IN_USE) stays
        $this->getExternalDriveBlobsService()->purgeBlob($uploadedBlobId);
    }

    // ── copy into our own drive ─────────────────────────────────────────────────────────────────────────────────────

    /**
     * Copies one external file into a folder of one of OUR spaces ("In Drive kopieren"): the bytes are materialised
     * through the gate (reach, roots, intake, released), then written by the drive's import
     * ({@see DriveImportsService::importFileContentOfOrigin()}: the caller's write right on the target space, the flow
     * rule, the origin in the version comment and the history, ingest and scan). A Google Doc or Slides is copied as
     * its markdown view, a Sheet as CSV. No file source `external` exists: the reference only labels the origin.
     *
     * @throws NotFoundException
     * @throws ForbiddenException
     * @throws BadRequestException a folder, a native type without a view, a file larger than an import takes
     * @throws InternalErrorException
     */
    public function copyItemToDrive(int $driveExternalItemId, int $accountId, DriveSpace $targetDriveSpace, string $targetFolderPath, bool $hasOwnerConsent = false): DriveImportResult
    {
        $driveExternalItem = $this->requireItem($driveExternalItemId);
        $driveSpace = $this->requireSpace((int)$driveExternalItem->driveSpaceId);
        $driveReach = $this->requireReach($driveSpace, $accountId);
        return $this->importItemIntoDrive($driveSpace, $driveReach, $driveExternalItem, $accountId, $targetDriveSpace, $targetFolderPath, $hasOwnerConsent);
    }

    /**
     * {@see copyItemToDrive()} under a given reach: a person's own (the file manager) or the agent's call
     * ({@see ExternalDriveAgentStoreService::copyItemIntoDrive()}).
     *
     * @throws NotFoundException
     * @throws ForbiddenException
     * @throws BadRequestException
     * @throws InternalErrorException
     */
    public function importItemIntoDrive(
        DriveSpace $driveSpace,
        AgentConnectionDriveReach $driveReach,
        DriveExternalItem $driveExternalItem,
        int $accountId,
        DriveSpace $targetDriveSpace,
        string $targetFolderPath,
        bool $hasOwnerConsent
    ): DriveImportResult {
        $driveExternalItemId = (int)$driveExternalItem->id;
        $driveExternalRendition = $this->getContentService()->materialize($driveSpace, $driveReach, $driveExternalItem, $accountId);
        $driveExternalItem = $this->requireItem($driveExternalItemId);
        $driveBlob = $this->requireReleasedBlob($driveExternalRendition);
        $driveImportsService = $this->getDriveImportsService();
        $maxBytes = min($driveImportsService->getMaxImportBytes(), $targetDriveSpace->getEffectiveMaxFileSizeBytes());
        if ((int)$driveBlob->sizeBytes > $maxBytes) {
            throw new BadRequestException(sprintf('"%s" has %d MB; a copy into the drive takes files up to %d MB.', $driveExternalItem->displayName, (int)ceil((int)$driveBlob->sizeBytes / 1048576), intdiv($maxBytes, 1048576)));
        }
        try {
            // K12: the released bytes, at most what the import takes; the drive's import writes them (F1, F3, F5)
            $content = $this->getExternalDriveBlobsService()->readBlobContent((int)$driveBlob->id, $maxBytes);
        } catch (DriveServiceNotFoundException) {
            throw new NotFoundException(sprintf('The stored content of "%s" is missing.', $driveExternalItem->displayName));
        }
        $fileFacts = new FileFacts();
        $fileFacts->fileReference = new FileReference(static::ORIGIN_SOURCE_NAME, (string)(int)$driveExternalItem->id);
        $fileFacts->name = $driveExternalRendition->format === DriveExternalRendition::FORMAT_ORIGINAL ? (string)$driveExternalItem->displayName : (string)$driveExternalRendition->fileName;
        $fileFacts->contentType = $driveBlob->contentType;
        $fileFacts->family = FileFamily::fromContentType($driveBlob->contentType, $fileFacts->name);
        $fileFacts->sizeBytes = (int)$driveBlob->sizeBytes;
        $fileFacts->sha256 = $driveBlob->sha256;
        // who reads the file where it lies is the connection's reach, a closed circle: never PUBLIC, never SHARED
        $fileFacts->audience = FileAudience::INTERNAL;
        $fileFacts->isContentUntrusted = true;
        $fileFacts->containerLabel = $this->buildOriginLabel($driveSpace, $driveReach->agentConnection, $driveExternalItem);
        $driveImportOptions = new DriveImportOptions();
        $driveImportOptions->hasOwnerConsent = $hasOwnerConsent;
        // the copy's typed origin on its version: the connection and its provider as a snapshot (outlives the connection)
        $driveImportOptions->importAgentConnectionId = (int)$driveReach->agentConnection->id;
        $driveImportOptions->importProvider = (string)$driveReach->agentConnection->provider;
        return $driveImportsService->importFileContentOfOrigin(FileContent::fromFactsAndContent($fileFacts, $content), $targetDriveSpace, $targetFolderPath, $driveImportOptions);
    }

    /** Where a copy came from, for the version comment and the history: the connection, the space and the item */
    protected function buildOriginLabel(DriveSpace $driveSpace, AgentConnection $agentConnection, DriveExternalItem $driveExternalItem): string
    {
        $spaceTitle = trim((string)$driveSpace->title);
        return mb_substr(sprintf(
            'external drive %s (connection "%s"), file "%s"',
            $spaceTitle !== '' ? '"' . $spaceTitle . '"' : 'of ' . (string)$agentConnection->provider,
            $agentConnection->getLabel(),
            (string)$driveExternalItem->displayName
        ), 0, 300);
    }

    // ── list items ──────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Mirror rows as a file manager draws them, in the shape of our own nodes.
     *
     * @param string $level the account's FILES level for the space's root
     * @param string|null $agentMountName the agent's mount of the space ({@see findAgentMountName()}): each item gets its `agentPath`
     */
    public function buildListItems(DriveSpace $driveSpace, DriveExternalItems $driveExternalItems, string $level, ?string $agentMountName = null): DriveExternalNodeListItems
    {
        $mirrorItemIdsByProviderItemId = [];
        foreach ($driveExternalItems->getElements() as $driveExternalItem) {
            $mirrorItemIdsByProviderItemId[(string)$driveExternalItem->providerItemId] = (int)$driveExternalItem->id;
        }
        $canWrite = static::isLevelEnoughFor($level, AgentConnectionAction::OPERATION_CREATE);
        $canTrash = static::isLevelEnoughFor($level, AgentConnectionAction::OPERATION_DELETE);
        $contentService = $this->getContentService();
        $driveExternalNodeListItems = new DriveExternalNodeListItems();
        foreach ($driveExternalItems->getElements() as $driveExternalItem) {
            $parentProviderItemId = $driveExternalItem->parentProviderItemId ?? null;
            $parentItemId = null;
            if ($parentProviderItemId !== null) {
                if (!array_key_exists($parentProviderItemId, $mirrorItemIdsByProviderItemId)) {
                    $parentItem = $contentService->findItemByProviderId($driveSpace, $parentProviderItemId);
                    $mirrorItemIdsByProviderItemId[$parentProviderItemId] = isset($parentItem->id) ? (int)$parentItem->id : null;
                }
                $parentItemId = $mirrorItemIdsByProviderItemId[$parentProviderItemId];
            }
            $driveExternalNodeListItem = $this->buildListItem($driveExternalItem, $parentItemId, $canWrite, $canTrash);
            // the path is the mirror's own (filesystem names below the root): no query per item
            $driveExternalNodeListItem->agentPath = $agentMountName !== null && $agentMountName !== '' ? static::buildAgentPath($agentMountName, $driveExternalItem) : null;
            $driveExternalNodeListItems->add($driveExternalNodeListItem);
        }
        return $driveExternalNodeListItems;
    }

    protected function buildListItem(DriveExternalItem $driveExternalItem, ?int $parentItemId, bool $canWrite, bool $canTrash): DriveExternalNodeListItem
    {
        $isRoot = ($driveExternalItem->parentProviderItemId ?? null) === null;
        $isFolder = $driveExternalItem->isFolder();
        $kind = (string)$driveExternalItem->kind;
        $name = (string)$driveExternalItem->displayName;
        $driveExternalNodeListItem = new DriveExternalNodeListItem();
        $driveExternalNodeListItem->id = (int)$driveExternalItem->id;
        $driveExternalNodeListItem->driveSpaceId = (int)$driveExternalItem->driveSpaceId;
        $driveExternalNodeListItem->parentNodeId = $parentItemId;
        $driveExternalNodeListItem->nodeType = $isFolder ? DriveNode::NODE_TYPE_FOLDER : DriveNode::NODE_TYPE_FILE;
        $driveExternalNodeListItem->name = $name;
        $driveExternalNodeListItem->externalKind = $kind;
        $driveExternalNodeListItem->webViewLink = $driveExternalItem->webViewLink ?? null;
        $driveExternalNodeListItem->updatedAt = $driveExternalItem->modifiedAt ?? null;
        $driveExternalNodeListItem->modifiedByName = $driveExternalItem->modifiedByName ?? null;
        // bytes of outside: shown, never trusted (they are scanned when they are fetched)
        $driveExternalNodeListItem->isContentUntrusted = true;
        $driveExternalNodeListItem->canEdit = $canWrite && ($driveExternalItem->canEdit ?? false);
        $driveExternalNodeListItem->canTrash = !$isRoot && $canTrash && ($driveExternalItem->canTrash ?? false);
        if ($isFolder) {
            return $driveExternalNodeListItem;
        }
        $isNativeDocument = $driveExternalItem->isNativeDocument() || $kind === AgentConnectionDriveItem::KIND_GOOGLE_OTHER;
        $driveExternalNodeListItem->extension = $isNativeDocument ? '' : DriveFileFamily::findExtension($name);
        $driveExternalNodeListItem->family = static::FAMILY_BY_NATIVE_KIND[$kind] ?? DriveFileFamily::findFamily($driveExternalItem->mimeType ?? null, $name);
        $driveExternalNodeListItem->contentType = $driveExternalItem->mimeType ?? null;
        $driveExternalNodeListItem->sizeBytes = $isNativeDocument ? null : ($driveExternalItem->sizeBytes ?? null);
        $driveExternalNodeListItem->scanStatus = DriveBlob::SCAN_STATUS_CLEAN;
        $driveExternalNodeListItem->hasPdfRendition = $this->isPdfRenditionOffered($driveExternalItem);
        $driveExternalNodeListItem->revision = $driveExternalItem->providerRevision ?? null;
        return $driveExternalNodeListItem;
    }

    /** Whether {@see requestRendition()} answers a PDF for the item: a native document the provider exports, or an Office file the server converts */
    public function isPdfRenditionOffered(DriveExternalItem $driveExternalItem): bool
    {
        if (in_array((string)$driveExternalItem->kind, static::KINDS_WITH_PDF_EXPORT, true)) {
            return true;
        }
        if ((string)$driveExternalItem->kind !== AgentConnectionDriveItem::KIND_FILE
            || !in_array(DriveFileFamily::findExtension((string)$driveExternalItem->displayName), static::OFFICE_RENDITION_EXTENSIONS, true)) {
            return false;
        }
        // the service's switch and source limit (L2, cached per process)
        /** @var DriveServiceSettingsService $driveServiceSettingsService */
        $driveServiceSettingsService = DDDService::instance()->getService(DriveServiceSettingsService::class);
        $driveServiceSettings = $driveServiceSettingsService->getSettings();
        return $driveServiceSettings->officeRenditionsEnabled
            && (int)($driveExternalItem->sizeBytes ?? 0) <= $driveServiceSettings->officeRenditionMaxSourceBytes;
    }

    /** An item with its path of display names and the folders above it (the root first) */
    protected function buildItemDetails(DriveSpace $driveSpace, DriveExternalItem $driveExternalItem, string $level, ?string $agentMountName = null): DriveExternalItemDetails
    {
        $contentService = $this->getContentService();
        $ancestorItems = [];
        $currentItem = $driveExternalItem;
        for ($depth = 0; $depth < static::MAX_PATH_DEPTH && ($currentItem->parentProviderItemId ?? null) !== null; $depth++) {
            $parentItem = $contentService->findItemByProviderId($driveSpace, (string)$currentItem->parentProviderItemId);
            if ($parentItem === null) {
                break;
            }
            array_unshift($ancestorItems, $parentItem);
            $currentItem = $parentItem;
        }
        $pathSegments = [];
        foreach ([...array_slice($ancestorItems, 1), $driveExternalItem] as $pathItem) {
            if (($pathItem->parentProviderItemId ?? null) !== null) {
                $pathSegments[] = (string)$pathItem->displayName;
            }
        }
        $listItems = $this->buildListItems($driveSpace, static::toItemSet([...$ancestorItems, $driveExternalItem]), $level, $agentMountName);
        $driveExternalItemDetails = new DriveExternalItemDetails();
        $driveExternalItemDetails->path = '/' . implode('/', $pathSegments);
        $driveExternalItemDetails->agentPath = $agentMountName !== null && $agentMountName !== '' ? static::buildAgentPath($agentMountName, $driveExternalItem) : null;
        foreach ($listItems->getElements() as $listItem) {
            if ($listItem->id === (int)$driveExternalItem->id) {
                $driveExternalItemDetails->item = $listItem;
            } else {
                $driveExternalItemDetails->ancestors->add($listItem);
            }
        }
        return $driveExternalItemDetails;
    }

    // ── checks and helpers ──────────────────────────────────────────────────────────────────────────────────────────

    /**
     * The account's reach of the space through its connection (never the drive's space rights).
     *
     * @throws ForbiddenException
     */
    protected function requireReach(DriveSpace $driveSpace, int $accountId): AgentConnectionDriveReach
    {
        $this->throwIfSpaceUnavailable($driveSpace, $accountId);
        return $this->getSpacesService()->requireReachOfSpaceForPerson($driveSpace, $accountId);
    }

    /** The FILES level the account has with this reach (the release that holds the space's root, or the owner's) */
    protected function findLevel(AgentConnectionDriveReach $driveReach, int $accountId): string
    {
        return $this->getAgentConnectionsService()->getEffectiveLevel(
            $driveReach->agentConnection,
            AgentConnectionPermission::CAPABILITY_FILES,
            $accountId,
            $driveReach->agentConnectionReach ?? AgentConnectionReach::ofPerson()
        );
    }

    /**
     * The level of the account when it is enough for the operation (the gate checks it again right before the
     * provider call; here a person gets a clear answer before anything is prepared).
     *
     * @throws ForbiddenException
     */
    protected function requireLevelFor(AgentConnectionDriveReach $driveReach, int $accountId, string $operation): string
    {
        $level = $this->findLevel($driveReach, $accountId);
        if (!static::isLevelEnoughFor($level, $operation)) {
            throw new ForbiddenException(sprintf(
                'The connection "%s" allows you files at level %s; this needs %s.',
                $driveReach->agentConnection->getLabel(),
                $level,
                AgentConnectionPermission::levelNeededFor($operation, false)
            ));
        }
        return $level;
    }

    /**
     * @throws ForbiddenException
     */
    protected function requireProviderAllowsEdit(DriveExternalItem $driveExternalItem): void
    {
        if (!($driveExternalItem->canEdit ?? false)) {
            throw new ForbiddenException(sprintf('The drive does not let this connection change "%s".', $driveExternalItem->displayName));
        }
    }

    /**
     * A write of a person through the gate: the level of the operation, the roots, the stage guard and the audit are
     * the gate's ({@see AgentConnectionOperationsService::runPersonStep()}).
     *
     * @throws ForbiddenException a reach that is no person's
     * @throws AgentConnectionRefusedException
     * @throws AgentConnectionProviderException
     */
    protected function runPersonStep(AgentConnectionDriveReach $driveReach, int $accountId, string $operation, string $actionName, AgentConnectionStepArguments $stepArguments): AgentConnectionSendResult
    {
        if ($driveReach->agentConnectionReach === null) {
            throw new ForbiddenException('Only a person\'s own request writes into an external drive here.');
        }
        $agentConnectionOperation = AgentConnectionOperation::createForPerson($driveReach->agentConnection, AgentConnectionPermission::CAPABILITY_FILES, $operation, $actionName, $accountId, $driveReach->agentConnectionReach);
        $agentConnectionOperation->stepArguments = $stepArguments;
        return $this->getAgentConnectionOperationsService()->runPersonStep($agentConnectionOperation);
    }

    /**
     * The item a write just made, read at the provider through the gate (proved inside the roots) and put into the
     * mirror below its folder.
     *
     * @throws AgentConnectionRefusedException
     * @throws InternalErrorException when the provider named no item
     */
    protected function mirrorWrittenItem(DriveSpace $driveSpace, AgentConnectionDriveReach $driveReach, string $providerItemId, DriveExternalItem $folderItem, int $accountId): DriveExternalItem
    {
        if ($providerItemId === '') {
            throw new InternalErrorException('The drive answered the write without the id of what it wrote.');
        }
        $contentService = $this->getContentService();
        /** @var AgentConnectionDriveItem|null $writtenItem */
        $writtenItem = $this->getAgentConnectionOperationsService()->runRead(
            $contentService->buildReadOperation($driveReach, $accountId, AgentConnectionAction::OPERATION_READ, 'drive.readWrittenItem'),
            AgentConnectionProviderCall::of($contentService, 'findProviderItemInsideRoots', $driveReach, $providerItemId),
            $providerItemId
        );
        if ($writtenItem === null) {
            throw new InternalErrorException('The drive does not show what it just wrote.');
        }
        return $contentService->mirrorItemBelow($driveSpace, $writtenItem, $folderItem);
    }

    /**
     * The children of a folder as the mirror holds them, listed at the provider again when the mirror is older than
     * {@see ExternalDriveContentService::FOLDER_REFRESH_SECONDS} (as {@see ExternalDriveContentService::listFolder()}).
     *
     */
    protected function findFreshChildren(DriveSpace $driveSpace, AgentConnectionDriveReach $driveReach, DriveExternalItem $folderItem, int $accountId): DriveExternalItems
    {
        $contentService = $this->getContentService();
        $syncedAt = ($folderItem->syncedAt ?? null)?->getTimestamp() ?? 0;
        $children = $syncedAt < $this->getCurrentTimestamp() - ExternalDriveContentService::FOLDER_REFRESH_SECONDS
            ? $contentService->refreshFolder($driveSpace, $driveReach, $folderItem, $accountId)
            : $contentService->findChildren($driveSpace, (string)$folderItem->providerItemId);
        return $children;
    }

    /** @param DriveExternalItem[] $itemList */
    protected static function toItemSet(array $itemList): DriveExternalItems
    {
        $driveExternalItems = new DriveExternalItems();
        $driveExternalItems->add(...$itemList);
        return $driveExternalItems;
    }

    /**
     * A folder of the space by its mirror id; the root when none is named.
     *
     * @throws NotFoundException
     * @throws BadRequestException
     */
    protected function requireFolderOfSpace(DriveSpace $driveSpace, AgentConnectionDriveReach $driveReach, int $accountId, ?int $folderItemId): DriveExternalItem
    {
        $contentService = $this->getContentService();
        if ($folderItemId === null) {
            return $this->findRootItemWithFacts($driveSpace, $driveReach, $accountId);
        }
        $folderItem = $contentService->findItemById($driveSpace, $folderItemId);
        if ($folderItem === null) {
            throw new NotFoundException('Folder not found in this drive.');
        }
        if (!$folderItem->isFolder()) {
            throw new BadRequestException(sprintf('"%s" is no folder.', $folderItem->displayName));
        }
        return $folderItem;
    }

    /**
     * The root's mirror row with the provider's facts of the root (what the connection may do there, its link,
     * whether it is a shared drive): a row that never had them is read at the provider once, through the gate.
     */
    protected function findRootItemWithFacts(DriveSpace $driveSpace, AgentConnectionDriveReach $driveReach, int $accountId): DriveExternalItem
    {
        $contentService = $this->getContentService();
        $rootItem = $contentService->findOrCreateRootItem($driveSpace);
        if (($rootItem->mimeType ?? null) !== null) {
            return $rootItem;
        }
        return $contentService->refreshItem($driveSpace, $driveReach, $rootItem, $accountId) ?? $rootItem;
    }

    /** Whether `$candidateItem` is `$folderItem` or lies below it, by the mirror's parents */
    protected function isItemInsideFolder(DriveSpace $driveSpace, DriveExternalItem $candidateItem, DriveExternalItem $folderItem): bool
    {
        $contentService = $this->getContentService();
        $currentItem = $candidateItem;
        for ($depth = 0; $depth < static::MAX_PATH_DEPTH; $depth++) {
            if ((string)$currentItem->providerItemId === (string)$folderItem->providerItemId) {
                return true;
            }
            $parentProviderItemId = $currentItem->parentProviderItemId ?? null;
            $currentItem = $parentProviderItemId !== null ? $contentService->findItemByProviderId($driveSpace, $parentProviderItemId) : null;
            if ($currentItem === null) {
                return false;
            }
        }
        return false;
    }

    /**
     * @throws BadRequestException
     */
    public static function requireValidName(string $name): string
    {
        $name = trim($name);
        $invalidNameReason = DriveNode::findInvalidNameReason($name);
        if ($invalidNameReason !== null) {
            throw new BadRequestException($invalidNameReason);
        }
        return $name;
    }

    protected static function parseOffsetCursor(?string $cursor): int
    {
        return $cursor !== null && ctype_digit($cursor) ? (int)$cursor : 0;
    }

    /**
     * @throws NotFoundException
     */
    protected function requireItem(int $driveExternalItemId): DriveExternalItem
    {
        $driveExternalItem = $this->findItem($driveExternalItemId);
        if ($driveExternalItem === null) {
            throw new NotFoundException(sprintf('Item %d not found.', $driveExternalItemId));
        }
        return $driveExternalItem;
    }

    /*
     * The mirror, the spaces of kind externalDrive and their blobs are system rows the drive's own rights never
     * grant: they are read with the rights switched off, and every caller asks the connection before it uses them.
     */

    protected function findItem(int $driveExternalItemId): ?DriveExternalItem
    {
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            /** @var DriveExternalItemsService $driveExternalItemsService */
            $driveExternalItemsService = DDDService::instance()->getService(DriveExternalItemsService::class);
            $driveExternalItem = $driveExternalItemsService->find($driveExternalItemId, false);
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
        return $driveExternalItem instanceof DriveExternalItem ? $driveExternalItem : null;
    }

    /** The space of an id when it is an EXTERNAL space */
    protected function findSpace(int $driveSpaceId): ?DriveSpace
    {
        $driveSpace = $this->getExternalDriveBlobsService()->findSpace($driveSpaceId);
        return $driveSpace instanceof DriveSpace && $driveSpace->isExternal() ? $driveSpace : null;
    }

    protected function findBlob(int $driveBlobId): ?DriveBlob
    {
        return $this->getExternalDriveBlobsService()->findBlob($driveBlobId);
    }

    /**
     * The ACTIVE released root's row of the connection, for display only (its id for the link to the connection
     * settings, its name): what an account reaches is never read from these rows, only from the access of its reach
     * ({@see ExternalDriveSpacesService::findAllowedRootIds()}). Null for a root that is the connection's own folder
     * boundary or whose row is not active.
     */
    protected function findDriveRoot(AgentConnection $agentConnection, string $rootItemId): ?AgentConnectionDriveRoot
    {
        /** @var AgentConnectionDriveReleasesService $agentConnectionDriveReleasesService */
        $agentConnectionDriveReleasesService = DDDService::instance()->getService(AgentConnectionDriveReleasesService::class);
        $agentConnectionDriveRoot = $agentConnectionDriveReleasesService->findRoot($agentConnection, $rootItemId);
        return $agentConnectionDriveRoot !== null && $agentConnectionDriveRoot->status === AgentConnectionDriveRoot::STATUS_ACTIVE ? $agentConnectionDriveRoot : null;
    }

    /** Now, in seconds (the age of a folder listing, the expiry of a content link) */
    protected function getCurrentTimestamp(): int
    {
        return time();
    }

    protected function getSpacesService(): ExternalDriveSpacesService
    {
        /** @var ExternalDriveSpacesService $externalDriveSpacesService */
        $externalDriveSpacesService = DDDService::instance()->getService(ExternalDriveSpacesService::class);
        return $externalDriveSpacesService;
    }

    protected function getContentService(): ExternalDriveContentService
    {
        /** @var ExternalDriveContentService $externalDriveContentService */
        $externalDriveContentService = DDDService::instance()->getService(ExternalDriveContentService::class);
        return $externalDriveContentService;
    }

    protected function getAgentConnectionsService(): AgentConnectionsService
    {
        /** @var AgentConnectionsService $agentConnectionsService */
        $agentConnectionsService = DDDService::instance()->getService(AgentConnectionsService::class);
        return $agentConnectionsService;
    }

    protected function getAgentConnectionOperationsService(): AgentConnectionOperationsService
    {
        /** @var AgentConnectionOperationsService $agentConnectionOperationsService */
        $agentConnectionOperationsService = DDDService::instance()->getService(AgentConnectionOperationsService::class);
        return $agentConnectionOperationsService;
    }

    protected function getDriveScopeService(): AgentConnectionDriveScopeService
    {
        /** @var AgentConnectionDriveScopeService $agentConnectionDriveScopeService */
        $agentConnectionDriveScopeService = DDDService::instance()->getService(AgentConnectionDriveScopeService::class);
        return $agentConnectionDriveScopeService;
    }


    protected function getExternalDriveBlobsService(): ExternalDriveBlobsService
    {
        /** @var ExternalDriveBlobsService $externalDriveBlobsService */
        $externalDriveBlobsService = DDDService::instance()->getService(ExternalDriveBlobsService::class);
        return $externalDriveBlobsService;
    }

    protected function getDriveContentGrantsService(): DriveContentGrantsService
    {
        /** @var DriveContentGrantsService $driveContentGrantsService */
        $driveContentGrantsService = DDDService::instance()->getService(DriveContentGrantsService::class);
        return $driveContentGrantsService;
    }

    protected function getDriveContentTokensService(): DriveContentTokensService
    {
        /** @var DriveContentTokensService $driveContentTokensService */
        $driveContentTokensService = DDDService::instance()->getService(DriveContentTokensService::class);
        return $driveContentTokensService;
    }

    protected function getDriveImportsService(): DriveImportsService
    {
        /** @var DriveImportsService $driveImportsService */
        $driveImportsService = DDDService::instance()->getService(DriveImportsService::class);
        return $driveImportsService;
    }

    /** Places by name (case-insensitive), then id */
    public static function compareSpaceListItems(DriveExternalSpaceListItem $listItem, DriveExternalSpaceListItem $otherListItem): int
    {
        return [mb_strtolower($listItem->displayName), $listItem->id] <=> [mb_strtolower($otherListItem->displayName), $otherListItem->id];
    }

    /** Connections by name (case-insensitive), then id */
    public static function compareConnectionListItems(DriveExternalConnectionListItem $listItem, DriveExternalConnectionListItem $otherListItem): int
    {
        return [mb_strtolower($listItem->connectionName), $listItem->agentConnectionId] <=> [mb_strtolower($otherListItem->connectionName), $otherListItem->agentConnectionId];
    }

    /** Folders before files, then by name (case-insensitive), then id */
    public static function compareChildItems(DriveExternalItem $childItem, DriveExternalItem $otherChildItem): int
    {
        return [$childItem->isFolder() ? 0 : 1, mb_strtolower((string)$childItem->displayName), (int)$childItem->id]
            <=> [$otherChildItem->isFolder() ? 0 : 1, mb_strtolower((string)$otherChildItem->displayName), (int)$otherChildItem->id];
    }
}
