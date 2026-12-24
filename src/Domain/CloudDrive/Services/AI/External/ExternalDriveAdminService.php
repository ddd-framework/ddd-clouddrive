<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\AI\External;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Entities\Archives\DriveArchive;
use DDD\Domain\CloudDrive\Entities\Archives\DriveArchiveBlobEntries;
use DDD\Domain\CloudDrive\Entities\Archives\DriveArchiveBlobEntry;
use DDD\Domain\CloudDrive\Entities\Archives\DriveArchiveSkippedItem;
use DDD\Domain\CloudDrive\Entities\Archives\DriveArchiveSkippedItems;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalBulkItemResult;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalBulkItemResults;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalArchiveFiles;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalCopyPlan;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalCopyRun;
use DDD\Domain\CloudDrive\Entities\AI\Transfers\DriveExternalCopyPart;
use DDD\Domain\CloudDrive\Services\DriveArchivesService;
use DDD\Infrastructure\Libs\Config;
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
use DDD\Domain\AI\Exceptions\Connections\AgentConnectionExpiredException;
use DDD\Domain\AI\Exceptions\Connections\AgentConnectionGrantRevokedException;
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
use DDD\Domain\CloudDrive\Entities\Content\DriveFileCard;
use DDD\Domain\CloudDrive\Entities\Content\DriveFileCards;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalConnectionListItem;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalContentAnswer;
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
use DDD\Domain\CloudDrive\Exceptions\DriveExternalAccessDeniedAtProviderException;
use DDD\Domain\CloudDrive\Exceptions\DriveExternalContentNotReleasedException;
use DDD\Domain\CloudDrive\Exceptions\DriveExternalNotFoundAtProviderException;
use DDD\Domain\CloudDrive\Exceptions\DriveExternalProviderUnavailableException;
use DDD\Domain\CloudDrive\Exceptions\DriveExternalSpaceUnavailableException;
use DDD\Domain\CloudDrive\Exceptions\DriveUnsafeNodeNameException;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpaceQuota;
use DDD\Domain\CloudDrive\Entities\Uploads\DriveTransferSettings;
use DDD\Domain\CloudDrive\Entities\Uploads\DriveUploadRequest;
use DDD\Domain\CloudDrive\Entities\Uploads\DriveUploadReservation;
use DDD\Domain\CloudDrive\Services\DriveContentGrantsService;
use DDD\Domain\CloudDrive\Services\DriveContentTokensService;
use DDD\Domain\CloudDrive\Services\DriveImportsService;
use DDD\Domain\CloudDrive\Services\DriveServiceSettingsService;
use DDD\Domain\CloudDrive\Services\DriveNodesService;
use DDD\Domain\CloudDrive\Services\DriveSpacesService;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceClient;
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
use DDD\Infrastructure\Services\IssuesLogService;
use DDD\Infrastructure\Untrusted\RasterImageDecoder;
use DDD\Infrastructure\Untrusted\UntrustedContentHeaders;
use finfo;
use DDD\Infrastructure\Services\Service;
use Psr\Log\LogLevel;
use Throwable;
use DDD\Domain\Base\Repo\DB\Doctrine\Scopes\ScopeBoundServiceStateInterface;
use DDD\Symfony\Messenger\WorkerStateResetterInterface;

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
class ExternalDriveAdminService extends Service implements ScopeBoundServiceStateInterface, WorkerStateResetterInterface
{
    public const int DEFAULT_CHILDREN_LIMIT = 200;

    public const int MAX_CHILDREN_LIMIT = 1000;

    public const int MAX_KNOWN_FOLDERS = 5000;

    public const int DEFAULT_SEARCH_LIMIT = 50;

    public const int MAX_SEARCH_LIMIT = 100;

    public const int MAX_PATH_DEPTH = 60;

    /** @var int The connected-drive references one file card read answers at most (as the drive's own cards) */
    public const int MAX_FILE_CARDS = 100;

    /** @var int The longest provider open link a card carries */
    public const int MAX_PROVIDER_OPEN_LINK_LENGTH = 2048;

    /** @var int How long the path above a folder root is kept before it is read at the provider again */
    public const int ROOT_PATH_CACHE_SECONDS = 600;

    public const string ROOT_PATH_CACHE_KEY_PREFIX = 'clouddrive_external_root_path_';

    /**
     * @var int Between two scans of an upload whose scan could not run yet
     * @deprecated 2.32.0: the intake waits in {@see ExternalDriveBlobsService::waitForVerdictOfBlob()}
     *     ({@see ExternalDriveBlobsService::SCAN_RETRY_MICROSECONDS}); unused here
     */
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
     * agent space it is a member of, each root the release that holds it allows. A connection that is expired, whose
     * grant was revoked at the provider (GRANT_REVOKED) or paused is listed with its status (nothing of it can be read
     * until it is connected again or resumed).
     */
    public function findSpaceListItemsOfAccount(int $accountId, bool $managesSystemConnections = false): DriveExternalSpaceListItems
    {
        $driveExternalSpaceListItems = new DriveExternalSpaceListItems();
        // the list also shows the places of a connection in ERROR (locked, with the way to connect it again); the agent's
        // mount names stay those of the places it reaches
        $listedSpaces = $this->getSpacesService()->findListedSpacesOfAccount($accountId, AgentConnectionReach::ofPerson());
        $this->rememberAgentMountNames($accountId, $this->getSpacesService()->findReachableSpacesOfAccount($accountId, AgentConnectionReach::ofPerson()));
        foreach ($listedSpaces->getElements() as $driveSpace) {
            try {
                $driveExternalSpaceListItem = $this->findSpaceListItem($driveSpace, $accountId, $managesSystemConnections);
            } catch (Throwable $throwable) {
                // one place that cannot be drawn (a provider error, a broken binding) never fails the whole list
                $this->logSpaceListItemFailure($driveSpace, $throwable);
                continue;
            }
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

    /** A place left out of the list of external drives: logged with its space id, the list goes on */
    protected function logSpaceListItemFailure(DriveSpace $driveSpace, Throwable $throwable): void
    {
        try {
            /** @var IssuesLogService $issuesLogService */
            $issuesLogService = DDDService::instance()->getService(IssuesLogService::class);
            $issuesLogService->logThrowable($throwable, LogLevel::WARNING, ['driveSpaceId' => (int)$driveSpace->id]);
        } catch (Throwable) {
            // the list never fails because of its log line
        }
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
        $connectionLevel = $this->getAgentConnectionsService()->getEffectiveLevel($agentConnection, AgentConnectionPermission::CAPABILITY_FILES, $accountId, AgentConnectionReach::ofPerson($rootItemId));
        $level = $this->lowerLevelBySpacePlaceOfPerson($connectionLevel, $driveSpace);
        $agentConnectionDriveRoot = $this->findDriveRoot($agentConnection, $rootItemId);
        $driveExternalSpaceFacts = new DriveExternalSpaceFacts();
        $driveExternalSpaceFacts->provider = (string)$agentConnection->provider;
        $driveExternalSpaceFacts->agentConnectionId = (int)$agentConnection->id;
        $driveExternalSpaceFacts->connectionName = $agentConnection->getLabel();
        $driveExternalSpaceFacts->accountLabel = $agentConnection->externalAddress;
        $driveExternalSpaceFacts->driveRootId = isset($agentConnectionDriveRoot->id) ? (int)$agentConnectionDriveRoot->id : null;
        $driveExternalSpaceFacts->rootItemId = $rootItemId;
        $driveExternalSpaceFacts->level = $level;
        $driveExternalSpaceFacts->isPlaceReadOnly = $level !== $connectionLevel;
        $driveExternalSpaceFacts->status = (string)$agentConnection->status;
        $isUsable = $agentConnection->isUsable();
        $driveExternalSpaceFacts->canWrite = $isUsable && static::isLevelEnoughFor($level, AgentConnectionAction::OPERATION_CREATE);
        $driveExternalSpaceFacts->canTrash = $isUsable && static::isLevelEnoughFor($level, AgentConnectionAction::OPERATION_DELETE);
        $rootItem = $this->getContentService()->findOrCreateRootItem($driveSpace);
        if ($isUsable && $level !== AgentConnectionPermission::LEVEL_OFF && !ExternalDriveContentService::hasCurrentRootFacts($rootItem)) {
            $rootItem = $this->readRootFacts($driveSpace, $rootItem, $accountId);
        }
        $driveExternalSpaceFacts->rootKind = ExternalDriveContentService::findRootKindOfRootItem($rootItem);
        $driveExternalSpaceFacts->webViewLink = $rootItem->webViewLink ?? null;
        $rootName = trim((string)($agentConnectionDriveRoot->itemName ?? ''));
        $driveExternalSpaceFacts->rootName = $rootName !== '' ? $rootName : (string)($rootItem->displayName ?? $driveSpace->title);
        $driveExternalSpaceFacts->visibility = $this->getAgentConnectionsService()->getVisibility($agentConnection);
        $driveExternalSpaceFacts->ownerLabel = $this->findOwnerLabel($agentConnection);
        $driveExternalSpaceFacts->statusSince = $this->findStatusSince($agentConnection);
        $driveExternalSpaceFacts->canReconnect = $this->mayAccountManageConnection($agentConnection, $accountId, $managesSystemConnections);
        $driveExternalSpaceFacts->agentMountName = $this->findAgentMountName($driveSpace, $accountId);
        // the folders above a released folder are the owner's: only the owner or a manager of the connection sees their
        // names (a shared folder: the names of the folders above it the account may read)
        if ($isUsable && $level !== AgentConnectionPermission::LEVEL_OFF
            && in_array($driveExternalSpaceFacts->rootKind, [DriveExternalSpaceFacts::ROOT_KIND_FOLDER, DriveExternalSpaceFacts::ROOT_KIND_SHARED_FOLDER], true)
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
     * the ones released to an agent space it is a member of), also one with no released root and one that is expired,
     * revoked at the provider (GRANT_REVOKED) or paused, each with its number of places. A connection is a drive connection when the account's FILES level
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

    // ── refusals of a place's reads ─────────────────────────────────────────────────────────────────────────────────

    /**
     * Runs a read of a place (a folder page, the folder tree, a search, an item) and answers every refusal in the one
     * shape of {@see DriveExternalRefusalTrait} with a machine-readable `reasonCode`:
     *
     * | case | exception | status | reasonCode |
     * |---|---|---|---|
     * | connection expired or its grant revoked (both CONNECTION_EXPIRED: connect again), paused, in error, root gone (before the call, or the call expired or revoked it) | {@see DriveExternalSpaceUnavailableException} | 403 | CONNECTION_EXPIRED, CONNECTION_PAUSED, CONNECTION_ERROR, ROOT_GONE |
     * | the folder / file is gone at the provider (status 404 / 410) or unknown to the mirror | {@see DriveExternalNotFoundAtProviderException} | 404 | FOLDER_NOT_FOUND_AT_PROVIDER, ITEM_NOT_FOUND_AT_PROVIDER |
     * | the provider refuses the connected account (status 401 / 403) | {@see DriveExternalAccessDeniedAtProviderException} | 403 | ACCESS_DENIED_AT_PROVIDER |
     * | the provider failed or did not answer (any other status, none) | {@see DriveExternalProviderUnavailableException} | 502 | PROVIDER_UNAVAILABLE |
     *
     * The status is the typed `providerStatus` of ddd-agents' connection exceptions ({@see findProviderStatus()}).
     *
     * Any other refusal (a guard: level, limits) passes unchanged.
     *
     * @template T
     * @param callable(mixed ...): T $read a method of this service, called with `$arguments`
     * @return T
     */
    protected function runPlaceRead(DriveSpace $driveSpace, int $accountId, ?int $driveExternalItemId, string $notFoundReasonCode, callable $read, mixed ...$arguments): mixed
    {
        try {
            return $read(...$arguments);
        } catch (DriveExternalSpaceUnavailableException|DriveExternalNotFoundAtProviderException|DriveExternalAccessDeniedAtProviderException|DriveExternalProviderUnavailableException $refusal) {
            throw $this->completeRefusal($refusal, $driveSpace, $driveExternalItemId);
        } catch (AgentConnectionExpiredException|AgentConnectionRefusedException|AgentConnectionProviderException $providerFailure) {
            throw $this->translateProviderFailure($providerFailure, $driveSpace, $accountId, $driveExternalItemId, $notFoundReasonCode);
        }
    }

    /**
     * The refusal of the place for a provider call's failure ({@see runPlaceRead()}): the connection's state first (the
     * gate marks an expired connection during the call), then the provider's status; a guard's refusal stays itself.
     */
    public function translateProviderFailure(Throwable $providerFailure, DriveSpace $driveSpace, int $accountId, ?int $driveExternalItemId, string $notFoundReasonCode): Throwable
    {
        try {
            $this->throwIfSpaceUnavailable($driveSpace, $accountId);
        } catch (DriveExternalSpaceUnavailableException $unavailable) {
            return $this->completeRefusal($unavailable, $driveSpace, $driveExternalItemId);
        }
        $message = static::removeProviderDetails($providerFailure->getMessage());
        if ($providerFailure instanceof AgentConnectionExpiredException) {
            // a refused refresh (ddd-agents 0.25: AgentConnectionGrantRevokedException, a subclass) asks for the same step
            return $this->completeRefusal(
                DriveExternalSpaceUnavailableException::forReason(
                    DriveExternalSpaceUnavailableException::REASON_CONNECTION_EXPIRED,
                    $providerFailure instanceof AgentConnectionGrantRevokedException
                        ? 'The access of the connection was revoked at the provider: it must be connected again before its files can be read.'
                        : 'The connection has expired: it must be connected again before its files can be read.',
                    null,
                    null
                ),
                $driveSpace,
                $driveExternalItemId
            );
        }
        $providerStatus = static::findProviderStatus($providerFailure);
        if ($providerStatus === 404 || $providerStatus === 410) {
            return $this->completeRefusal(
                DriveExternalNotFoundAtProviderException::forReason($notFoundReasonCode, $notFoundReasonCode === DriveExternalNotFoundAtProviderException::REASON_ITEM_NOT_FOUND_AT_PROVIDER
                    ? 'The file no longer exists at the provider.' : 'The folder no longer exists at the provider.', null, null),
                $driveSpace,
                $driveExternalItemId
            );
        }
        if ($providerStatus === 401 || $providerStatus === 403) {
            return $this->completeRefusal(
                DriveExternalAccessDeniedAtProviderException::forReason(DriveExternalAccessDeniedAtProviderException::REASON_ACCESS_DENIED_AT_PROVIDER, 'The provider refuses the connected account access here.' . ($message !== '' ? ' ' . $message : ''), null, null),
                $driveSpace,
                $driveExternalItemId
            );
        }
        if ($providerFailure instanceof AgentConnectionProviderException) {
            return $this->completeRefusal(
                DriveExternalProviderUnavailableException::forReason(DriveExternalProviderUnavailableException::REASON_PROVIDER_UNAVAILABLE, 'The drive provider did not answer or failed; try again later.', null, null),
                $driveSpace,
                $driveExternalItemId
            );
        }
        return $providerFailure;
    }

    /**
     * The provider's HTTP status of a refusal or failure: the typed field the adapters set (`getProviderStatus()` of
     * ddd-agents' connection exceptions, also behind the gate's wrapping); null when no provider answer stands behind it
     * (a guard, the network). The sentence is never read for it.
     */
    public static function findProviderStatus(Throwable $providerFailure): ?int
    {
        return AgentConnectionRefusedException::findProviderStatusOf($providerFailure);
    }

    /** The part of a provider's sentence after its status, without the status (for the person's message) */
    public static function removeProviderDetails(string $message): string
    {
        $message = (string)preg_replace('/^The drive provider (?:refused|failed)\s*\(\d{3}\):\s*/i', '', trim($message));
        return mb_substr($message, 0, 200);
    }

    /**
     * Fills the connection, space and item of a place's refusal where its thrower did not know them
     *
     * @template T of DriveExternalSpaceUnavailableException|DriveExternalNotFoundAtProviderException|DriveExternalAccessDeniedAtProviderException|DriveExternalProviderUnavailableException
     * @param T $refusal
     * @return T
     */
    protected function completeRefusal(
        DriveExternalSpaceUnavailableException|DriveExternalNotFoundAtProviderException|DriveExternalAccessDeniedAtProviderException|DriveExternalProviderUnavailableException $refusal,
        DriveSpace $driveSpace,
        ?int $driveExternalItemId
    ): DriveExternalSpaceUnavailableException|DriveExternalNotFoundAtProviderException|DriveExternalAccessDeniedAtProviderException|DriveExternalProviderUnavailableException {
        $refusal->driveSpaceId ??= (int)$driveSpace->id;
        $refusal->driveExternalItemId ??= $driveExternalItemId;
        if ($refusal->agentConnectionId === null) {
            $driveExternalSpace = $this->getSpacesService()->findBindingOfSpace((int)$driveSpace->id);
            $refusal->agentConnectionId = $driveExternalSpace !== null ? (int)$driveExternalSpace->agentConnectionId : null;
        }
        return $refusal;
    }

    // ── unusable connections ────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Why the content of a space cannot be read without asking the provider: the connection must be connected again
     * (EXPIRED, or GRANT_REVOKED of ddd-agents 0.25: both `CONNECTION_EXPIRED`, {@see doesConnectionNeedReconnect()}),
     * is PAUSED or in ERROR, or its root was found gone at the provider (root row LOST); null when nothing stored says so.
     */
    public function findUnavailableReasonCode(AgentConnection $agentConnection, string $rootItemId): ?string
    {
        $reasonCode = static::doesConnectionNeedReconnect($agentConnection) ? DriveExternalSpaceUnavailableException::REASON_CONNECTION_EXPIRED : match ((string)$agentConnection->status) {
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
     * Whether the connection's account must connect again before anything of it is read: ddd-agents' `needsReconnect()`
     * (EXPIRED or GRANT_REVOKED, since 0.25.0), else EXPIRED (an older ddd-agents has no other such status)
     */
    public static function doesConnectionNeedReconnect(AgentConnection $agentConnection): bool
    {
        return method_exists($agentConnection, 'needsReconnect')
            ? $agentConnection->needsReconnect()
            : $agentConnection->status === AgentConnection::STATUS_EXPIRED;
    }

    /**
     * Whether the provider refused the refresh of the connection's grant (GRANT_REVOKED of ddd-agents 0.25), as opposed
     * to a grant that ran out without a refresh token (EXPIRED); false with an older ddd-agents
     */
    public static function isConnectionGrantRevoked(AgentConnection $agentConnection): bool
    {
        // needsReconnect() and STATUS_GRANT_REVOKED arrive together (0.25.0): the constant is read only when it exists
        return method_exists($agentConnection, 'needsReconnect') && $agentConnection->status === AgentConnection::STATUS_GRANT_REVOKED;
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
            DriveExternalSpaceUnavailableException::REASON_CONNECTION_EXPIRED => static::isConnectionGrantRevoked($agentConnection)
                ? sprintf('The access of the connection "%s" was revoked at the provider: it must be connected again before its files can be read.', $agentConnection->getLabel())
                : sprintf('The connection "%s" has expired: it must be connected again before its files can be read.', $agentConnection->getLabel()),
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

    /** The cache key of a root's path or ancestors: per database scope, space and root */
    protected function buildRootCacheKey(string $cacheKeyPrefix, int $driveSpaceId, string $rootItemId): string
    {
        return $cacheKeyPrefix . static::buildScopeKeyPart() . $driveSpaceId . '_' . sha1($rootItemId);
    }

    /**
     * The active database scope in a cache key: `''` without a scope (keys unchanged), else 16 hex characters of the
     * scope ({@see EntityManagerFactory::getActiveScopeCacheKeyPrefix()}, hashed: it holds `@` and `|`) and `_`.
     * Tenants are separated by the key, never by clearing the cache.
     */
    protected static function buildScopeKeyPart(): string
    {
        $activeScopeCacheKeyPrefix = EntityManagerFactory::getActiveScopeCacheKeyPrefix();
        return $activeScopeCacheKeyPrefix === '' ? '' : substr(sha1($activeScopeCacheKeyPrefix), 0, 16) . '_';
    }

    /** The cached path above a root: null = not cached, '' = cached as "none" */
    protected function findCachedRootPath(int $driveSpaceId, string $rootItemId): ?string
    {
        $cachedRootPath = Cache::instance()->get($this->buildRootCacheKey(static::ROOT_PATH_CACHE_KEY_PREFIX, $driveSpaceId, $rootItemId));
        return is_string($cachedRootPath) ? $cachedRootPath : null;
    }

    protected function storeCachedRootPath(int $driveSpaceId, string $rootItemId, string $rootPath): void
    {
        Cache::instance()->set($this->buildRootCacheKey(static::ROOT_PATH_CACHE_KEY_PREFIX, $driveSpaceId, $rootItemId), $rootPath, static::ROOT_PATH_CACHE_SECONDS);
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
        return $this->runPlaceRead(
            $driveSpace,
            $accountId,
            $parentItemId,
            DriveExternalNotFoundAtProviderException::REASON_FOLDER_NOT_FOUND_AT_PROVIDER,
            $this->readChildrenPage(...),
            $driveSpace,
            $accountId,
            $parentItemId,
            $cursor,
            $limit
        );
    }

    /** {@see listChildren()} without the translation of the provider's refusals */
    protected function readChildrenPage(DriveSpace $driveSpace, int $accountId, ?int $parentItemId, ?string $cursor, ?int $limit): DriveExternalItemsPage
    {
        $driveReach = $this->requireReach($driveSpace, $accountId);
        $folderItem = $this->requireFolderOfSpace($driveSpace, $driveReach, $accountId, $parentItemId);
        $children = array_values($this->findFreshChildren($driveSpace, $driveReach, $folderItem, $accountId)->getElements());
        usort($children, [static::class, 'compareChildItems']);
        $limit = max(1, min(static::MAX_CHILDREN_LIMIT, $limit ?? static::DEFAULT_CHILDREN_LIMIT));
        $offset = static::parseOffsetCursor($cursor);
        $pageItems = array_slice($children, $offset, $limit);
        $driveExternalItemsPage = new DriveExternalItemsPage();
        $connectionLevel = $this->findLevel($driveReach, $accountId);
        $level = $this->lowerLevelByPlaceOfPerson($driveReach, $connectionLevel, $driveSpace, $folderItem);
        $driveExternalItemsPage->items = static::markPlaceReadOnly($this->buildListItems($driveSpace, static::toItemSet($pageItems), $level, $this->findAgentMountName($driveSpace, $accountId)), $level !== $connectionLevel);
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
        return $this->runPlaceRead(
            $driveSpace,
            $accountId,
            null,
            DriveExternalNotFoundAtProviderException::REASON_FOLDER_NOT_FOUND_AT_PROVIDER,
            $this->readKnownFolders(...),
            $driveSpace,
            $accountId
        );
    }

    /** {@see listKnownFolders()} without the translation of the provider's refusals */
    protected function readKnownFolders(DriveSpace $driveSpace, int $accountId): DriveExternalItemsPage
    {
        $driveReach = $this->requireReach($driveSpace, $accountId);
        $contentService = $this->getContentService();
        $this->findRootItemWithFacts($driveSpace, $driveReach, $accountId);
        $folderItems = array_values($contentService->findKnownFolders($driveSpace, static::MAX_KNOWN_FOLDERS + 1)->getElements());
        $driveExternalItemsPage = new DriveExternalItemsPage();
        $driveExternalItemsPage->isTruncated = count($folderItems) > static::MAX_KNOWN_FOLDERS;
        // the level at the root; a folder that is a place set to READ is marked on its own row
        $connectionLevel = $this->findLevel($driveReach, $accountId);
        $level = $this->lowerLevelByPlaceOfPerson($driveReach, $connectionLevel, $driveSpace, null);
        $driveExternalItemsPage->items = static::markPlaceReadOnly($this->buildListItems($driveSpace, static::toItemSet(array_slice($folderItems, 0, static::MAX_KNOWN_FOLDERS)), $level, $this->findAgentMountName($driveSpace, $accountId)), $level !== $connectionLevel);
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
        try {
            $driveExternalItem = $this->requireItem($driveExternalItemId);
        } catch (NotFoundException $notFoundException) {
            throw DriveExternalNotFoundAtProviderException::forReason(DriveExternalNotFoundAtProviderException::REASON_ITEM_NOT_FOUND_AT_PROVIDER, $notFoundException->getMessage(), null, null, $driveExternalItemId);
        }
        $driveSpace = $this->requireSpace((int)$driveExternalItem->driveSpaceId);
        return $this->runPlaceRead(
            $driveSpace,
            $accountId,
            $driveExternalItemId,
            DriveExternalNotFoundAtProviderException::REASON_ITEM_NOT_FOUND_AT_PROVIDER,
            $this->readItemDetails(...),
            $driveSpace,
            $driveExternalItem,
            $accountId
        );
    }

    /** {@see getItemDetails()} without the translation of the provider's refusals */
    protected function readItemDetails(DriveSpace $driveSpace, DriveExternalItem $driveExternalItem, int $accountId): DriveExternalItemDetails
    {
        $driveReach = $this->requireReach($driveSpace, $accountId);
        try {
            $insideItem = $this->getContentService()->requireItemInsideRoots($driveSpace, $driveReach, $driveExternalItem, $accountId);
        } catch (NotFoundException $notFoundException) {
            throw DriveExternalNotFoundAtProviderException::forReason(DriveExternalNotFoundAtProviderException::REASON_ITEM_NOT_FOUND_AT_PROVIDER, $notFoundException->getMessage(), null, null);
        }
        $connectionLevel = $this->findLevel($driveReach, $accountId);
        $level = $this->lowerLevelByPlaceOfPerson($driveReach, $connectionLevel, $driveSpace, $insideItem);
        $driveExternalItemDetails = $this->buildItemDetails($driveSpace, $insideItem, $level, $this->findAgentMountName($driveSpace, $accountId));
        if ($level !== $connectionLevel && isset($driveExternalItemDetails->item)) {
            $driveExternalItemDetails->item->isPlaceReadOnly = true;
        }
        return $driveExternalItemDetails;
    }

    /**
     * The file cards of connected-drive references (`external/<mirror item id>`) for the person who views them, e.g.
     * the rows of a `DriveFiles` card in a conversation. Each item is read fresh at the provider and proved inside the
     * released roots under the account's reach: with `$agentSpaceId` (the conversation's agent space) only the
     * account's own connection or the release to THAT space counts — a root restricted to agent spaces is read under
     * the release of the space the card was written in —, without it every space the account is a member of. An item
     * the account may not read, that left the roots, or whose provider refuses is left out, exactly like an unknown id
     * (the reason goes to the log). A card carries what the client knows of the item: name, type, size, date, the place
     * (the space's title), the provider's own open link and name. It carries no content URL: the bytes go through the
     * content and rendition routes of the external controller, under their checks (scan, reach, roots, revision).
     * Names are foreign: a control, text-direction or invisible character is written `<U+XXXX>`. Order: as asked,
     * duplicates once, at most {@see MAX_FILE_CARDS}.
     *
     * @param string[] $references any references; only `external/<id>` ones are answered
     */
    public function findFileCards(array $references, int $accountId, ?int $agentSpaceId = null): DriveFileCards
    {
        $driveFileCards = new DriveFileCards();
        $driveExternalItemIds = [];
        foreach ($references as $reference) {
            if (is_string($reference) && preg_match(DriveFileCards::EXTERNAL_REFERENCE_PATTERN, trim($reference), $referenceMatches) === 1) {
                $driveExternalItemIds[(int)$referenceMatches[1]] = true;
            }
        }
        $driveReachesBySpaceId = [];
        foreach (array_slice(array_keys($driveExternalItemIds), 0, static::MAX_FILE_CARDS) as $driveExternalItemId) {
            try {
                $driveExternalItem = $this->requireItem($driveExternalItemId);
                $driveSpace = $this->requireSpace((int)$driveExternalItem->driveSpaceId);
                // the reach of each space once per read
                $driveReachesBySpaceId[(int)$driveSpace->id] ??= $this->requireFileCardReach($driveSpace, $accountId, $agentSpaceId);
                $driveReach = $driveReachesBySpaceId[(int)$driveSpace->id];
                $insideItem = $this->getContentService()->requireItemInsideRoots($driveSpace, $driveReach, $driveExternalItem, $accountId);
                $driveFileCard = $this->buildFileCard($driveSpace, $insideItem, $driveReach->agentConnection);
                $driveFileCards->add($driveFileCard);
            } catch (Throwable $refusal) {
                // unreadable = nonexistent for the viewer: left out, the reason only in the log
                DDDService::instance()->getLogger()->info('[CloudDrive] a connected-drive file card was left out', [
                    'reference' => 'external/' . $driveExternalItemId,
                    'agentSpaceId' => $agentSpaceId,
                    'reason' => $refusal::class . ': ' . $refusal->getMessage(),
                ]);
            }
        }
        return $driveFileCards;
    }

    /**
     * The reach a file card of the space is read with ({@see findFileCards()}): in the conversation's agent space when
     * one is named, else the person's reach across the spaces the account is a member of.
     *
     * @throws ForbiddenException
     */
    protected function requireFileCardReach(DriveSpace $driveSpace, int $accountId, ?int $agentSpaceId): AgentConnectionDriveReach
    {
        $this->throwIfSpaceUnavailable($driveSpace, $accountId);
        return $agentSpaceId !== null
            ? $this->getSpacesService()->requireReachOfSpaceForPersonInAgentSpace($driveSpace, $accountId, $agentSpaceId)
            : $this->requireReach($driveSpace, $accountId);
    }

    /** The card of an item a person may read (proved by the caller): the facts of the mirror, the place, the provider's link */
    protected function buildFileCard(DriveSpace $driveSpace, DriveExternalItem $driveExternalItem, AgentConnection $agentConnection): DriveFileCard
    {
        $isFolder = $driveExternalItem->isFolder();
        $isNativeDocument = $driveExternalItem->isNativeDocument() || (string)$driveExternalItem->kind === AgentConnectionDriveItem::KIND_GOOGLE_OTHER;
        $driveFileCard = new DriveFileCard();
        $driveFileCard->reference = $driveExternalItem->buildReference();
        $driveFileCard->driveSpaceId = (int)$driveSpace->id;
        $driveFileCard->name = DriveNode::escapeUnsafeNameCharacters((string)($driveExternalItem->displayName ?? $driveExternalItem->filesystemName ?? ''));
        $driveFileCard->path = '/' . trim(DriveNode::escapeUnsafeNameCharacters((string)$driveExternalItem->path), '/');
        $driveFileCard->isFolder = $isFolder;
        $driveFileCard->sizeBytes = $isFolder || $isNativeDocument ? null : $driveExternalItem->sizeBytes;
        $driveFileCard->contentType = $isFolder ? null : $driveExternalItem->mimeType;
        $driveFileCard->modifiedAt = $driveExternalItem->modifiedAt;
        $driveFileCard->versionNumber = $driveExternalItem->surrogateVersion;
        $driveFileCard->hasPdfRendition = !$isFolder && $this->isPdfRenditionOffered($driveExternalItem);
        $driveFileCard->placeLabel = DriveNode::escapeUnsafeNameCharacters(trim((string)$driveSpace->title) !== '' ? (string)$driveSpace->title : $agentConnection->getLabel());
        $driveFileCard->providerName = ExternalDriveAgentStoreService::buildDriveNameOfProvider((string)$agentConnection->provider);
        $driveFileCard->providerOpenLink = static::findSafeProviderOpenLink($driveExternalItem->webViewLink);
        return $driveFileCard;
    }

    /**
     * The provider's link of an item when it is a plain https URL a browser may open in a new tab (no user info, no
     * white space or control characters, at most {@see MAX_PROVIDER_OPEN_LINK_LENGTH}); null for anything else
     */
    public static function findSafeProviderOpenLink(?string $providerLink): ?string
    {
        $providerLink = trim((string)$providerLink);
        if ($providerLink === '' || strlen($providerLink) > static::MAX_PROVIDER_OPEN_LINK_LENGTH || preg_match('/^[\x21-\x7E]+$/', $providerLink) !== 1) {
            return null;
        }
        $urlParts = parse_url($providerLink);
        if (!is_array($urlParts) || strtolower((string)($urlParts['scheme'] ?? '')) !== 'https' || ($urlParts['host'] ?? '') === ''
            || isset($urlParts['user']) || isset($urlParts['pass'])
        ) {
            return null;
        }
        return $providerLink;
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
        return $this->runPlaceRead(
            $driveSpace,
            $accountId,
            null,
            DriveExternalNotFoundAtProviderException::REASON_FOLDER_NOT_FOUND_AT_PROVIDER,
            $this->readSearchPage(...),
            $driveSpace,
            $accountId,
            $query,
            $continuation,
            $limit,
            $searchFilters
        );
    }

    /** {@see search()} without the translation of the provider's refusals */
    protected function readSearchPage(DriveSpace $driveSpace, int $accountId, string $query, ?string $continuation, ?int $limit, ?AgentConnectionDriveSearchFilters $searchFilters): DriveExternalItemsPage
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
        // the level at the root; a hit that is a place set to READ is marked on its own row
        $connectionLevel = $this->findLevel($driveReach, $accountId);
        $level = $this->lowerLevelByPlaceOfPerson($driveReach, $connectionLevel, $driveSpace, null);
        $driveExternalItemsPage->items = static::markPlaceReadOnly($this->buildListItems($driveSpace, static::toItemSet([...$fileItems, ...$folderItems]), $level, $this->findAgentMountName($driveSpace, $accountId)), $level !== $connectionLevel);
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
                : DriveSearchRequest::WORDS_OR_FILTER_REQUIRED_MESSAGE);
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
        $driveExternalContentAnswer = $this->requestContentGrant($driveExternalItemId, $accountId, $purpose);
        if (!$driveExternalContentAnswer->isReady()) {
            $driveExternalItem = $this->requireItem($driveExternalItemId);
            $exception = DriveExternalContentNotReleasedException::forReason(
                DriveExternalContentNotReleasedException::REASON_SCAN_PENDING,
                sprintf('"%s" is still being checked for malware; ask again in a few seconds.', (string)$driveExternalItem->displayName),
                null,
                (int)$driveExternalItem->driveSpaceId,
                (int)$driveExternalItem->id
            );
            $exception->retryAfterSeconds = $driveExternalContentAnswer->retryAfterSeconds;
            throw $exception;
        }
        return $driveExternalContentAnswer->grant;
    }

    /**
     * {@see createContentGrant()} that answers a running malware scan as a state instead of an error: READY with the
     * content URL, or PENDING (`reasonCode` SCAN_PENDING, `retryAfterSeconds` from {@see getContentScanRetryAfterSeconds()})
     * while the drive's intake still scans the bytes fetched at the first call. A view: a file within the setting
     * `connectedDriveViewing.skipMalwareScanUpToBytes` (100 MB) is shown without our malware scan while
     * `connectedDriveViewing.skipMalwareScan` is on ({@see ExternalDriveContentService::findOrStartViewMaterialization()}). A repeated call during the scan reads
     * the blob's state only: the bytes are fetched from the provider once per revision and format
     * ({@see ExternalDriveContentService::findOrStartMaterialization()}). A blocked file or one whose scan could not
     * run is refused with {@see DriveExternalContentNotReleasedException} (`CONTENT_INFECTED`, `CONTENT_BLOCKED`,
     * `CONTENT_SCAN_FAILED`).
     *
     * @throws NotFoundException
     * @throws ForbiddenException
     * @throws BadRequestException a folder, a native type without a view
     * @throws DriveExternalContentNotReleasedException a blocked or unscanned file
     * @throws InternalErrorException
     */
    public function requestContentGrant(int $driveExternalItemId, int $accountId, string $purpose = DriveContentGrant::PURPOSE_DOWNLOAD): DriveExternalContentAnswer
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
        $driveExternalMaterialization = $this->getContentService()->findOrStartViewMaterialization($driveSpace, $driveReach, $driveExternalItem, $format, $accountId);
        if ($driveExternalMaterialization->isScanPending()) {
            return DriveExternalContentAnswer::scanPending($this->getContentScanRetryAfterSeconds());
        }
        if (!$driveExternalMaterialization->isReleased()) {
            throw DriveExternalContentNotReleasedException::forItemAndBlob($driveExternalItem, $driveExternalMaterialization->driveBlob, (int)$driveReach->agentConnection->id);
        }
        $driveExternalRendition = $driveExternalMaterialization->driveExternalRendition;
        $driveExternalItem = $this->requireItem($driveExternalItemId);
        $driveContentDelivery = $this->buildContentDelivery($driveExternalItem, $driveExternalRendition, $purpose, false);
        return DriveExternalContentAnswer::ready($this->buildContentGrant($driveExternalItem, $driveExternalRendition, $driveContentDelivery, $accountId, false));
    }

    /** After how many seconds the screen asks again for content whose malware scan still runs (the answer's `retryAfterSeconds`) */
    protected function getContentScanRetryAfterSeconds(): int
    {
        return ExternalDriveContentService::CONTENT_SCAN_RETRY_AFTER_SECONDS;
    }

    /**
     * Where the PDF rendition of an item stands: an Office file is fetched once and converted by the worker
     * (K14 of the drive service: READY, PENDING or FAILED); a Google Doc, Sheet
     * or Slides is the provider's PDF export, READY at once. While the drive's intake still scans the fetched bytes
     * it answers PENDING with `reasonCode` SCAN_PENDING and `retryAfterSeconds`
     * ({@see DriveOfficeRendition::scanPending()}), like {@see requestContentGrant()}: a repeated call reads the blob's
     * state only, nothing is fetched from the provider again. Blocked or unscanned bytes are refused with
     * {@see DriveExternalContentNotReleasedException}. A view like the content route: within the setting's limit the
     * bytes are converted without our malware scan ({@see ExternalDriveContentService::findOrStartViewMaterialization()}).
     *
     * @throws NotFoundException
     * @throws ForbiddenException
     * @throws BadRequestException an item the server offers no rendition for
     * @throws DriveExternalContentNotReleasedException a blocked or unscanned file
     * @throws InternalErrorException
     */
    public function requestRendition(int $driveExternalItemId, int $accountId): DriveOfficeRendition
    {
        return $this->requestRenditionOfItem($driveExternalItemId, $accountId, false);
    }

    /**
     * {@see requestRendition()} for a client that asks again (the rendition route): the first view of a large file
     * (setting `connectedDriveViewing.deferFetchAboveBytes`, 8 MB) answers PENDING with `reasonCode` FETCH_PENDING and
     * `retryAfterSeconds` at once and fetches its bytes after the response
     * ({@see ExternalDriveContentService::findOrDeferViewMaterialization()}); the next calls read the bytes' state as
     * {@see requestRendition()} does (SCAN_PENDING, the conversion's PENDING, READY, a refusal).
     *
     * @throws NotFoundException
     * @throws ForbiddenException
     * @throws BadRequestException an item the server offers no rendition for
     * @throws DriveExternalContentNotReleasedException a blocked or unscanned file
     * @throws InternalErrorException
     */
    public function requestRenditionDeferringFetch(int $driveExternalItemId, int $accountId): DriveOfficeRendition
    {
        return $this->requestRenditionOfItem($driveExternalItemId, $accountId, true);
    }

    /** After how many seconds the screen asks again while the bytes of a file are fetched after the response */
    protected function getDeferredFetchRetryAfterSeconds(): int
    {
        return ExternalDriveContentService::DEFERRED_VIEW_FETCH_RETRY_AFTER_SECONDS;
    }

    /**
     * {@see requestRendition()}; `$mayDeferFetch`: a large file's first fetch runs after the response
     * ({@see requestRenditionDeferringFetch()})
     *
     * @throws NotFoundException
     * @throws ForbiddenException
     * @throws BadRequestException
     * @throws DriveExternalContentNotReleasedException
     * @throws InternalErrorException
     */
    protected function requestRenditionOfItem(int $driveExternalItemId, int $accountId, bool $mayDeferFetch): DriveOfficeRendition
    {
        $driveExternalItem = $this->requireItem($driveExternalItemId);
        $driveSpace = $this->requireSpace((int)$driveExternalItem->driveSpaceId);
        $driveReach = $this->requireReach($driveSpace, $accountId);
        if (!$this->isPdfRenditionOffered($driveExternalItem)) {
            throw new BadRequestException('This file has no PDF rendition.');
        }
        $isNativeDocument = $driveExternalItem->isNativeDocument();
        $format = $isNativeDocument ? DriveExternalRendition::FORMAT_PDF : DriveExternalRendition::FORMAT_ORIGINAL;
        $driveExternalMaterialization = $mayDeferFetch
            ? $this->getContentService()->findOrDeferViewMaterialization($driveSpace, $driveReach, $driveExternalItem, $format, $accountId)
            : $this->getContentService()->findOrStartViewMaterialization($driveSpace, $driveReach, $driveExternalItem, $format, $accountId);
        if ($driveExternalMaterialization === null) {
            return DriveOfficeRendition::fetchPending($this->getDeferredFetchRetryAfterSeconds());
        }
        if ($driveExternalMaterialization->isScanPending()) {
            return DriveOfficeRendition::scanPending($this->getContentScanRetryAfterSeconds());
        }
        if (!$driveExternalMaterialization->isReleased()) {
            throw DriveExternalContentNotReleasedException::forItemAndBlob($driveExternalItem, $driveExternalMaterialization->driveBlob, (int)$driveReach->agentConnection->id);
        }
        $driveExternalRendition = $driveExternalMaterialization->driveExternalRendition;
        $driveExternalItem = $this->requireItem($driveExternalItemId);
        if ($isNativeDocument) {
            $driveContentDelivery = $this->buildContentDelivery($driveExternalItem, $driveExternalRendition, DriveContentGrant::PURPOSE_RENDITION, false);
            return DriveOfficeRendition::create(DriveOfficeRendition::STATE_READY, null, $this->buildContentGrant($driveExternalItem, $driveExternalRendition, $driveContentDelivery, $accountId, false));
        }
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
        $driveExternalContentDelivery->fileName = DriveExternalRendition::findBaseFormat($driveExternalRendition->format) === DriveExternalRendition::FORMAT_ORIGINAL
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
        $level = $this->requireLevelFor($driveReach, $accountId, AgentConnectionAction::OPERATION_CREATE, $driveSpace);
        $folderItem = $this->requireFolderOfSpace($driveSpace, $driveReach, $accountId, $parentItemId);
        $this->requirePlaceAllowsPersonWrite($driveReach, $driveSpace, $folderItem);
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
        $level = $this->requireLevelFor($driveReach, $accountId, AgentConnectionAction::OPERATION_UPDATE, $driveSpace, $driveExternalItem);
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
                $this->requirePlaceAllowsPersonWrite($driveReach, $driveSpace, $targetFolderItem);
                $this->requireProviderAllowsEdit($targetFolderItem);
            }
        }
        if ($name !== null) {
            $name = static::requireValidName($name, (string)$driveExternalItem->displayName);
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
        $this->requireLevelFor($driveReach, $accountId, AgentConnectionAction::OPERATION_DELETE, $driveSpace, $driveExternalItem);
        if (($driveExternalItem->parentProviderItemId ?? null) === null) {
            throw new BadRequestException('The root of an external drive is never trashed.');
        }
        if (!($driveExternalItem->canTrash ?? false)) {
            throw new ForbiddenException(sprintf('The drive does not let this connection trash "%s".', DriveNode::escapeUnsafeNameCharacters((string)$driveExternalItem->displayName)));
        }
        $contentService = $this->getContentService();
        $parentItem = $contentService->findItemByProviderId($driveSpace, (string)$driveExternalItem->parentProviderItemId);
        $stepArguments = AgentConnectionStepArguments::forDriveStep(AgentConnectionDriveStepsService::STEP_TRASH);
        $stepArguments->itemId = (string)$driveExternalItem->providerItemId;
        $this->runPersonStep($driveReach, $accountId, AgentConnectionAction::OPERATION_DELETE, 'drive.trash', $stepArguments);
        $contentService->forgetItem($driveSpace, $driveExternalItem);
        return isset($parentItem->id) ? (int)$parentItem->id : null;
    }

    // ── bulk and ZIP ───────────────────────────────────────────────────────────────────────────────────────────────

    /** @var int The most items of one bulk move or bulk trash */
    public const int MAX_BULK_ITEMS = 200;

    /** @var int Default of `CloudDrive.settings.archives.externalMaxFiles`: the most files of a connected drive's ZIP */
    public const int DEFAULT_ARCHIVE_MAX_FILES = 500;

    /** @var int Default of `CloudDrive.settings.archives.externalMaxBytes`: their bytes together (as the provider lists them) */
    public const int DEFAULT_ARCHIVE_MAX_BYTES = 2 * 1024 * 1024 * 1024;

    /** @var int The deepest folder a connected drive's ZIP walks into */
    public const int MAX_ARCHIVE_DEPTH = 30;

    /**
     * Moves several items of one space into one of its folders, item by item ({@see moveItem()}): every item answers
     * done or skipped with its reason; one item never stops the others.
     *
     * @param int[] $driveExternalItemIds
     * @throws BadRequestException no items or too many
     */
    public function moveItems(array $driveExternalItemIds, int $accountId, int $targetParentItemId): DriveExternalBulkItemResults
    {
        $driveExternalBulkItemResults = new DriveExternalBulkItemResults();
        foreach (static::requireBulkItemIds($driveExternalItemIds) as $driveExternalItemId) {
            $driveExternalBulkItemResult = $this->runBulkItem($driveExternalItemId, $this->moveBulkItem(...), $driveExternalItemId, $accountId, $targetParentItemId);
            $driveExternalBulkItemResults->add($driveExternalBulkItemResult);
        }
        return $driveExternalBulkItemResults;
    }

    /** One item of {@see moveItems()}: moved, with the item as it lies now */
    protected function moveBulkItem(int $driveExternalItemId, int $accountId, int $targetParentItemId): DriveExternalBulkItemResult
    {
        $driveExternalItemDetails = $this->moveItem($driveExternalItemId, $accountId, $targetParentItemId, null);
        $driveExternalBulkItemResult = DriveExternalBulkItemResult::ok($driveExternalItemId);
        $driveExternalBulkItemResult->item = $driveExternalItemDetails->item ?? null;
        return $driveExternalBulkItemResult;
    }

    /** @var int The most files one copy of a connected drive copies (folders walked) */
    public const int MAX_COPY_FILES = 500;

    /**
     * Copies items of one connected drive into one of its folders, at the provider (Google `files.copy`, native
     * documents too): a folder with the files below it (folder paths made as needed, empty folders below it as folder
     * parts of the same batch, a selected empty folder by its own step). One batch step of ddd-agents per 50 files
     * ({@see AgentConnectionDriveStepsService::STEP_COPY_BATCH}); level CREATE of the connection, like a new folder or
     * an upload. A name taken in the target folder gets the host's copy name
     * ({@see \DDD\Domain\CloudDrive\Services\DriveSpacesService::buildCopyNameTemplates()}). Every item answers done
     * (with the copy and the files copied) or skipped with its reason; refusals of the whole call (the target folder,
     * the connection) answer the place's codes ({@see runPlaceRead()}).
     *
     * @param int[] $driveExternalItemIds
     * @throws BadRequestException no items, too many
     * @throws ForbiddenException the level
     */
    public function copyItems(int $driveSpaceId, array $driveExternalItemIds, int $accountId, int $targetParentItemId, string $copyNameTemplate, string $copyNameTemplateNumbered): DriveExternalBulkItemResults
    {
        $driveSpace = $this->requireSpace($driveSpaceId);
        $driveExternalItemIds = static::requireBulkItemIds($driveExternalItemIds);
        $driveReach = $this->requireReach($driveSpace, $accountId);
        $level = $this->requireLevelFor($driveReach, $accountId, AgentConnectionAction::OPERATION_CREATE, $driveSpace);
        $mountName = $this->findAgentMountName($driveSpace, $accountId);
        /** @var DriveExternalCopyRun $driveExternalCopyRun */
        $driveExternalCopyRun = $this->runPlaceRead(
            $driveSpace,
            $accountId,
            $targetParentItemId,
            DriveExternalNotFoundAtProviderException::REASON_FOLDER_NOT_FOUND_AT_PROVIDER,
            $this->readCopyTarget(...),
            $driveSpace,
            $driveReach,
            $accountId,
            $targetParentItemId
        );
        $driveExternalCopyRun->copyNameTemplate = $copyNameTemplate;
        $driveExternalCopyRun->copyNameTemplateNumbered = $copyNameTemplateNumbered;
        // a target folder inside a place set to READ: refused before a file is read, stored or scanned
        $this->requirePlaceAllowsPersonWrite($driveReach, $driveSpace, $driveExternalCopyRun->targetFolderItem);
        $this->requireProviderAllowsEdit($driveExternalCopyRun->targetFolderItem);
        $driveExternalBulkItemResults = new DriveExternalBulkItemResults();
        foreach ($driveExternalItemIds as $driveExternalItemId) {
            $driveExternalBulkItemResult = $this->runBulkItem(
                $driveExternalItemId,
                $this->copyBulkItem(...),
                $driveExternalItemId,
                $driveSpace,
                $driveReach,
                $accountId,
                $driveExternalCopyRun,
                $level,
                $mountName
            );
            $driveExternalBulkItemResults->add($driveExternalBulkItemResult);
        }
        return $driveExternalBulkItemResults;
    }

    /** The target folder of {@see copyItems()} with the names taken there (its children read fresh) */
    protected function readCopyTarget(DriveSpace $driveSpace, AgentConnectionDriveReach $driveReach, int $accountId, int $targetParentItemId): DriveExternalCopyRun
    {
        $targetFolderItem = $this->requireFolderOfSpace($driveSpace, $driveReach, $accountId, $targetParentItemId);
        return DriveExternalCopyRun::intoFolder($targetFolderItem, $this->findFreshChildren($driveSpace, $driveReach, $targetFolderItem, $accountId));
    }

    /**
     * One item of {@see copyItems()}: the folder made (with the files below it) or the file copied under a free name;
     * the run takes its name and counts its files only once it is copied
     */
    protected function copyBulkItem(
        int $driveExternalItemId,
        DriveSpace $driveSpace,
        AgentConnectionDriveReach $driveReach,
        int $accountId,
        DriveExternalCopyRun $driveExternalCopyRun,
        string $level,
        string $mountName
    ): DriveExternalBulkItemResult {
        $targetFolderItem = $driveExternalCopyRun->targetFolderItem;
        $driveExternalItem = $this->requireItem($driveExternalItemId);
        if ((int)$driveExternalItem->driveSpaceId !== (int)$driveSpace->id) {
            throw new BadRequestException('The item belongs to another drive: a copy stays inside its own drive.');
        }
        if ($driveExternalItem->isFolder() && $this->isItemInsideFolder($driveSpace, $targetFolderItem, $driveExternalItem)) {
            throw new BadRequestException('A folder is not copied into itself or into one of its own folders.');
        }
        $copyName = DriveSpacesService::findFreeCopyName(
            (string)$driveExternalItem->displayName,
            !$driveExternalItem->isFolder(),
            $driveExternalCopyRun->takenNames,
            $driveExternalCopyRun->copyNameTemplate,
            $driveExternalCopyRun->copyNameTemplateNumbered
        );
        // the copy is a new name: a stored name with such characters is not copied (the source keeps its name)
        static::requireNameWithoutUnsafeCharacters($copyName);
        if ($driveExternalItem->isFolder()) {
            $driveExternalCopyPlan = $this->buildCopyPlan($driveSpace, $driveReach, $accountId, $driveExternalItem, $copyName, static::MAX_COPY_FILES - $driveExternalCopyRun->copiedFileTotal);
        } else {
            $driveExternalCopyPlan = new DriveExternalCopyPlan();
            $driveExternalCopyPart = DriveExternalCopyPart::ofSourceItemInFolder($copyName, '', (string)$driveExternalItem->providerItemId);
            $driveExternalCopyPlan->addCopyPart($driveExternalCopyPart);
        }
        if ($driveExternalItem->isFolder()) {
            // the folder itself, also when it holds no file
            $stepArguments = AgentConnectionStepArguments::forDriveStep(AgentConnectionDriveStepsService::STEP_CREATE_FOLDER);
            $stepArguments->parentFolderId = (string)$targetFolderItem->providerItemId;
            $stepArguments->fileName = $copyName;
            $this->runPersonStep($driveReach, $accountId, AgentConnectionAction::OPERATION_CREATE, 'drive.copy', $stepArguments);
        }
        $refusedLines = $driveExternalCopyPlan->refusedLines;
        $copiedFileCount = 0;
        foreach (array_chunk(array_values($driveExternalCopyPlan->copyParts->getElements()), AgentConnectionDriveStepsService::MAXIMUM_COPY_PARTS) as $copyPartsBatch) {
            $stepArguments = AgentConnectionStepArguments::forDriveStep(AgentConnectionDriveStepsService::STEP_COPY_BATCH);
            $stepArguments->parentFolderId = (string)$targetFolderItem->providerItemId;
            $stepArguments->copyPartsJson = (string)json_encode(
                array_map(static fn(DriveExternalCopyPart $driveExternalCopyPart): array => $driveExternalCopyPart->toStepPart(), $copyPartsBatch),
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            );
            $sendResult = $this->runPersonStep($driveReach, $accountId, AgentConnectionAction::OPERATION_CREATE, 'drive.copy', $stepArguments);
            $copiedFileCount += count($sendResult->writtenLines);
            $refusedLines = array_merge($refusedLines, array_values($sendResult->refusedLines));
        }
        if (!$driveExternalItem->isFolder() && $copiedFileCount === 0) {
            throw new BadRequestException($refusedLines !== [] ? (string)$refusedLines[0] : 'The drive did not copy the file.');
        }
        $driveExternalCopyRun->recordCopy($copyName, $copiedFileCount);
        $driveExternalBulkItemResult = DriveExternalBulkItemResult::ok($driveExternalItemId);
        $driveExternalBulkItemResult->copiedFileCount = $copiedFileCount;
        $driveExternalBulkItemResult->refusedLines = $refusedLines;
        $copiedItem = $this->findCopiedItem($driveSpace, $driveReach, $targetFolderItem, $accountId, $copyName);
        $driveExternalBulkItemResult->item = $copiedItem !== null ? ($this->buildItemDetails($driveSpace, $copiedItem, $level, $mountName)->item ?? null) : null;
        return $driveExternalBulkItemResult;
    }

    /**
     * The copy of a folder of a connected drive as `$folderPath`: the files below it as copy parts (name, folder path
     * below the target, provider id), depth first, an empty folder below it as a folder part; deeper than
     * {@see MAX_ARCHIVE_DEPTH} or past `$maxFiles` they are named in its refused lines
     */
    protected function buildCopyPlan(DriveSpace $driveSpace, AgentConnectionDriveReach $driveReach, int $accountId, DriveExternalItem $folderItem, string $folderPath, int $maxFiles): DriveExternalCopyPlan
    {
        $driveExternalCopyPlan = new DriveExternalCopyPlan();
        $this->addFolderToCopyPlan($driveSpace, $driveReach, $accountId, $folderItem, $folderPath, 0, $driveExternalCopyPlan, $maxFiles);
        return $driveExternalCopyPlan;
    }

    /** One folder of {@see buildCopyPlan()} at `$depth` (0 = the copied folder itself), its parts added to the plan */
    protected function addFolderToCopyPlan(DriveSpace $driveSpace, AgentConnectionDriveReach $driveReach, int $accountId, DriveExternalItem $folderItem, string $folderPath, int $depth, DriveExternalCopyPlan $driveExternalCopyPlan, int $maxFiles): void
    {
        if ($depth >= static::MAX_ARCHIVE_DEPTH) {
            $driveExternalCopyPlan->addRefusedLine(DriveNode::escapeUnsafeNameCharacters($folderPath) . ': ' . sprintf('folders deeper than %d levels are not copied', static::MAX_ARCHIVE_DEPTH));
            return;
        }
        try {
            $children = array_values($this->findFreshChildren($driveSpace, $driveReach, $folderItem, $accountId)->getElements());
        } catch (NotFoundException|ForbiddenException|BadRequestException|AgentConnectionProviderException $refusal) {
            $driveExternalCopyPlan->addRefusedLine(DriveNode::escapeUnsafeNameCharacters($folderPath) . ': ' . $refusal->getMessage());
            return;
        }
        if ($children === [] && $depth > 0) {
            // an empty folder below the copied one: no file part would make it (the copied folder itself has its step)
            $driveExternalCopyPart = DriveExternalCopyPart::ofFolder(basename($folderPath), dirname($folderPath));
            $driveExternalCopyPlan->addCopyPart($driveExternalCopyPart);
            return;
        }
        usort($children, [static::class, 'compareChildItems']);
        foreach ($children as $childItem) {
            // a stored name with a control, text-direction or invisible character is not copied: its copy would be a new
            // name the character rule refuses (a folder with everything below it)
            $unsafeNameCharactersReason = DriveNode::findUnsafeNameCharactersReason((string)$childItem->displayName);
            if ($unsafeNameCharactersReason !== null) {
                $driveExternalCopyPlan->addRefusedLine(DriveNode::escapeUnsafeNameCharacters($folderPath . '/' . (string)$childItem->displayName) . ': not copied, ' . $unsafeNameCharactersReason);
                continue;
            }
            if ($childItem->isFolder()) {
                $this->addFolderToCopyPlan($driveSpace, $driveReach, $accountId, $childItem, $folderPath . '/' . (string)$childItem->displayName, $depth + 1, $driveExternalCopyPlan, $maxFiles);
                continue;
            }
            if ($driveExternalCopyPlan->countCopyParts() >= $maxFiles) {
                $driveExternalCopyPlan->addRefusedLine(DriveNode::escapeUnsafeNameCharacters($folderPath . '/' . (string)$childItem->displayName) . ': ' . sprintf('beyond the %d files of one copy', static::MAX_COPY_FILES));
                continue;
            }
            $driveExternalCopyPart = DriveExternalCopyPart::ofSourceItemInFolder((string)$childItem->displayName, $folderPath, (string)$childItem->providerItemId);
            $driveExternalCopyPlan->addCopyPart($driveExternalCopyPart);
        }
    }

    /** The copy just made in the target folder, by its name (the folder listed at the provider again) */
    protected function findCopiedItem(DriveSpace $driveSpace, AgentConnectionDriveReach $driveReach, DriveExternalItem $targetFolderItem, int $accountId, string $copyName): ?DriveExternalItem
    {
        try {
            $children = $this->getContentService()->refreshFolder($driveSpace, $driveReach, $targetFolderItem, $accountId);
        } catch (NotFoundException|ForbiddenException|BadRequestException|AgentConnectionProviderException) {
            // the copy is made; the list shows it on the next read
            return null;
        }
        foreach ($children->getElements() as $childItem) {
            if ((string)$childItem->displayName === $copyName) {
                return $childItem;
            }
        }
        return null;
    }

    // ── copy from our own drive into a connected drive ─────────────────────────────────────────────────────────────

    /**
     * Copies files of OUR drive into one folder of a connected drive ("save in Google Drive"), file by file: each file is
     * read under the person's own context (its READ right on our space decides; 404 when it may not read it), as its
     * released current version only; its bytes pass the intake of the target's EXTERNAL space (type policy, scan) and
     * reach the provider as ONE outward step `UPLOAD` of the person (level CREATE of the connection, the stage guard,
     * the limits; a person's step is no agent write: a place set to READ refuses it before a file is read, 403
     * `PLACE_READ_ONLY` with ddd-agents 0.38.0, {@see requirePlaceAllowsPersonWrite()}). A name taken in the
     * target folder gets the host's copy name ({@see DriveSpacesService::buildCopyNameTemplates()}); a name with a
     * control, text-direction or invisible character is skipped (`NAME_UNSAFE_CHARACTERS`). A folder of our drive is
     * skipped (`INVALID`): its files are copied by selecting them. Every file answers done (`driveNodeId`, the copy as
     * `item`, `copiedFileCount` 1) or skipped with its reason; refusals of the whole call (the target folder, the
     * connection) answer the place's codes ({@see runPlaceRead()}).
     *
     * @param int[] $driveNodeIds at most {@see MAX_BULK_ITEMS}
     * @throws BadRequestException no nodes, too many
     * @throws ForbiddenException the level
     * @throws NotFoundException the target space or folder
     */
    public function copyDriveNodesIntoFolder(int $driveSpaceId, array $driveNodeIds, int $accountId, int $targetParentItemId, string $copyNameTemplate, string $copyNameTemplateNumbered): DriveExternalBulkItemResults
    {
        $driveSpace = $this->requireSpace($driveSpaceId);
        $driveNodeIds = static::requireBulkItemIds($driveNodeIds, 'driveNodeIds');
        $driveReach = $this->requireReach($driveSpace, $accountId);
        $level = $this->requireLevelFor($driveReach, $accountId, AgentConnectionAction::OPERATION_CREATE, $driveSpace);
        $mountName = $this->findAgentMountName($driveSpace, $accountId);
        /** @var DriveExternalCopyRun $driveExternalCopyRun */
        $driveExternalCopyRun = $this->runPlaceRead(
            $driveSpace,
            $accountId,
            $targetParentItemId,
            DriveExternalNotFoundAtProviderException::REASON_FOLDER_NOT_FOUND_AT_PROVIDER,
            $this->readCopyTarget(...),
            $driveSpace,
            $driveReach,
            $accountId,
            $targetParentItemId
        );
        $driveExternalCopyRun->copyNameTemplate = $copyNameTemplate;
        $driveExternalCopyRun->copyNameTemplateNumbered = $copyNameTemplateNumbered;
        // a target folder inside a place set to READ: refused before a file is read, stored or scanned
        $this->requirePlaceAllowsPersonWrite($driveReach, $driveSpace, $driveExternalCopyRun->targetFolderItem);
        $this->requireProviderAllowsEdit($driveExternalCopyRun->targetFolderItem);
        $driveExternalBulkItemResults = new DriveExternalBulkItemResults();
        foreach ($driveNodeIds as $driveNodeId) {
            try {
                $driveExternalBulkItemResult = $this->copyDriveNodeIntoFolder($driveNodeId, $driveSpace, $driveReach, $accountId, $driveExternalCopyRun, $level, $mountName);
            } catch (NotFoundException $notFoundException) {
                $driveExternalBulkItemResult = DriveExternalBulkItemResult::skippedForNode($driveNodeId, DriveExternalBulkItemResult::REASON_NOT_FOUND, $notFoundException->getMessage());
            } catch (ForbiddenException $forbiddenException) {
                $driveExternalBulkItemResult = DriveExternalBulkItemResult::skippedForNode($driveNodeId, DriveExternalBulkItemResult::REASON_FORBIDDEN, $forbiddenException->getMessage());
            } catch (DriveUnsafeNodeNameException $unsafeNodeNameException) {
                $driveExternalBulkItemResult = DriveExternalBulkItemResult::skippedForNode($driveNodeId, DriveExternalBulkItemResult::REASON_NAME_UNSAFE_CHARACTERS, $unsafeNodeNameException->getMessage());
            } catch (BadRequestException $badRequestException) {
                $driveExternalBulkItemResult = DriveExternalBulkItemResult::skippedForNode($driveNodeId, DriveExternalBulkItemResult::REASON_INVALID, $badRequestException->getMessage());
            } catch (AgentConnectionProviderException $providerException) {
                $driveExternalBulkItemResult = DriveExternalBulkItemResult::skippedForNode($driveNodeId, DriveExternalBulkItemResult::REASON_PROVIDER_ERROR, $providerException->getMessage());
            }
            $driveExternalBulkItemResults->add($driveExternalBulkItemResult);
        }
        return $driveExternalBulkItemResults;
    }

    /**
     * One file of {@see copyDriveNodesIntoFolder()}: read, through the intake, uploaded under a free name and mirrored;
     * the run takes its name once it is written
     *
     * @throws NotFoundException|ForbiddenException|BadRequestException|InternalErrorException
     */
    protected function copyDriveNodeIntoFolder(
        int $driveNodeId,
        DriveSpace $driveSpace,
        AgentConnectionDriveReach $driveReach,
        int $accountId,
        DriveExternalCopyRun $driveExternalCopyRun,
        string $level,
        string $mountName
    ): DriveExternalBulkItemResult {
        $driveNode = $this->requireReadableDriveNode($driveNodeId);
        if ($driveNode->isFolder()) {
            throw new BadRequestException('A folder of the drive is copied by its files: select the files in it.');
        }
        if ($driveNode->currentVersionId === null) {
            throw new BadRequestException('Its content is not released (its malware scan is still running, or it was blocked): copy it again in a minute.');
        }
        $targetFolderItem = $driveExternalCopyRun->targetFolderItem;
        $copyName = DriveSpacesService::findFreeCopyName((string)$driveNode->name, true, $driveExternalCopyRun->takenNames, $driveExternalCopyRun->copyNameTemplate, $driveExternalCopyRun->copyNameTemplateNumbered);
        // the copy is a new name at the provider: a stored name with such characters is not copied
        static::requireNameWithoutUnsafeCharacters($copyName);
        $maxBytes = min(ExternalDriveSpacesService::EXTERNAL_MAXIMUM_FILE_BYTES, $driveSpace->getEffectiveMaxFileSizeBytes());
        if ($driveNode->sizeBytes !== null && (int)$driveNode->sizeBytes > $maxBytes) {
            throw new BadRequestException(sprintf('"%s" is larger than the %d MB a connected drive takes here.', DriveNode::escapeUnsafeNameCharacters((string)$driveNode->name), intdiv($maxBytes, 1024 * 1024)));
        }
        $content = $this->readDriveNodeContent($driveNode, $maxBytes);
        $externalDriveBlobsService = $this->getExternalDriveBlobsService();
        $driveUploadRequest = DriveUploadRequest::newInstance();
        $driveUploadRequest->sizeBytes = strlen($content);
        $driveUploadRequest->contentType = $driveNode->contentType !== null && $driveNode->contentType !== '' ? $driveNode->contentType : null;
        $driveUploadRequest->sha256 = hash('sha256', $content);
        $driveUploadRequest->fileName = $copyName;
        $driveExternalUpload = $externalDriveBlobsService->reserveUpload((int)$driveSpace->id, $driveUploadRequest);
        if (!$driveExternalUpload->reservation->isContentKnown) {
            $externalDriveBlobsService->sendUploadContent($driveExternalUpload->getDriveBlobId(), $content, strlen($content), $driveExternalUpload);
        }
        $uploadedBlobId = $driveExternalUpload->getDriveBlobId();
        $uploadedBlob = $externalDriveBlobsService->findBlob($uploadedBlobId);
        if ($uploadedBlob === null) {
            throw new InternalErrorException('The drive does not show the upload it just reserved.');
        }
        $releasedBlob = $this->ingestUpload($driveSpace, $uploadedBlob, $copyName, null);
        $isBlobKept = false;
        try {
            $stepArguments = AgentConnectionStepArguments::forDriveStep(AgentConnectionDriveStepsService::STEP_UPLOAD);
            $stepArguments->parentFolderId = (string)$targetFolderItem->providerItemId;
            $stepArguments->fileName = $copyName;
            $stepArguments->contentReference = ExternalDriveStepContentSourceService::buildContentReference($releasedBlob);
            $sendResult = $this->runPersonStep($driveReach, $accountId, AgentConnectionAction::OPERATION_CREATE, 'drive.copyFromDrive', $stepArguments);
            $writtenItem = $this->mirrorWrittenItem($driveSpace, $driveReach, (string)$sendResult->externalId, $targetFolderItem, $accountId);
            // the provider's new revision holds exactly these bytes: they are its rendition, nothing is fetched again
            $this->getContentService()->storeRenditionOfBlob($writtenItem, $releasedBlob, DriveExternalRendition::FORMAT_ORIGINAL);
            $isBlobKept = true;
        } finally {
            if (!$isBlobKept) {
                $this->discardUploadedBlob($releasedBlob, $uploadedBlobId);
            }
        }
        $driveExternalCopyRun->recordCopy($copyName, 1);
        $driveExternalBulkItemResult = DriveExternalBulkItemResult::okForNode($driveNodeId);
        $driveExternalBulkItemResult->copiedFileCount = 1;
        $driveExternalBulkItemResult->item = $this->buildItemDetails($driveSpace, $writtenItem, $level, $mountName)->item ?? null;
        return $driveExternalBulkItemResult;
    }

    /**
     * A node of our drive under the request's own context (USER: the person's READ right decides); 404 when it is gone
     * or not readable, or lies in a connected drive's space (those copy inside their drive)
     *
     * @throws NotFoundException
     */
    protected function requireReadableDriveNode(int $driveNodeId): DriveNode
    {
        /** @var DriveNodesService $driveNodesService */
        $driveNodesService = DDDService::instance()->getService(DriveNodesService::class);
        $driveNode = $driveNodesService->findNodeDetails($driveNodeId)?->driveNode;
        if (!$driveNode instanceof DriveNode || $driveNode->trashedAt !== null || $this->getSpacesService()->findCheckedBindingOfSpaceId((int)$driveNode->driveSpaceId) !== null) {
            throw new NotFoundException(sprintf('drive/%d is not a file of the drive you may read.', $driveNodeId));
        }
        return $driveNode;
    }

    /**
     * The bytes of the released current version of a file of our drive, under the request's own context (D4: its
     * READ right); a content larger than `$maxBytes` is refused by the service, never cut
     */
    protected function readDriveNodeContent(DriveNode $driveNode, int $maxBytes): string
    {
        /** @var DriveServiceClient $driveServiceClient */
        $driveServiceClient = DDDService::instance()->getService(DriveServiceClient::class);
        $response = $driveServiceClient->requestBytes('GET', '/nodes/' . (int)$driveNode->id . '/bytes', ['versionId' => (int)$driveNode->currentVersionId, 'maxBytes' => $maxBytes], null, [], $maxBytes);
        return (string)$response->bytes;
    }

    /**
     * Moves several items to the provider's trash, item by item ({@see trashItem()}), each done or skipped with its reason
     *
     * @param int[] $driveExternalItemIds
     * @throws BadRequestException no items or too many
     */
    public function trashItems(array $driveExternalItemIds, int $accountId): DriveExternalBulkItemResults
    {
        $driveExternalBulkItemResults = new DriveExternalBulkItemResults();
        foreach (static::requireBulkItemIds($driveExternalItemIds) as $driveExternalItemId) {
            $driveExternalBulkItemResult = $this->runBulkItem($driveExternalItemId, $this->trashBulkItem(...), $driveExternalItemId, $accountId);
            $driveExternalBulkItemResults->add($driveExternalBulkItemResult);
        }
        return $driveExternalBulkItemResults;
    }

    /** One item of {@see trashItems()}: in the provider's trash, with the folder it lay in */
    protected function trashBulkItem(int $driveExternalItemId, int $accountId): DriveExternalBulkItemResult
    {
        $parentNodeId = $this->trashItem($driveExternalItemId, $accountId);
        $driveExternalBulkItemResult = DriveExternalBulkItemResult::ok($driveExternalItemId);
        $driveExternalBulkItemResult->parentNodeId = $parentNodeId;
        return $driveExternalBulkItemResult;
    }

    /**
     * One item of a bulk call: its result, or skipped with the reason of the refusal (the person reads it per row)
     *
     * @param callable(mixed ...): DriveExternalBulkItemResult $work a method of this service, called with `$arguments`
     */
    protected function runBulkItem(int $driveExternalItemId, callable $work, mixed ...$arguments): DriveExternalBulkItemResult
    {
        try {
            return $work(...$arguments);
        } catch (NotFoundException $notFoundException) {
            return DriveExternalBulkItemResult::skipped($driveExternalItemId, DriveExternalBulkItemResult::REASON_NOT_FOUND, $notFoundException->getMessage());
        } catch (ForbiddenException $forbiddenException) {
            // a place set to READ keeps its own code, so the row says why in the person's language (not "the provider")
            $reasonCode = is_a($forbiddenException, static::PLACE_READ_ONLY_EXCEPTION_CLASS)
                ? DriveExternalBulkItemResult::REASON_PLACE_READ_ONLY
                : DriveExternalBulkItemResult::REASON_FORBIDDEN;
            return DriveExternalBulkItemResult::skipped($driveExternalItemId, $reasonCode, $forbiddenException->getMessage());
        } catch (DriveUnsafeNodeNameException $unsafeNodeNameException) {
            return DriveExternalBulkItemResult::skipped($driveExternalItemId, DriveExternalBulkItemResult::REASON_NAME_UNSAFE_CHARACTERS, $unsafeNodeNameException->getMessage());
        } catch (BadRequestException $badRequestException) {
            return DriveExternalBulkItemResult::skipped($driveExternalItemId, DriveExternalBulkItemResult::REASON_INVALID, $badRequestException->getMessage());
        } catch (AgentConnectionProviderException $providerException) {
            return DriveExternalBulkItemResult::skipped($driveExternalItemId, DriveExternalBulkItemResult::REASON_PROVIDER_ERROR, $providerException->getMessage());
        }
    }

    /**
     * @param int[] $driveExternalItemIds
     * @param string $fieldName the request field the ids came in, named by the refusal of an empty list
     * @return int[]
     * @throws BadRequestException
     */
    public static function requireBulkItemIds(array $driveExternalItemIds, string $fieldName = 'driveExternalItemIds'): array
    {
        $driveExternalItemIds = array_values(array_unique(array_filter(array_map('intval', $driveExternalItemIds), static fn(int $driveExternalItemId): bool => $driveExternalItemId > 0)));
        if ($driveExternalItemIds === []) {
            throw new BadRequestException(sprintf('Name the items (%s).', $fieldName));
        }
        if (count($driveExternalItemIds) > static::MAX_BULK_ITEMS) {
            throw new BadRequestException(sprintf('One call takes at most %d items; %d were sent.', static::MAX_BULK_ITEMS, count($driveExternalItemIds)));
        }
        return $driveExternalItemIds;
    }

    /**
     * A ZIP of items of one connected drive (folders with everything below them): each file fetched through the
     * connection as for a single download (a Google Doc, Sheet or Slides as its PDF export), scanned by the drive's
     * intake, then the released blobs go to the service's K18 with their paths. A file that cannot be fetched, is not
     * released or exceeds the limits (`CloudDrive.settings.archives.externalMaxFiles` / `externalMaxBytes`) is left
     * out and listed in the ZIP; the service applies its own limits on top.
     *
     * @param int[] $driveExternalItemIds
     * @throws NotFoundException
     * @throws ForbiddenException
     * @throws BadRequestException
     * @throws InternalErrorException
     */
    public function prepareArchive(int $driveSpaceId, int $accountId, array $driveExternalItemIds, ?string $fileName = null): DriveArchive
    {
        $driveSpace = $this->requireSpace($driveSpaceId);
        $driveReach = $this->requireReach($driveSpace, $accountId);
        $maxFiles = max(1, (int)(Config::get('CloudDrive.settings.archives.externalMaxFiles') ?? static::DEFAULT_ARCHIVE_MAX_FILES));
        $maxBytes = max(1, (int)(Config::get('CloudDrive.settings.archives.externalMaxBytes') ?? static::DEFAULT_ARCHIVE_MAX_BYTES));
        $contentService = $this->getContentService();
        $skippedItems = new DriveArchiveSkippedItems();
        $driveExternalArchiveFiles = new DriveExternalArchiveFiles();
        $selectedItems = [];
        foreach (static::requireBulkItemIds($driveExternalItemIds) as $driveExternalItemId) {
            $driveExternalItem = $contentService->findItemById($driveSpace, $driveExternalItemId);
            if ($driveExternalItem === null) {
                static::addArchiveSkippedItem($skippedItems, '#' . $driveExternalItemId, 'NOT_FOUND', 'not found in this drive');
                continue;
            }
            $selectedItems[] = $driveExternalItem;
        }
        foreach ($selectedItems as $driveExternalItem) {
            if (!$driveExternalItem->isFolder()) {
                $driveExternalArchiveFiles->addFile($driveExternalItem, '');
                continue;
            }
            $this->collectArchiveFiles($driveSpace, $driveReach, $accountId, $driveExternalItem, (string)$driveExternalItem->displayName, 0, $driveExternalArchiveFiles, $skippedItems, $maxFiles);
        }
        $driveArchiveBlobEntries = new DriveArchiveBlobEntries();
        $fileCount = 0;
        $totalBytes = 0;
        foreach ($driveExternalArchiveFiles->getElements() as $driveExternalArchiveFile) {
            $driveExternalItem = $driveExternalArchiveFile->driveExternalItem;
            $folderPath = $driveExternalArchiveFile->folderPath;
            $itemPath = ($folderPath !== '' ? $folderPath . '/' : '') . (string)$driveExternalItem->displayName;
            if ($fileCount >= $maxFiles || $totalBytes + (int)($driveExternalItem->sizeBytes ?? 0) > $maxBytes) {
                static::addArchiveSkippedItem($skippedItems, $itemPath, DriveArchiveSkippedItem::REASON_LIMIT, sprintf('beyond the limits of one download (%d files, %s)', $maxFiles, static::formatArchiveBytes($maxBytes)));
                continue;
            }
            try {
                $format = in_array((string)$driveExternalItem->kind, static::KINDS_WITH_PDF_EXPORT, true)
                    ? DriveExternalRendition::FORMAT_PDF
                    : ExternalDriveContentService::findViewFormat($driveExternalItem);
                $driveExternalRendition = $contentService->materializeAs($driveSpace, $driveReach, $driveExternalItem, $format, $accountId);
                $driveContentDelivery = $this->buildContentDelivery($this->requireItem((int)$driveExternalItem->id), $driveExternalRendition, DriveContentGrant::PURPOSE_DOWNLOAD, false);
            } catch (NotFoundException|ForbiddenException|BadRequestException|AgentConnectionProviderException $refusal) {
                static::addArchiveSkippedItem($skippedItems, $itemPath, DriveArchiveSkippedItem::REASON_EXPORT_FAILED, $refusal->getMessage());
                continue;
            }
            $storedPath = ($folderPath !== '' ? $folderPath . '/' : '') . (string)($driveContentDelivery->fileName ?: $driveExternalItem->displayName);
            $driveArchiveBlobEntry = DriveArchiveBlobEntry::create((int)$driveContentDelivery->driveBlobId, $storedPath);
            $driveArchiveBlobEntries->add($driveArchiveBlobEntry);
            $fileCount++;
            $totalBytes += (int)($driveContentDelivery->sizeBytes ?? $driveExternalItem->sizeBytes ?? 0);
        }
        $defaultName = count($selectedItems) === 1 ? (string)$selectedItems[0]->displayName : (string)($driveSpace->title ?? 'files');
        return $this->getDriveArchivesService()->prepareBlobArchive($driveSpaceId, $driveArchiveBlobEntries, $skippedItems, $fileName ?? $defaultName);
    }

    /**
     * The files below a folder of a connected drive with their folder path, depth first (the mirror's fresh children,
     * listed at the provider when older than the refresh time), added to `$driveExternalArchiveFiles` (the files of
     * every selected item together: the walk stops past four times the limit of files)
     */
    protected function collectArchiveFiles(DriveSpace $driveSpace, AgentConnectionDriveReach $driveReach, int $accountId, DriveExternalItem $folderItem, string $folderPath, int $depth, DriveExternalArchiveFiles $driveExternalArchiveFiles, DriveArchiveSkippedItems $skippedItems, int $maxFiles): void
    {
        if ($depth >= static::MAX_ARCHIVE_DEPTH) {
            static::addArchiveSkippedItem($skippedItems, $folderPath, DriveArchiveSkippedItem::REASON_LIMIT, sprintf('folders deeper than %d levels are left out', static::MAX_ARCHIVE_DEPTH));
            return;
        }
        try {
            $children = array_values($this->findFreshChildren($driveSpace, $driveReach, $folderItem, $accountId)->getElements());
        } catch (NotFoundException|ForbiddenException|BadRequestException|AgentConnectionProviderException $refusal) {
            static::addArchiveSkippedItem($skippedItems, $folderPath, DriveArchiveSkippedItem::REASON_EXPORT_FAILED, $refusal->getMessage());
            return;
        }
        usort($children, [static::class, 'compareChildItems']);
        foreach ($children as $childItem) {
            if ($childItem->isFolder()) {
                $this->collectArchiveFiles($driveSpace, $driveReach, $accountId, $childItem, $folderPath . '/' . (string)$childItem->displayName, $depth + 1, $driveExternalArchiveFiles, $skippedItems, $maxFiles);
                continue;
            }
            // the limit is applied when the files are fetched; a walk past it only names them as left out
            $driveExternalArchiveFiles->addFile($childItem, $folderPath);
            if ($driveExternalArchiveFiles->count() > $maxFiles * 4) {
                static::addArchiveSkippedItem($skippedItems, $folderPath, DriveArchiveSkippedItem::REASON_LIMIT, 'the folder holds more files than one download takes');
                return;
            }
        }
    }

    protected static function addArchiveSkippedItem(DriveArchiveSkippedItems $skippedItems, string $path, string $reasonCode, string $reason): void
    {
        $driveArchiveSkippedItem = DriveArchiveSkippedItem::create($path, $reasonCode, $reason);
        $skippedItems->add($driveArchiveSkippedItem);
    }

    protected static function formatArchiveBytes(int $bytes): string
    {
        return $bytes >= 1024 ** 3 ? round($bytes / 1024 ** 3, 1) . ' GB' : round($bytes / 1024 ** 2, 1) . ' MB';
    }

    /**
     * The fetch of a connected drive's ZIP: the account still reaches the drive (its connection, the release, the
     * root); the files were checked when the archive was prepared
     *
     * @throws NotFoundException
     * @throws ForbiddenException
     */
    public function requireArchiveReach(int $driveSpaceId, int $accountId): void
    {
        $this->requireReach($this->requireSpace($driveSpaceId), $accountId);
    }

    protected function getDriveArchivesService(): DriveArchivesService
    {
        /** @var DriveArchivesService $driveArchivesService */
        $driveArchivesService = DDDService::instance()->getService(DriveArchivesService::class);
        return $driveArchivesService;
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
        // a place set to READ refuses before any byte is stored
        $this->requireLevelFor($driveReach, $accountId, AgentConnectionAction::OPERATION_CREATE, $driveSpace);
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
        $this->requireLevelFor($driveReach, $accountId, AgentConnectionAction::OPERATION_CREATE, $driveSpace);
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
     * A scan that has not ended within the wait (a multi-tenant drive scans in its queue) keeps the upload: the answer
     * is the folder (or the file it replaces) with `uploadState` PENDING, `reasonCode` SCAN_PENDING and
     * `retryAfterSeconds` ({@see buildPendingUploadDetails()}), nothing is written. The same completion sent again
     * reads the blob's state instead of queueing another scan and continues once it is RELEASED; only a refusing
     * verdict (blocked, infected, a scan that failed) purges the upload and answers 400.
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
        $level = $this->requireLevelFor($driveReach, $accountId, AgentConnectionAction::OPERATION_CREATE, $driveSpace);
        $folderItem = $this->requireFolderOfSpace($driveSpace, $driveReach, $accountId, $parentItemId);
        // a folder inside a place set to READ: refused before the bytes pass the intake (scan) or reach the provider
        $this->requirePlaceAllowsPersonWrite($driveReach, $driveSpace, $folderItem);
        $name = trim($name);
        $existingItem = null;
        foreach ($this->findFreshChildren($driveSpace, $driveReach, $folderItem, $accountId)->getElements() as $childItem) {
            if ((string)$childItem->displayName === $name) {
                $existingItem = $childItem;
                break;
            }
        }
        // a new file meets the character rule of new names; the content of a file stored under such a name is replaced
        $name = static::requireValidName($name, $existingItem !== null ? (string)$existingItem->displayName : null);
        if ($existingItem !== null && $this->isUploadContentOfItem($existingItem, $driveBlob)) {
            // this upload arrived already (a completion whose answer the client never saw): the file as it is
            return $this->buildItemDetails($driveSpace, $existingItem, $level, $this->findAgentMountName($driveSpace, $accountId));
        }
        if ($driveBlob->state === DriveBlob::STATE_PURGING) {
            // closed and not the content of a file of this name here: nothing to complete, nothing to conflict with
            throw new BadRequestException(static::CLOSED_UPLOAD_MESSAGE);
        }
        if ($existingItem !== null && (string)$existingItem->kind !== AgentConnectionDriveItem::KIND_FILE) {
            throw new BadRequestException(sprintf('"%s" is a %s in this folder: only the content of a file is replaced. Choose another name.', DriveNode::escapeUnsafeNameCharacters($name), $existingItem->isFolder() ? 'folder' : 'native document'));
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
        $releasedBlob = $this->ingestUploadKeepingPendingScan($driveSpace, $driveBlob, $name, $scanWaitSeconds, $uploadedBlobId);
        if ($releasedBlob->state === DriveBlob::STATE_PENDING) {
            // the scan runs on: the upload is kept for the completion sent again, nothing reaches the provider yet
            return $this->buildPendingUploadDetails($driveSpace, $existingItem ?? $folderItem, $level, $accountId);
        }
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

    /** The lock key of an upload's completion: per database scope and blob */
    protected function buildCompletionLockKey(int $driveBlobId): string
    {
        return static::COMPLETION_LOCK_KEY_PREFIX . static::buildScopeKeyPart() . $driveBlobId;
    }

    /**
     * @return string|null the token of the lock; null while another request holds it; {@see NO_COMPLETION_LOCK} where
     *     no cache locks across hosts (the completion then runs unguarded; a repeated one is still recognised by the
     *     stored rendition)
     */
    protected function acquireCompletionLock(int $driveBlobId): ?string
    {
        try {
            return Cache::instance(Cache::CACHE_GROUP_REDIS)->acquireLock($this->buildCompletionLockKey($driveBlobId), static::COMPLETION_LOCK_SECONDS);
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
        Cache::instance(Cache::CACHE_GROUP_REDIS)->releaseLock($this->buildCompletionLockKey($driveBlobId), $lockToken);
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
        $driveBlob = $this->ingestUploadKeepingPendingScan($driveSpace, $driveBlob, $fileName, $scanWaitSeconds, $uploadedBlobId);
        if ($driveBlob->state === DriveBlob::STATE_PENDING) {
            $this->discardUploadedBlob($driveBlob, $uploadedBlobId);
            throw new BadRequestException(sprintf('Not uploaded: the drive did not release "%s" (pending): the malware scan did not end within the wait; upload it again in a minute.', $fileName));
        }
        return $driveBlob;
    }

    /**
     * {@see ingestUpload()} that keeps an upload whose scan has not ended within `$scanWaitSeconds` (default
     * {@see DriveImportsService::DEFAULT_SCAN_WAIT_SECONDS}; {@see ExternalDriveBlobsService::ingestBlobWaitingForVerdict()}):
     * answers the RELEASED blob (an equal released blob of the space wins) or the PENDING one. An upload an earlier
     * completion ingested already is read, not ingested again. Any other state is refused with the intake's reason and
     * the upload is purged.
     *
     * @param int $uploadedBlobId the blob of the upload (the one purged on a refusal)
     * @throws BadRequestException
     * @throws InternalErrorException
     */
    protected function ingestUploadKeepingPendingScan(DriveSpace $driveSpace, DriveBlob $driveBlob, string $fileName, ?float $scanWaitSeconds, int $uploadedBlobId): DriveBlob
    {
        $externalDriveBlobsService = $this->getExternalDriveBlobsService();
        $scanWaitSeconds ??= DriveImportsService::DEFAULT_SCAN_WAIT_SECONDS;
        // K11 with a real wait, then the blob read again while its queued scan runs; an upload an earlier completion
        // ingested already (PENDING) is only read: no second scan is queued
        $driveBlob = match ($driveBlob->state) {
            DriveBlob::STATE_RELEASED => $driveBlob,
            DriveBlob::STATE_PENDING => $externalDriveBlobsService->waitForVerdictOfBlob($driveBlob, $fileName, $scanWaitSeconds),
            // K11: completion, the space's type policy and the scan (a RELEASED blob of equal content released before
            // wins and is answered instead; the uploaded one waits for the sweep, keeping the hash the intake computed,
            // so a repeated completion recognises it)
            default => $externalDriveBlobsService->ingestBlobWaitingForVerdict((int)$driveBlob->id, $fileName, $scanWaitSeconds),
        };
        // a multi-tenant service scans in its queue: a scan that did not end within the wait leaves the blob PENDING
        if (!in_array($driveBlob->state, [DriveBlob::STATE_RELEASED, DriveBlob::STATE_PENDING], true)) {
            $state = strtolower(str_replace('_', ' ', (string)$driveBlob->state));
            $stateReason = (string)($driveBlob->findReadableStateReason() ?? '');
            $this->discardUploadedBlob($driveBlob, $uploadedBlobId);
            throw new BadRequestException(sprintf('Not uploaded: the drive did not release "%s" (%s)%s.', $fileName, $state, $stateReason !== '' ? ': ' . $stateReason : ''));
        }
        return $driveBlob;
    }

    /**
     * The answer of a completion whose scan still runs: the folder (or the file the upload replaces) with `uploadState`
     * PENDING, `reasonCode` SCAN_PENDING and `retryAfterSeconds` ({@see getContentScanRetryAfterSeconds()})
     *
     * @throws NotFoundException
     * @throws InternalErrorException
     */
    protected function buildPendingUploadDetails(DriveSpace $driveSpace, DriveExternalItem $driveExternalItem, string $level, int $accountId): DriveExternalItemDetails
    {
        $driveExternalItemDetails = $this->buildItemDetails($driveSpace, $driveExternalItem, $level, $this->findAgentMountName($driveSpace, $accountId));
        $driveExternalItemDetails->uploadState = DriveExternalItemDetails::UPLOAD_STATE_PENDING;
        $driveExternalItemDetails->reasonCode = DriveExternalContentNotReleasedException::REASON_SCAN_PENDING;
        $driveExternalItemDetails->retryAfterSeconds = $this->getContentScanRetryAfterSeconds();
        return $driveExternalItemDetails;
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
     * Copies one external file into a folder of one of OUR spaces ("In Drive kopieren"): the bytes are fetched through
     * the gate (reach, roots; {@see ExternalDriveContentService::fetchContentForCopy()}), then written by the drive's
     * import ({@see DriveImportsService::importFileContentOfOrigin()}: the caller's write right on the target space, the
     * flow rule, the origin in the version comment and the history). The copy's ingest runs after the call: nothing
     * waits for a scan, the file is PENDING until it is released. A provider that checks files for malware itself
     * (declared by its adapter, {@see ExternalDriveProviderMalwareScansService}) stands for our scan within its limit
     * and for anything but an archive: the write claims its verdict and the drive service decides. A Google Doc or
     * Slides is copied as its markdown view, a Sheet as CSV. No file source `external` exists: the reference only
     * labels the origin.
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
        $format = ExternalDriveContentService::findViewFormat($driveExternalItem);
        $driveImportsService = $this->getDriveImportsService();
        $maxBytes = min($driveImportsService->getMaxImportBytes(), $targetDriveSpace->getEffectiveMaxFileSizeBytes());
        $providerSizeBytes = !$driveExternalItem->isNativeDocument() && ($driveExternalItem->sizeBytes ?? null) !== null ? (int)$driveExternalItem->sizeBytes : null;
        if ($providerSizeBytes !== null && $providerSizeBytes > $maxBytes) {
            // refused by the provider's size before a byte is fetched
            throw $this->buildCopyTooLargeRefusal($driveExternalItem, $providerSizeBytes, $maxBytes);
        }
        // the bytes from the provider through the gate (reach, roots); no intake of the connected drive's space and no
        // wait for a scan: the copy's own ingest decides them after this call
        $driveDownload = $this->getContentService()->fetchContentForCopy($driveSpace, $driveReach, $driveExternalItem, $format, $accountId);
        $driveExternalItem = $this->requireItem($driveExternalItemId);
        $content = $driveDownload->content;
        if (strlen($content) > $maxBytes) {
            throw $this->buildCopyTooLargeRefusal($driveExternalItem, strlen($content), $maxBytes);
        }
        $fileFacts = new FileFacts();
        $fileFacts->fileReference = new FileReference(static::ORIGIN_SOURCE_NAME, (string)(int)$driveExternalItem->id);
        $fileFacts->name = $format === DriveExternalRendition::FORMAT_ORIGINAL ? (string)$driveExternalItem->displayName : (string)$driveExternalItem->filesystemName;
        // the type from the bytes (a picture, a PDF …); the provider's type only where the bytes name none
        $fileFacts->contentType = static::measureContentTypeOfCopy($content, $driveDownload->contentType);
        $fileFacts->family = FileFamily::fromContentType($fileFacts->contentType, $fileFacts->name);
        $fileFacts->sizeBytes = strlen($content);
        $fileFacts->sha256 = hash('sha256', $content);
        // who reads the file where it lies is the connection's reach, a closed circle: never PUBLIC, never SHARED
        $fileFacts->audience = FileAudience::INTERNAL;
        $fileFacts->isContentUntrusted = true;
        $fileFacts->containerLabel = $this->buildOriginLabel($driveSpace, $driveReach->agentConnection, $driveExternalItem);
        $driveImportOptions = new DriveImportOptions();
        $driveImportOptions->hasOwnerConsent = $hasOwnerConsent;
        // the copy's typed origin on its version: the connection and its provider as a snapshot (outlives the connection)
        $driveImportOptions->importAgentConnectionId = (int)$driveReach->agentConnection->id;
        $driveImportOptions->importProvider = (string)$driveReach->agentConnection->provider;
        // the provider's malware check stands for ours when its adapter declares one and the copy fits it (the drive
        // service decides it again at the ingest); else our scan runs after the call
        $driveImportOptions->providerMalwareScanMaxBytes = $this->getProviderMalwareScansService()->findProviderMalwareScanMaxBytesOfCopy(
            $driveReach->driveAdapter,
            $providerSizeBytes,
            strlen($content),
            $fileFacts->name,
            $fileFacts->contentType,
            $driveExternalItem->isNativeDocument()
        );
        return $driveImportsService->importFileContentOfOrigin(FileContent::fromFactsAndContent($fileFacts, $content), $targetDriveSpace, $targetFolderPath, $driveImportOptions);
    }

    /** The refusal of a copy larger than the import or the target space takes */
    protected function buildCopyTooLargeRefusal(DriveExternalItem $driveExternalItem, int $sizeBytes, int $maxBytes): BadRequestException
    {
        return new BadRequestException(sprintf('"%s" has %d MB; a copy into the drive takes files up to %d MB.', DriveNode::escapeUnsafeNameCharacters((string)$driveExternalItem->displayName), (int)ceil($sizeBytes / 1048576), intdiv($maxBytes, 1048576)));
    }

    /**
     * The type of a copy's bytes: a raster picture by its magic bytes, else what libmagic reads, else the provider's
     * type (bytes libmagic cannot name). The drive service measures it again at the ingest; this decides the flow
     * rule's family and the metadata strip of a picture.
     */
    public static function measureContentTypeOfCopy(string $content, ?string $providerContentType): ?string
    {
        $rasterMimeType = RasterImageDecoder::detectMimeType($content);
        if ($rasterMimeType !== null) {
            return $rasterMimeType;
        }
        $sniffedContentType = class_exists(finfo::class) ? (new finfo(FILEINFO_MIME_TYPE))->buffer($content) : false;
        $sniffedContentType = is_string($sniffedContentType) ? UntrustedContentHeaders::normalizeContentType($sniffedContentType) : '';
        if ($sniffedContentType !== '' && $sniffedContentType !== UntrustedContentHeaders::OPAQUE_CONTENT_TYPE && $sniffedContentType !== 'text/plain') {
            return $sniffedContentType;
        }
        $providerContentType = UntrustedContentHeaders::normalizeContentType($providerContentType);
        if ($sniffedContentType === 'text/plain' && str_starts_with($providerContentType, 'text/')) {
            return $providerContentType;
        }
        return $sniffedContentType !== '' ? $sniffedContentType : ($providerContentType !== '' ? $providerContentType : null);
    }

    protected function getProviderMalwareScansService(): ExternalDriveProviderMalwareScansService
    {
        /** @var ExternalDriveProviderMalwareScansService $externalDriveProviderMalwareScansService */
        $externalDriveProviderMalwareScansService = DDDService::instance()->getService(ExternalDriveProviderMalwareScansService::class);
        return $externalDriveProviderMalwareScansService;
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
     *
     * An item that is itself a place set to READ is marked on its own row (`isPlaceReadOnly`, no `canEdit` /
     * `canTrash`; {@see ExternalDriveAgentStoreService::findReadOnlyPlaceItemIdsOfSpace()}, ddd-agents 0.38.0); the
     * items of a list read inside such a place are marked by the read ({@see markPlaceReadOnly()}).
     */
    public function buildListItems(DriveSpace $driveSpace, DriveExternalItems $driveExternalItems, string $level, ?string $agentMountName = null): DriveExternalNodeListItems
    {
        $readOnlyPlaceItemIds = static::isLevelEnoughFor($level, AgentConnectionAction::OPERATION_CREATE) && $this->arePersonPlaceLevelsAvailable()
            ? $this->getAgentStoreService()->findReadOnlyPlaceItemIdsOfSpace((int)$driveSpace->id)
            : [];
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
            $isItemPlaceReadOnly = in_array((string)$driveExternalItem->providerItemId, $readOnlyPlaceItemIds, true);
            $driveExternalNodeListItem = $this->buildListItem($driveExternalItem, $parentItemId, $canWrite && !$isItemPlaceReadOnly, $canTrash && !$isItemPlaceReadOnly);
            $driveExternalNodeListItem->isPlaceReadOnly = $isItemPlaceReadOnly;
            // the path is the mirror's own (filesystem names below the root): no query per item
            $driveExternalNodeListItem->agentPath = $agentMountName !== null && $agentMountName !== '' ? static::buildAgentPath($agentMountName, $driveExternalItem) : null;
            $driveExternalNodeListItems->add($driveExternalNodeListItem);
        }
        return $driveExternalNodeListItems;
    }

    /**
     * The items of a list read inside a place set to READ (`$isPlaceReadOnly`: the read lowered the level by the place),
     * marked `isPlaceReadOnly`; their `canEdit` / `canTrash` are false by the lowered level already
     */
    protected static function markPlaceReadOnly(DriveExternalNodeListItems $driveExternalNodeListItems, bool $isPlaceReadOnly): DriveExternalNodeListItems
    {
        if ($isPlaceReadOnly) {
            foreach ($driveExternalNodeListItems->getElements() as $driveExternalNodeListItem) {
                $driveExternalNodeListItem->isPlaceReadOnly = true;
            }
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

    /**
     * The FILES level the account works with: the level of its reach (the release that holds the space's root, or the
     * owner's), lowered by the place a person writes into when `$driveSpace` is named
     * ({@see lowerLevelByPlaceOfPerson()}: READ inside a place set to READ, ddd-agents 0.38.0). Without `$driveSpace`
     * the level of the reach alone.
     *
     * @param DriveExternalItem|null $placeItem the folder or item the person works at (null: the space's root)
     */
    protected function findLevel(AgentConnectionDriveReach $driveReach, int $accountId, ?DriveSpace $driveSpace = null, ?DriveExternalItem $placeItem = null): string
    {
        $level = $this->getAgentConnectionsService()->getEffectiveLevel(
            $driveReach->agentConnection,
            AgentConnectionPermission::CAPABILITY_FILES,
            $accountId,
            $driveReach->agentConnectionReach ?? AgentConnectionReach::ofPerson()
        );
        return $driveSpace !== null ? $this->lowerLevelByPlaceOfPerson($driveReach, $level, $driveSpace, $placeItem) : $level;
    }

    /**
     * The level of the account when it is enough for the operation (the gate checks it again right before the
     * provider call; here a person gets a clear answer before anything is prepared, read or stored). With
     * `$driveSpace` the place counts as well: a write into a place set to READ answers 403
     * `AgentConnectionPlaceReadOnlyException` (`reasonCode` `PLACE_READ_ONLY`, `agentConnectionDriveRootId`), as the
     * gate's own refusal ({@see findReadOnlyPlaceOfPerson()}).
     *
     * @param DriveExternalItem|null $placeItem the item the write changes, or the folder it writes into (null: the space's root)
     * @param DriveExternalItem|null $targetFolderItem the folder a move puts the item into (its place counts too)
     * @throws ForbiddenException
     */
    protected function requireLevelFor(
        AgentConnectionDriveReach $driveReach,
        int $accountId,
        string $operation,
        ?DriveSpace $driveSpace = null,
        ?DriveExternalItem $placeItem = null,
        ?DriveExternalItem $targetFolderItem = null
    ): string {
        $level = $this->findLevel($driveReach, $accountId);
        if (!static::isLevelEnoughFor($level, $operation)) {
            throw new ForbiddenException(sprintf(
                'The connection "%s" allows you files at level %s; this needs %s.',
                $driveReach->agentConnection->getLabel(),
                $level,
                AgentConnectionPermission::levelNeededFor($operation, false)
            ));
        }
        if ($driveSpace !== null) {
            $this->requirePlaceAllowsPersonWrite($driveReach, $driveSpace, $placeItem);
            if ($targetFolderItem !== null) {
                $this->requirePlaceAllowsPersonWrite($driveReach, $driveSpace, $targetFolderItem);
            }
        }
        return $level;
    }

    /**
     * Refuses a person's write at `$placeItem` (null: the space's root) when it lies in a place set to READ: 403
     * `AgentConnectionPlaceReadOnlyException` (`reasonCode` `PLACE_READ_ONLY`), before anything is read, stored or
     * scanned for the write. Nothing with ddd-agents before 0.38.0 ({@see findReadOnlyPlaceOfPerson()}).
     *
     * @throws ForbiddenException
     */
    protected function requirePlaceAllowsPersonWrite(AgentConnectionDriveReach $driveReach, DriveSpace $driveSpace, ?DriveExternalItem $placeItem): void
    {
        $readOnlyPlace = $this->findReadOnlyPlaceOfPerson($driveReach, $driveSpace, $placeItem);
        if ($readOnlyPlace !== null) {
            throw $this->buildPlaceReadOnlyRefusal($driveReach, $readOnlyPlace);
        }
    }

    /**
     * `$level` lowered by the place a person works at: `AgentConnectionPermission::lowerLevel($level,
     * AgentConnectionDriveRoot::personCeilingOfPlaceFilesLevel(<place level>))`, so READ inside a place set to READ
     * (the space's own place, a stricter place inside it, or one above it) and unchanged elsewhere: WRITE_WITH_APPROVAL
     * and SEND_BY_RULE take nothing from a person ({@see findReadOnlyPlaceOfPerson()}). Unchanged with ddd-agents
     * before 0.38.0 and without the column of place levels.
     */
    protected function lowerLevelByPlaceOfPerson(AgentConnectionDriveReach $driveReach, string $level, DriveSpace $driveSpace, ?DriveExternalItem $placeItem): string
    {
        if (!static::isLevelEnoughFor($level, AgentConnectionAction::OPERATION_CREATE)) {
            // nothing a place could take away: no write action is offered anyway
            return $level;
        }
        $readOnlyPlace = $this->findReadOnlyPlaceOfPerson($driveReach, $driveSpace, $placeItem);
        return $readOnlyPlace !== null
            ? AgentConnectionPermission::lowerLevel($level, AgentConnectionDriveRoot::personCeilingOfPlaceFilesLevel($readOnlyPlace->filesLevel))
            : $level;
    }

    /**
     * `$level` lowered by the space's own place only (the roots, no provider read): the level a list of places shows
     * for the space ({@see buildSpaceFacts()}). A stricter place inside the space, or one above its root, shows at the
     * folder lists ({@see lowerLevelByPlaceOfPerson()}); the gate refuses such a write in any case.
     */
    protected function lowerLevelBySpacePlaceOfPerson(string $level, DriveSpace $driveSpace): string
    {
        if (!static::isLevelEnoughFor($level, AgentConnectionAction::OPERATION_CREATE) || !$this->arePersonPlaceLevelsAvailable()) {
            return $level;
        }
        return AgentConnectionPermission::lowerLevel(
            $level,
            AgentConnectionDriveRoot::personCeilingOfPlaceFilesLevel($this->getAgentStoreService()->findPlaceFilesLevelOfSpace((int)$driveSpace->id))
        );
    }

    /**
     * Whether the person's levels of places of ddd-agents 0.38.0 apply here: `personCeilingOfPlaceFilesLevel()`, the
     * place refusal and the place reads exist, and the column of place levels does
     * ({@see ExternalDriveAgentStoreService::arePlaceFilesLevelsAvailable()}). False with an older ddd-agents: the
     * screen and the checks behave as before, without an error.
     */
    public function arePersonPlaceLevelsAvailable(): bool
    {
        return method_exists(AgentConnectionDriveRoot::class, 'personCeilingOfPlaceFilesLevel')
            && class_exists(static::PLACE_READ_ONLY_EXCEPTION_CLASS)
            && method_exists(ExternalDriveAgentStoreService::PLACE_FILES_LEVELS_SERVICE_CLASS, 'findPlaceFilesLevelOfItem')
            && $this->getAgentStoreService()->arePlaceFilesLevelsAvailable();
    }

    /** @var string The refusal of ddd-agents (0.38.0) of a person's write into a place set to READ */
    public const string PLACE_READ_ONLY_EXCEPTION_CLASS = 'DDD\Domain\AI\Exceptions\Connections\AgentConnectionPlaceReadOnlyException';

    /** @var string The gate's text of that refusal in ddd-agents (0.38.0): the same words before the gate is reached */
    public const string PLACE_READ_ONLY_FOR_PERSON_CONSTANT = 'DDD\Domain\AI\Services\Connections\AgentConnectionOperationsService::PLACE_READ_ONLY_FOR_PERSON';

    /**
     * The place set to READ a person's write at `$placeItem` (null: the space's root) would touch, else null:
     * 1. the space's own place ({@see ExternalDriveAgentStoreService::findPlaceFilesLevelOfSpace()}, the roots only);
     * 2. while the connection has another place set to READ ({@see ExternalDriveAgentStoreService::findReadOnlyPlaceItemIdsOfSpace()}):
     *    such a place on the path of the item — the item, the folders above it in the mirror up to the space's root, and
     *    the folders above that root at the provider ({@see findAncestorIdsOfRoot()}, cached) — read then as the gate
     *    reads it (`AgentConnectionDrivePlaceLevelsService::findPlaceFilesLevelOfItem()`: the strictest place, its row
     *    and name). No place set to READ on the path: no provider read at all.
     * Null without person place levels ({@see arePersonPlaceLevelsAvailable()}): ddd-agents before 0.38.0 or without the
     * column of place levels.
     *
     * @return \DDD\Domain\AI\Entities\Connections\AgentConnectionDrivePlaceLevel|null
     */
    protected function findReadOnlyPlaceOfPerson(AgentConnectionDriveReach $driveReach, DriveSpace $driveSpace, ?DriveExternalItem $placeItem): ?object
    {
        if (!$this->arePersonPlaceLevelsAvailable()) {
            return null;
        }
        $externalDriveAgentStoreService = $this->getAgentStoreService();
        $driveSpaceId = (int)$driveSpace->id;
        $rootItemId = trim((string)($this->getSpacesService()->findBindingOfSpace($driveSpaceId)?->externalRootItemId ?? ''));
        $spacePlaceLevel = $externalDriveAgentStoreService->findPlaceFilesLevelOfSpace($driveSpaceId);
        if ($spacePlaceLevel !== null && AgentConnectionDriveRoot::personCeilingOfPlaceFilesLevel($spacePlaceLevel) === AgentConnectionPermission::LEVEL_READ) {
            return $this->buildPlaceLevelOfRoot($driveReach->agentConnection, $rootItemId, (string)$driveSpace->title);
        }
        $readOnlyPlaceItemIds = array_values(array_diff($externalDriveAgentStoreService->findReadOnlyPlaceItemIdsOfSpace($driveSpaceId), [$rootItemId]));
        if ($readOnlyPlaceItemIds === [] || $rootItemId === '') {
            return null;
        }
        $pathItemIds = [...$this->findMirrorPathIdsOfItem($driveSpace, $placeItem, $rootItemId), ...$this->findAncestorIdsOfRoot($driveReach, $driveSpaceId, $rootItemId)];
        $matchedPlaceItemIds = array_values(array_intersect($pathItemIds, $readOnlyPlaceItemIds));
        if ($matchedPlaceItemIds === []) {
            return null;
        }
        $providerItemId = trim((string)($placeItem->providerItemId ?? '')) !== '' ? (string)$placeItem->providerItemId : $rootItemId;
        try {
            $drivePlaceLevel = $this->getPlaceLevelsService()->findPlaceFilesLevelOfItem($driveReach->agentConnection, $driveReach->driveAdapter, $providerItemId);
        } catch (AgentConnectionRefusedException) {
            // the provider does not answer for the item now: the place set to READ on its path decides
            $drivePlaceLevel = null;
        }
        if ($drivePlaceLevel !== null) {
            return $drivePlaceLevel->isReadOnly() ? $drivePlaceLevel : null;
        }
        return $this->buildPlaceLevelOfRoot($driveReach->agentConnection, $matchedPlaceItemIds[0], (string)($placeItem->displayName ?? $driveSpace->title));
    }

    /**
     * The provider ids of the item and the folders above it as the mirror knows them, up to the space's root (included)
     *
     * @return string[]
     */
    protected function findMirrorPathIdsOfItem(DriveSpace $driveSpace, ?DriveExternalItem $placeItem, string $rootItemId): array
    {
        if ($placeItem === null) {
            return [$rootItemId];
        }
        $contentService = $this->getContentService();
        $pathItemIds = [(string)$placeItem->providerItemId];
        $currentItem = $placeItem;
        for ($depth = 0; $depth < static::MAX_PATH_DEPTH && ($currentItem->parentProviderItemId ?? null) !== null; $depth++) {
            $parentProviderItemId = (string)$currentItem->parentProviderItemId;
            if (in_array($parentProviderItemId, $pathItemIds, true)) {
                break;
            }
            $pathItemIds[] = $parentProviderItemId;
            $parentItem = $contentService->findItemByProviderId($driveSpace, $parentProviderItemId);
            if ($parentItem === null) {
                break;
            }
            $currentItem = $parentItem;
        }
        return in_array($rootItemId, $pathItemIds, true) ? $pathItemIds : [...$pathItemIds, $rootItemId];
    }

    /** @var string Cache key prefix of the folders above a space's root at the provider ({@see findAncestorIdsOfRoot()}) */
    public const string ROOT_ANCESTORS_CACHE_KEY_PREFIX = 'clouddrive_external_root_ancestors_';

    /**
     * The provider ids of the folders above the space's root (nearest first; the root itself left out), read at the
     * provider once and kept {@see ROOT_PATH_CACHE_SECONDS}: a place above the root counts for every folder of the space.
     * A refused read answers none (the gate decides at the write).
     *
     * @return string[]
     */
    protected function findAncestorIdsOfRoot(AgentConnectionDriveReach $driveReach, int $driveSpaceId, string $rootItemId): array
    {
        $cachedAncestorIds = $this->findCachedRootAncestorIds($driveSpaceId, $rootItemId);
        if ($cachedAncestorIds !== null) {
            return $cachedAncestorIds;
        }
        try {
            $ancestorIds = array_values(array_diff($this->getDriveScopeService()->findItemAndAncestorIds($driveReach->driveAdapter, $rootItemId), [$rootItemId]));
        } catch (AgentConnectionRefusedException) {
            return [];
        }
        $this->storeCachedRootAncestorIds($driveSpaceId, $rootItemId, $ancestorIds);
        return $ancestorIds;
    }

    /** @return string[]|null the cached folders above a root ({@see findAncestorIdsOfRoot()}); null when none are cached */
    protected function findCachedRootAncestorIds(int $driveSpaceId, string $rootItemId): ?array
    {
        $cachedAncestorIds = Cache::instance()->get($this->buildRootCacheKey(static::ROOT_ANCESTORS_CACHE_KEY_PREFIX, $driveSpaceId, $rootItemId));
        return is_array($cachedAncestorIds) ? array_values(array_filter($cachedAncestorIds, 'is_string')) : null;
    }

    /** @param string[] $ancestorIds */
    protected function storeCachedRootAncestorIds(int $driveSpaceId, string $rootItemId, array $ancestorIds): void
    {
        Cache::instance()->set($this->buildRootCacheKey(static::ROOT_ANCESTORS_CACHE_KEY_PREFIX, $driveSpaceId, $rootItemId), $ancestorIds, static::ROOT_PATH_CACHE_SECONDS);
    }

    /**
     * The place set to READ of a root by its provider id: its row (id and name) when it is a root of the connection,
     * else (a rule root) the name the person sees
     *
     * @return \DDD\Domain\AI\Entities\Connections\AgentConnectionDrivePlaceLevel
     */
    protected function buildPlaceLevelOfRoot(AgentConnection $agentConnection, string $rootItemId, string $fallbackPlaceName): object
    {
        $placeLevelClass = 'DDD\Domain\AI\Entities\Connections\AgentConnectionDrivePlaceLevel';
        $agentConnectionDriveRoot = $rootItemId !== '' ? $this->findDriveRoot($agentConnection, $rootItemId) : null;
        if ($agentConnectionDriveRoot !== null) {
            return $placeLevelClass::of($agentConnectionDriveRoot, AgentConnectionPermission::LEVEL_READ);
        }
        $drivePlaceLevel = new $placeLevelClass();
        $drivePlaceLevel->placeName = $fallbackPlaceName;
        $drivePlaceLevel->filesLevel = AgentConnectionPermission::LEVEL_READ;
        return $drivePlaceLevel;
    }

    /**
     * The 403 of a person's write into a place set to READ, as the gate of ddd-agents answers it: its text, `reasonCode`
     * `PLACE_READ_ONLY` and the root that is the place
     *
     * @param \DDD\Domain\AI\Entities\Connections\AgentConnectionDrivePlaceLevel $readOnlyPlace
     */
    protected function buildPlaceReadOnlyRefusal(AgentConnectionDriveReach $driveReach, object $readOnlyPlace): ForbiddenException
    {
        $exceptionClass = static::PLACE_READ_ONLY_EXCEPTION_CLASS;
        $message = DriveNode::escapeUnsafeNameCharacters(sprintf(constant(static::PLACE_READ_ONLY_FOR_PERSON_CONSTANT), $readOnlyPlace->placeName, $driveReach->agentConnection->getLabel()));
        /** @var ForbiddenException $placeReadOnlyException */
        $placeReadOnlyException = new $exceptionClass($message);
        $placeReadOnlyException->agentConnectionDriveRootId = $readOnlyPlace->agentConnectionDriveRootId > 0 ? $readOnlyPlace->agentConnectionDriveRootId : null;
        return $placeReadOnlyException;
    }

    /**
     * @throws ForbiddenException
     */
    /**
     * The provider lets the connected account change the item (its `canEdit`), else the refusal
     * `ACCESS_DENIED_AT_PROVIDER` (403) with the connection, the space and the item.
     *
     * @throws DriveExternalAccessDeniedAtProviderException
     */
    protected function requireProviderAllowsEdit(DriveExternalItem $driveExternalItem): void
    {
        if ($driveExternalItem->canEdit ?? false) {
            return;
        }
        $refusal = DriveExternalAccessDeniedAtProviderException::forReason(
            DriveExternalAccessDeniedAtProviderException::REASON_ACCESS_DENIED_AT_PROVIDER,
            sprintf('The drive does not let this connection change "%s".', DriveNode::escapeUnsafeNameCharacters((string)$driveExternalItem->displayName)),
            null,
            isset($driveExternalItem->driveSpaceId) ? (int)$driveExternalItem->driveSpaceId : null,
            isset($driveExternalItem->id) ? (int)$driveExternalItem->id : null
        );
        if ($refusal->driveSpaceId !== null) {
            $driveExternalSpace = $this->getSpacesService()->findBindingOfSpace($refusal->driveSpaceId);
            $refusal->agentConnectionId = $driveExternalSpace !== null ? (int)$driveExternalSpace->agentConnectionId : null;
        }
        throw $refusal;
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
            throw DriveExternalNotFoundAtProviderException::forReason(DriveExternalNotFoundAtProviderException::REASON_FOLDER_NOT_FOUND_AT_PROVIDER, 'Folder not found in this drive.', null, (int)$driveSpace->id, $folderItemId);
        }
        if (!$folderItem->isFolder()) {
            throw new BadRequestException(sprintf('"%s" is no folder.', DriveNode::escapeUnsafeNameCharacters((string)$folderItem->displayName)));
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
        if (ExternalDriveContentService::hasCurrentRootFacts($rootItem)) {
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
     * The trimmed name for a write into a connected drive: refused when empty, `.`, `..`, with a slash or longer than
     * 255 characters ({@see DriveNode::findInvalidNameReason()}), and, as a NEW name, by the drive service's character
     * rule ({@see requireNameWithoutUnsafeCharacters()}): a control, text-direction or invisible character never
     * reaches the provider. `$storedName`: the name the item or file holds now; a name equal to it is no new name
     * (a stored name keeps working, as in the drive service).
     *
     * @throws BadRequestException
     * @throws DriveUnsafeNodeNameException
     */
    public static function requireValidName(string $name, ?string $storedName = null): string
    {
        $name = trim($name);
        $invalidNameReason = DriveNode::findInvalidNameReason($name);
        if ($invalidNameReason !== null) {
            throw new BadRequestException($invalidNameReason);
        }
        if ($storedName === null || $name !== $storedName) {
            static::requireNameWithoutUnsafeCharacters($name);
        }
        return $name;
    }

    /**
     * The character rule of every name created in a connected drive (a new folder, a rename, an upload, a copy's
     * name, the agent's copies): 400 `NAME_UNSAFE_CHARACTERS` ({@see DriveUnsafeNodeNameException}) for a control,
     * text-direction or invisible character, the same rule and code as the drive service's for our own spaces.
     *
     * @throws DriveUnsafeNodeNameException
     */
    public static function requireNameWithoutUnsafeCharacters(string $name): void
    {
        $unsafeNodeNameException = DriveUnsafeNodeNameException::findForNewName($name);
        if ($unsafeNodeNameException !== null) {
            throw $unsafeNodeNameException;
        }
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

    protected function getAgentStoreService(): ExternalDriveAgentStoreService
    {
        /** @var ExternalDriveAgentStoreService $externalDriveAgentStoreService */
        $externalDriveAgentStoreService = DDDService::instance()->getService(ExternalDriveAgentStoreService::class);
        return $externalDriveAgentStoreService;
    }

    /**
     * The place levels of ddd-agents ({@see ExternalDriveAgentStoreService::PLACE_FILES_LEVELS_SERVICE_CLASS}); asked
     * only after {@see arePersonPlaceLevelsAvailable()}
     *
     * @return \DDD\Domain\AI\Services\Connections\AgentConnectionDrivePlaceLevelsService
     */
    protected function getPlaceLevelsService(): object
    {
        return DDDService::instance()->getService(ExternalDriveAgentStoreService::PLACE_FILES_LEVELS_SERVICE_CLASS);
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

    /** The mount names are keyed by account ids of the scope database: forgotten on a scope switch */
    public function resetStateForScopeChange(): void
    {
        $this->agentMountNamesByAccountId = [];
    }

    /** The mount names of the previous job: forgotten before a new worker job */
    public function resetWorkerStateForNewJob(): void
    {
        $this->agentMountNamesByAccountId = [];
    }
}
