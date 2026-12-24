<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\AI\External;

use DDD\Domain\AI\Entities\Connections\AgentConnection;
use DDD\Domain\AI\Services\Connections\AgentConnectionReach;
use DDD\Domain\AI\Services\Connections\AgentConnectionsService;
use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Drives\AgentDriveFile;
use DDD\Domain\AI\Entities\Drives\AgentDriveFileContent;
use DDD\Domain\AI\Entities\Drives\AgentDriveFiles;
use DDD\Domain\AI\Entities\Drives\AgentDriveListing;
use DDD\Domain\AI\Entities\Drives\AgentDriveMount;
use DDD\Domain\AI\Entities\Drives\AgentDriveMounts;
use DDD\Domain\AI\Entities\Drives\AgentDrivePath;
use DDD\Domain\AI\Entities\Connections\Adapters\AgentConnectionDriveItem;
use DDD\Domain\AI\Entities\Connections\Adapters\AgentConnectionDriveItems;
use DDD\Domain\AI\Entities\Connections\AgentConnectionProviderCall;
use DDD\Domain\AI\Entities\Connections\AgentConnectionAction;
use DDD\Domain\AI\Entities\Connections\Adapters\AgentConnectionSendResult;
use DDD\Domain\AI\Services\Connections\AgentConnectionDriveScopeService;
use DDD\Domain\AI\Services\Connections\AgentConnectionOperationsService;
use DDD\Domain\AI\Exceptions\Connections\AgentConnectionRefusedException;
use DDD\Domain\AI\Libs\Connections\AgentConnectionDriveSearchFilters;
use DDD\Domain\AI\Entities\Drives\AgentDriveFindResult;
use DDD\Domain\AI\Entities\Drives\AgentDriveFindResults;
use DDD\Domain\AI\Entities\Connections\Adapters\AgentConnectionDriveRootSearches;
use DDD\Domain\AI\Entities\Drives\AgentDriveFindRequest;
use DDD\Domain\AI\Services\Drives\AgentDriveReferenceResolver;
use DDD\Domain\AI\Libs\Connections\AgentConnectionDriveReach;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalItem;
use DDD\Domain\CloudDrive\Entities\AI\Search\ExternalDriveFindPlan;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveFileFamily;
use DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveFileFinderService;
use DDD\Domain\CloudDrive\Entities\AI\Conversations\Widgets\DriveFolderConversationWidget;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNameQuery;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Exceptions\DriveUnsafeNodeNameException;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveStoreService;
use DDD\Infrastructure\Services\AuthService;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\ForbiddenException;
use DDD\Infrastructure\Exceptions\NotFoundException;
use DDD\Domain\AI\Services\Drives\AgentDriveStoresService;
use DDD\Domain\CloudDrive\Entities\AI\Transfers\DriveExternalCopyPart;
use DDD\Domain\CloudDrive\Entities\AI\Transfers\DriveExternalCopyParts;
use DDD\Domain\CloudDrive\Entities\AI\Transfers\DriveExternalTargetFolder;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;
use DDD\Domain\AI\Entities\Drives\AgentConnectionItemReference;
use DDD\Domain\AI\Services\Drives\AgentConnectionItemReferenceResolver;
use DDD\Domain\AI\Entities\Drives\AgentConnectionItemReferences;
use DDD\Domain\AI\Services\Drives\AgentConnectionProviderItemResolver;
use DDD\Domain\AI\Entities\Drives\AgentDriveSaveResult;
use DDD\Domain\AI\Entities\Drives\AgentFileTransferPlan;
use DDD\Domain\AI\Services\Connections\AgentConnectionOperation;
use DDD\Domain\AI\Entities\Connections\AgentConnectionPermission;
use DDD\Domain\AI\Entities\Connections\AgentConnectionStepArguments;
use DDD\Domain\AI\Services\Connections\AgentConnectionDriveStepsService;
use DDD\Domain\AI\Entities\Connections\AgentConnectionDriveRoot;
use DDD\Domain\AI\Entities\Connections\AgentConnectionDriveRoots;
use DDD\Domain\AI\Services\Connections\AgentConnectionDriveReleasesService;
use DDD\Domain\AI\Services\Connections\AgentConnectionDriveRootRulesService;
use DDD\Domain\CloudDrive\Entities\Imports\DriveImportResult;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalRendition;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceClient;
use Throwable;

/**
 * The EXTERNAL spaces inside the agent's drive mounts: one mount per space the acting account reaches through its
 * drive connections, read-only or writable by the FILES level of its place ({@see buildMountModeOfFilesLevel()}) ({@see ExternalDriveSpacesService::findReachableSpacesOfAccount()}). Every list and read checks
 * the reach again (connection usable, access of the account, FILES level, the space's root inside the roots of that
 * reach) and goes to the provider through {@see ExternalDriveContentService} (the gate, the roots walk, the intake).
 * Mount keys are `external/<space id>`, references `external/<mirror item id>`.
 */
class ExternalDriveAgentStoreService extends Service implements AgentDriveReferenceResolver, AgentConnectionItemReferenceResolver, AgentConnectionProviderItemResolver
{
    public const string SPACE_KEY_PREFIX = 'external/';

    public static function isExternalMount(?AgentDriveMount $agentDriveMount): bool
    {
        return $agentDriveMount !== null && str_starts_with($agentDriveMount->spaceKey, static::SPACE_KEY_PREFIX);
    }

    /**
     * The effective FILES level of the call's account for an EXTERNAL mount (AgentConnectionPermission::LEVEL_*); null
     * for another mount, without an account, or when the call does not reach the space
     */
    public function findFilesLevelOfMount(AgentToolCallProvenance $callProvenance, AgentDriveMount $agentDriveMount): ?string
    {
        $accountId = $this->findActingAccountId($callProvenance);
        if ($accountId === null || !static::isExternalMount($agentDriveMount)) {
            return null;
        }
        $driveSpaceId = substr($agentDriveMount->spaceKey, strlen(static::SPACE_KEY_PREFIX));
        if (preg_match('/^[1-9][0-9]{0,17}$/', $driveSpaceId) !== 1) {
            return null;
        }
        return $this->findEffectiveFilesLevelOfSpace((int)$driveSpaceId, $accountId, AgentConnectionReach::ofCall($callProvenance));
    }

    /** @var string The service of ddd-agents (0.36.0) that keeps a FILES level per place of a connected drive */
    public const string PLACE_FILES_LEVELS_SERVICE_CLASS = 'DDD\Domain\AI\Services\Connections\AgentConnectionDrivePlaceLevelsService';

    /**
     * @var array<string, int> How strict a place's level is (lowest wins), as ddd-agents ranks it for a write that
     *     touches several places: read only, then with consent, then without consent
     */
    public const array PLACE_STRICTNESS_BY_LEVEL = [
        AgentConnectionPermission::LEVEL_READ => 0,
        AgentConnectionPermission::LEVEL_WRITE_WITH_APPROVAL => 1,
        AgentConnectionPermission::LEVEL_SEND_BY_RULE => 3,
    ];

    /**
     * Whether ddd-agents keeps a FILES level per place of a connected drive here (ddd-agents 0.36.0 with its column
     * `filesLevel` on the drive roots). Only then is a mount of a connected drive writable; before (an older ddd-agents,
     * the column missing, the probe failing) every such mount stays read-only, as before.
     */
    public function arePlaceFilesLevelsAvailable(): bool
    {
        if (!class_exists(static::PLACE_FILES_LEVELS_SERVICE_CLASS)) {
            return false;
        }
        try {
            $agentConnectionDrivePlaceLevelsService = DDDService::instance()->getService(static::PLACE_FILES_LEVELS_SERVICE_CLASS);
            return is_object($agentConnectionDrivePlaceLevelsService)
                && method_exists($agentConnectionDrivePlaceLevelsService, 'arePlaceFilesLevelsAvailable')
                && $agentConnectionDrivePlaceLevelsService->arePlaceFilesLevelsAvailable() === true;
        } catch (Throwable $throwable) {
            DDDService::instance()->getLogger()->warning('[CloudDrive] the place levels of connected drives could not be probed', ['reason' => $throwable->getMessage()]);
            return false;
        }
    }

    /**
     * The FILES level the agent works with in an EXTERNAL space: the call's level of the connection (access, release,
     * application ceiling; {@see ExternalDriveSpacesService::findFilesLevelOfSpace()}) lowered to the level of the place
     * (the drive root) the space shows ({@see findPlaceFilesLevelOfSpace()}). Null when the call does not reach the space.
     * Without place levels ({@see arePlaceFilesLevelsAvailable()}) the connection's level alone.
     */
    public function findEffectiveFilesLevelOfSpace(int $driveSpaceId, int $accountId, AgentConnectionReach $agentConnectionReach): ?string
    {
        $filesLevel = $this->getSpacesService()->findFilesLevelOfSpace($driveSpaceId, $accountId, $agentConnectionReach);
        if ($filesLevel === null || !$this->arePlaceFilesLevelsAvailable()) {
            return $filesLevel;
        }
        return AgentConnectionPermission::lowerLevel($filesLevel, AgentConnectionDriveRoot::ceilingOfPlaceFilesLevel($this->findPlaceFilesLevelOfSpace($driveSpaceId)));
    }

    /**
     * The level of its own of the place an EXTERNAL space shows (`AgentConnectionDriveRoot::$filesLevel` of ddd-agents
     * 0.36.0): of the connection's active roots that stand for the space's root (the root's item, or a rule root whose
     * items include it), the strictest ({@see PLACE_STRICTNESS_BY_LEVEL}; a stored value no level knows counts as READ).
     * Null when no such root carries a level (the place is as its connection), and before place levels exist. Only
     * what the roots say: the provider is asked only for a rule root while some root carries a level.
     */
    public function findPlaceFilesLevelOfSpace(int $driveSpaceId): ?string
    {
        if (!$this->arePlaceFilesLevelsAvailable()) {
            return null;
        }
        $spacesService = $this->getSpacesService();
        $driveExternalSpace = $spacesService->findBindingOfSpace($driveSpaceId);
        $rootItemId = trim((string)($driveExternalSpace?->externalRootItemId ?? ''));
        if ($driveExternalSpace === null || $rootItemId === '') {
            return null;
        }
        $agentConnection = $this->getAgentConnectionsService()->findIgnoringRights((int)$driveExternalSpace->agentConnectionId);
        if (!$agentConnection instanceof AgentConnection) {
            return null;
        }
        return static::findStrictestPlaceFilesLevel($this->findRootsOfConnection($agentConnection), $rootItemId, fn (AgentConnectionDriveRoot $ruleRoot): array => $this->resolveRuleRootItemIds($agentConnection, $ruleRoot));
    }

    /**
     * The strictest level of its own of the active roots that stand for `$rootItemId` (a rule root through
     * `$resolveRuleRootItemIds`, called only while some root carries a level); null when none carries one
     *
     * @param callable(AgentConnectionDriveRoot): string[] $resolveRuleRootItemIds
     */
    public static function findStrictestPlaceFilesLevel(AgentConnectionDriveRoots $agentConnectionDriveRoots, string $rootItemId, callable $resolveRuleRootItemIds): ?string
    {
        $activeRoots = [];
        $anyRootHasLevel = false;
        foreach ($agentConnectionDriveRoots->getElements() as $agentConnectionDriveRoot) {
            if ($agentConnectionDriveRoot->isActive()) {
                $activeRoots[] = $agentConnectionDriveRoot;
                $anyRootHasLevel = $anyRootHasLevel || ($agentConnectionDriveRoot->filesLevel ?? null) !== null;
            }
        }
        if (!$anyRootHasLevel) {
            return null;
        }
        $strictestLevel = null;
        $strictestRank = PHP_INT_MAX;
        foreach ($activeRoots as $agentConnectionDriveRoot) {
            $placeLevel = $agentConnectionDriveRoot->filesLevel ?? null;
            if ($placeLevel === null) {
                continue;
            }
            $rootItemIds = AgentConnectionDriveRootRulesService::isRuleRoot($agentConnectionDriveRoot)
                ? $resolveRuleRootItemIds($agentConnectionDriveRoot)
                : [trim((string)($agentConnectionDriveRoot->itemId ?? ''))];
            if (!in_array($rootItemId, $rootItemIds, true)) {
                continue;
            }
            $strictness = static::PLACE_STRICTNESS_BY_LEVEL[$placeLevel] ?? 0;
            if ($strictness < $strictestRank) {
                $strictestRank = $strictness;
                $strictestLevel = isset(static::PLACE_STRICTNESS_BY_LEVEL[$placeLevel]) ? $placeLevel : AgentConnectionPermission::LEVEL_READ;
            }
        }
        return $strictestLevel;
    }

    /**
     * The provider ids of the places of the connection behind an EXTERNAL space that keep a PERSON from writing: its
     * active roots set to READ (a stored value no level knows counts as READ), a rule root through what it stands for
     * now. Empty when no root carries such a level, before place levels exist, and for a space without binding. Only
     * the roots are read (a rule root through the rules service's cache); nothing at the provider beyond that. The
     * person's screen uses it to mark a folder that is such a place, and to decide whether a folder may lie inside
     * one ({@see ExternalDriveAdminService::findReadOnlyPlaceOfPerson()}).
     *
     * @return string[]
     */
    public function findReadOnlyPlaceItemIdsOfSpace(int $driveSpaceId): array
    {
        if (!$this->arePlaceFilesLevelsAvailable()) {
            return [];
        }
        $driveExternalSpace = $this->getSpacesService()->findBindingOfSpace($driveSpaceId);
        if ($driveExternalSpace === null) {
            return [];
        }
        $agentConnection = $this->getAgentConnectionsService()->findIgnoringRights((int)$driveExternalSpace->agentConnectionId);
        if (!$agentConnection instanceof AgentConnection) {
            return [];
        }
        return static::findReadOnlyPlaceItemIds($this->findRootsOfConnection($agentConnection), fn (AgentConnectionDriveRoot $ruleRoot): array => $this->resolveRuleRootItemIds($agentConnection, $ruleRoot));
    }

    /**
     * The provider ids of the active roots set to READ (a value no level knows counts as READ; a rule root through
     * `$resolveRuleRootItemIds`, called only for such a root)
     *
     * @param callable(AgentConnectionDriveRoot): string[] $resolveRuleRootItemIds
     * @return string[]
     */
    public static function findReadOnlyPlaceItemIds(AgentConnectionDriveRoots $agentConnectionDriveRoots, callable $resolveRuleRootItemIds): array
    {
        $readOnlyItemIds = [];
        foreach ($agentConnectionDriveRoots->getElements() as $agentConnectionDriveRoot) {
            $placeLevel = $agentConnectionDriveRoot->filesLevel ?? null;
            if (!$agentConnectionDriveRoot->isActive() || $placeLevel === null) {
                continue;
            }
            $isReadOnly = $placeLevel === AgentConnectionPermission::LEVEL_READ || !isset(static::PLACE_STRICTNESS_BY_LEVEL[$placeLevel]);
            if (!$isReadOnly) {
                continue;
            }
            $rootItemIds = AgentConnectionDriveRootRulesService::isRuleRoot($agentConnectionDriveRoot)
                ? $resolveRuleRootItemIds($agentConnectionDriveRoot)
                : [trim((string)($agentConnectionDriveRoot->itemId ?? ''))];
            foreach ($rootItemIds as $rootItemId) {
                if ($rootItemId !== '' && !in_array($rootItemId, $readOnlyItemIds, true)) {
                    $readOnlyItemIds[] = $rootItemId;
                }
            }
        }
        return $readOnlyItemIds;
    }

    /**
     * The mount mode of an EXTERNAL space at a FILES level: below WRITE_WITH_APPROVAL (or none) read-only; SEND_BY_RULE
     * read and write (the outward step still asks where the connection's rules or an untrusted read say so); every
     * level between write with consent. The consent itself is asked by the outward step
     * ({@see AgentConnectionOperationsService::runOutwardStep()}), never by the mount.
     */
    public static function buildMountModeOfFilesLevel(?string $filesLevel): string
    {
        return match (true) {
            $filesLevel === null || AgentConnectionPermission::rankOfLevel($filesLevel) < AgentConnectionPermission::rankOfLevel(AgentConnectionPermission::LEVEL_WRITE_WITH_APPROVAL) => AgentDriveMount::MODE_READ_ONLY,
            $filesLevel === AgentConnectionPermission::LEVEL_SEND_BY_RULE => AgentDriveMount::MODE_READ_WRITE,
            default => AgentDriveMount::MODE_WRITE_WITH_CONSENT,
        };
    }

    /** The roots of a connection (override point of a test) */
    protected function findRootsOfConnection(AgentConnection $agentConnection): AgentConnectionDriveRoots
    {
        /** @var AgentConnectionDriveReleasesService $agentConnectionDriveReleasesService */
        $agentConnectionDriveReleasesService = DDDService::instance()->getService(AgentConnectionDriveReleasesService::class);
        return $agentConnectionDriveReleasesService->findRootsOfConnection($agentConnection);
    }

    /**
     * The provider ids a rule root stands for now (cached by the rules service; a provider failure resolves to nothing)
     *
     * @return string[]
     */
    protected function resolveRuleRootItemIds(AgentConnection $agentConnection, AgentConnectionDriveRoot $agentConnectionDriveRoot): array
    {
        try {
            /** @var AgentConnectionDriveRootRulesService $agentConnectionDriveRootRulesService */
            $agentConnectionDriveRootRulesService = DDDService::instance()->getService(AgentConnectionDriveRootRulesService::class);
            return $agentConnectionDriveRootRulesService->resolveRuleItemIds($agentConnection, [(string)$agentConnectionDriveRoot->rootKind]);
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * A connected drive is never opened by name: its mounts are the ones {@see buildMountsOfCall()} gives for the
     * acting account's connections, checked per call. Always null.
     */
    public function findNamedMountOfCall(AgentToolCallProvenance $callProvenance, string $mountName): ?AgentDriveMount
    {
        return null;
    }

    /** One mount per reachable EXTERNAL space of the acting account (its mode by the place's level); none without an account */
    public function buildMountsOfCall(AgentToolCallProvenance $callProvenance): AgentDriveMounts
    {
        $agentDriveMounts = new AgentDriveMounts();
        $accountId = $this->findActingAccountId($callProvenance);
        if ($accountId === null) {
            return $agentDriveMounts;
        }
        // an eval case with a scratch drive never reaches a real provider: only FAKE connections mount there
        $onlyProvider = $callProvenance->workspaceKey !== null ? AgentConnection::PROVIDER_FAKE : null;
        $externalDriveSpacesService = $this->getSpacesService();
        $driveSpaces = $externalDriveSpacesService->findReachableSpacesOfAccount($accountId, AgentConnectionReach::ofCall($callProvenance), $onlyProvider)->getElements();
        $titlesBySpaceId = [];
        $numberedNamesBySpaceId = [];
        foreach ($driveSpaces as $driveSpace) {
            $titlesBySpaceId[(int)$driveSpace->id] = (string)$driveSpace->title;
            $numberedNamesBySpaceId[(int)$driveSpace->id] = $externalDriveSpacesService->buildMountName($driveSpace);
        }
        $mountNamesBySpaceId = static::buildReadableMountNames($titlesBySpaceId, $numberedNamesBySpaceId);
        // the provider and the connection of each mount (ddd-agents 2.25.2+: `sources: ["google"]`, the state line)
        $connectionsById = [];
        if (property_exists(AgentDriveMount::class, 'connectionTitle')) {
            foreach ($this->getAgentConnectionsService()->findUsableConnectionsOfAccount($accountId, AgentConnectionReach::ofCall($callProvenance))->getElements() as $agentConnection) {
                $connectionsById[(int)$agentConnection->id] = $agentConnection;
            }
        }
        $arePlaceFilesLevelsAvailable = $this->arePlaceFilesLevelsAvailable();
        foreach ($driveSpaces as $driveSpace) {
            $agentDriveMount = new AgentDriveMount();
            $agentDriveMount->storeName = CloudDriveAgentDriveStoreService::STORE_NAME;
            $agentDriveMount->mountName = $mountNamesBySpaceId[(int)$driveSpace->id];
            $agentDriveMount->spaceKey = static::SPACE_KEY_PREFIX . $driveSpace->id;
            if (property_exists($agentDriveMount, 'isConnectedDrive')) {
                // ddd-agents' `findFiles` keeps it out of the source `own` (a connected drive is searched over the provider's API)
                $agentDriveMount->isConnectedDrive = true;
            }
            // the title is the provider's folder name: a control, text-direction or invisible character in it is written
            // as `<U+202E>` wherever the model or a card shows it
            $agentDriveMount->title = DriveNode::escapeUnsafeNameCharacters((string)$driveSpace->title);
            // the mode follows the FILES level of the place (ddd-agents 0.36.0); before place levels: read-only
            $agentDriveMount->mode = $arePlaceFilesLevelsAvailable
                ? static::buildMountModeOfFilesLevel($this->findEffectiveFilesLevelOfSpace((int)$driveSpace->id, $accountId, AgentConnectionReach::ofCall($callProvenance)))
                : AgentDriveMount::MODE_READ_ONLY;
            $agentDriveMount->isOutwardVisible = true;
            if ($agentDriveMount->mode === AgentDriveMount::MODE_READ_WRITE && property_exists($agentDriveMount, 'isOutwardWriteConsentRequired')) {
                // the outward step of the connection asks where it must; the mount adds no consent of its own
                $agentDriveMount->isOutwardWriteConsentRequired = false;
            }
            $agentDriveMount->audienceDescription = static::buildAudienceDescriptionOfMode($agentDriveMount->mode);
            $agentConnectionOfSpace = $connectionsById !== [] ? ($connectionsById[(int)($externalDriveSpacesService->findBindingOfSpace((int)$driveSpace->id)?->agentConnectionId ?? 0)] ?? null) : null;
            if ($agentConnectionOfSpace !== null) {
                // the FAKE provider stands in for Google Drive (evals): it answers to the same aliases
                $agentDriveMount->connectionProvider = strtoupper((string)$agentConnectionOfSpace->provider) === 'FAKE' ? 'GOOGLE' : (string)$agentConnectionOfSpace->provider;
                $agentDriveMount->connectionProviderName = static::buildDriveNameOfProvider((string)$agentConnectionOfSpace->provider);
                $agentDriveMount->connectionTitle = DriveNode::escapeUnsafeNameCharacters($agentConnectionOfSpace->getLabel());
            }
            $agentDriveMounts->add($agentDriveMount);
        }
        $this->addOmissionNotesOfOwnConnections($agentDriveMounts, $accountId, AgentConnectionReach::ofCall($callProvenance), $onlyProvider);
        return $agentDriveMounts;
    }

    /** The name of a provider's drive for people (`GOOGLE` → `Google Drive`; another provider: its name and "drive") */
    public static function buildDriveNameOfProvider(string $provider): string
    {
        return match (strtoupper($provider)) {
            'GOOGLE', 'FAKE' => 'Google Drive',
            default => ucfirst(strtolower($provider)) . ' drive',
        };
    }

    /** The audience line of an EXTERNAL mount by its mode ({@see buildMountModeOfFilesLevel()}) */
    public static function buildAudienceDescriptionOfMode(string $mountMode): string
    {
        return match ($mountMode) {
            AgentDriveMount::MODE_READ_WRITE => 'a connected external drive: read, create, upload, copy into, rename, move and trash here (each write goes through its connection; it asks the owner where the connection says so)',
            AgentDriveMount::MODE_WRITE_WITH_CONSENT => 'a connected external drive: read here; create, upload, copy into, rename, move and trash with the owner\'s consent (each write goes through its connection)',
            default => 'a connected external drive: read here; edit native documents with the document tools of the connection',
        };
    }

    /**
     * Names each own drive connection set "Only for me" that this conversation leaves out, so the agent can say why
     * the drive is missing and what helps (ddd-agents 0.21.6 prints the notes; an older version has no such list)
     */
    protected function addOmissionNotesOfOwnConnections(AgentDriveMounts $agentDriveMounts, int $accountId, AgentConnectionReach $agentConnectionReach, ?string $onlyProvider): void
    {
        if (!property_exists($agentDriveMounts, 'omissionNotes') || $agentConnectionReach->aIConversationId === null) {
            return;
        }
        try {
            $leftOutConnections = $this->getSpacesService()->findOwnConnectionsLeftOutOfConversation($accountId, $agentConnectionReach, $onlyProvider);
            if ($leftOutConnections->count() === 0) {
                return;
            }
            $agentConnectionsService = $this->getAgentConnectionsService();
            $audienceDescription = $agentConnectionsService->isSharedChatThread($agentConnectionReach->aIConversationId)
                ? 'a chat thread others read'
                : $agentConnectionsService->describeConversationAudience($agentConnectionReach->aIConversationId);
            foreach ($leftOutConnections->getElements() as $agentConnection) {
                $agentDriveMounts->addOmissionNote(DriveNode::escapeUnsafeNameCharacters(sprintf(
                    'the connected drive "%s" — its connection is "%s" and this conversation is in %s. If the owner asks for its files, tell them exactly this and what helps: continue in their personal space, or set the connection to "%s" in the connection settings.',
                    (string)($agentConnection->displayName ?? $agentConnection->provider),
                    $agentConnectionsService->getOwnerFacingText('visibility.ownerOnly', 'Only for me'),
                    $audienceDescription,
                    $agentConnectionsService->getOwnerFacingText('visibility.agentSpace', 'For the space')
                )));
            }
        } catch (Throwable $throwable) {
            DDDService::instance()->getLogger()->warning('[CloudDrive] omission notes of own connections failed', ['reason' => $throwable->getMessage()]);
        }
    }

    /** @var string[] Names an external mount never takes (other mounts of the conversation) */
    public const array RESERVED_MOUNT_NAMES = ['library'];

    /**
     * Mount names as the owner says them: the released folder's name (`Sales`, the part after the last ` · ` of the
     * space title), else the whole title (`Team-Mailbox-Sales`) where two spaces share the folder name, else the
     * numbered name ({@see ExternalDriveSpacesService::buildMountName()}). Names compare without case.
     *
     * @param array<int, string> $titlesBySpaceId
     * @param array<int, string> $numberedNamesBySpaceId the unique fallback names by space id
     * @return array<int, string> by space id
     */
    public static function buildReadableMountNames(array $titlesBySpaceId, array $numberedNamesBySpaceId): array
    {
        $candidatesBySpaceId = [];
        foreach ($titlesBySpaceId as $spaceId => $title) {
            $titleParts = explode(' · ', $title);
            $candidatesBySpaceId[$spaceId] = [static::slugMountName((string)end($titleParts)), static::slugMountName($title), $numberedNamesBySpaceId[$spaceId]];
        }
        $mountNamesBySpaceId = [];
        foreach ([0, 1, 2] as $candidateLevel) {
            $counts = [];
            foreach ($candidatesBySpaceId as $spaceId => $candidates) {
                if (!isset($mountNamesBySpaceId[$spaceId])) {
                    $key = strtolower($candidates[$candidateLevel]);
                    $counts[$key] = ($counts[$key] ?? 0) + 1;
                }
            }
            $takenNames = array_map('strtolower', [...array_values($mountNamesBySpaceId), ...static::RESERVED_MOUNT_NAMES]);
            foreach ($candidatesBySpaceId as $spaceId => $candidates) {
                $candidate = $candidates[$candidateLevel];
                $key = strtolower($candidate);
                if (!isset($mountNamesBySpaceId[$spaceId]) && $candidate !== '' && ($counts[$key] === 1 || $candidateLevel === 2) && !in_array($key, $takenNames, true)) {
                    $mountNamesBySpaceId[$spaceId] = $candidate;
                }
            }
        }
        return $mountNamesBySpaceId;
    }

    public static function slugMountName(string $title): string
    {
        $slug = trim((string)preg_replace('/[^\p{L}\p{N}._-]+/u', '-', $title), '-.');
        return mb_substr($slug, 0, 60);
    }

    /** @throws NotFoundException|ForbiddenException|BadRequestException */
    public function listDriveFiles(AgentToolCallProvenance $callProvenance, AgentDrivePath $agentDrivePath, ?string $cursor, int $limit): AgentDriveListing
    {
        $accountId = $this->requireActingAccountId($callProvenance);
        $driveSpace = $this->requireSpaceOfPath($agentDrivePath);
        $driveReach = $this->getSpacesService()->requireReachOfSpace($driveSpace, $accountId, $callProvenance);
        $agentDriveMount = $agentDrivePath->agentDriveMount;
        $contentService = $this->getContentService();
        $driveExternalItem = $this->resolveItem($driveSpace, $driveReach, $agentDrivePath, $accountId);
        $agentDriveListing = new AgentDriveListing();
        $agentDriveListing->agentDriveMount = $agentDriveMount;
        $agentDriveListing->agentDriveFiles = new AgentDriveFiles();
        $agentDriveListing->path = $agentDriveMount->getPathPrefix() . (string)$driveExternalItem->path;
        if (!$driveExternalItem->isFolder()) {
            $agentDriveFile = $this->buildAgentDriveFile($agentDriveMount, $driveExternalItem);
            $agentDriveListing->agentDriveFiles->add($agentDriveFile);
            return $agentDriveListing;
        }
        $children = $contentService->listFolder($driveSpace, $driveReach, (string)$driveExternalItem->path, $accountId);
        $agentDriveListing->totalCount = $children->count();
        $offset = $cursor !== null && ctype_digit($cursor) ? (int)$cursor : 0;
        $position = 0;
        foreach ($children->getElements() as $childItem) {
            if ($position >= $offset && $position < $offset + $limit) {
                $agentDriveFile = $this->buildAgentDriveFile($agentDriveMount, $childItem);
                $agentDriveListing->agentDriveFiles->add($agentDriveFile);
            }
            $position++;
        }
        if ($offset + $limit < $position) {
            $agentDriveListing->nextCursor = (string)($offset + $limit);
        }
        return $agentDriveListing;
    }

    public function findDriveFile(AgentToolCallProvenance $callProvenance, AgentDrivePath $agentDrivePath): ?AgentDriveFile
    {
        $accountId = $this->requireActingAccountId($callProvenance);
        $driveSpace = $this->requireSpaceOfPath($agentDrivePath);
        $driveReach = $this->getSpacesService()->requireReachOfSpace($driveSpace, $accountId, $callProvenance);
        $driveExternalItem = $this->resolveItem($driveSpace, $driveReach, $agentDrivePath, $accountId);
        return $driveExternalItem->parentProviderItemId !== null ? $this->buildAgentDriveFile($agentDrivePath->agentDriveMount, $driveExternalItem) : null;
    }

    /** @throws NotFoundException|ForbiddenException|BadRequestException */
    public function readDriveFileContent(AgentToolCallProvenance $callProvenance, AgentDrivePath $agentDrivePath, int $maxBytes): AgentDriveFileContent
    {
        $accountId = $this->requireActingAccountId($callProvenance);
        $driveSpace = $this->requireSpaceOfPath($agentDrivePath);
        $driveReach = $this->getSpacesService()->requireReachOfSpace($driveSpace, $accountId, $callProvenance);
        $driveExternalItem = $this->resolveItem($driveSpace, $driveReach, $agentDrivePath, $accountId);
        if ($driveExternalItem->isFolder()) {
            throw new NotFoundException(sprintf('%s is a folder; name a file in it (listFiles shows them).', $agentDrivePath->getWorkspacePath()));
        }
        $agentDriveFileContent = $this->getContentService()->readForAgent($driveSpace, $driveReach, $driveExternalItem, $maxBytes, $accountId);
        $agentDriveFileContent->workspacePath = $agentDrivePath->agentDriveMount->getPathPrefix() . (string)$driveExternalItem->path;
        return $agentDriveFileContent;
    }

    /**
     * The `DriveFolder` block of a folder of a connected drive (`showDriveFolder`): the folder under the call's reach,
     * its reference `external/<id>`, the space's title and the card's facts from one listing of the folder
     * ({@see DriveFolderConversationWidget::applyFolderContentsOfExternalItems()}). The canvas reads the folder again
     * under the viewer's reach.
     *
     * @throws NotFoundException|ForbiddenException|BadRequestException
     */
    public function buildFolderWidgetOfPath(AgentToolCallProvenance $callProvenance, AgentDrivePath $folderPath): DriveFolderConversationWidget
    {
        $accountId = $this->requireActingAccountId($callProvenance);
        $driveSpace = $this->requireSpaceOfPath($folderPath);
        $driveReach = $this->getSpacesService()->requireReachOfSpace($driveSpace, $accountId, $callProvenance);
        $folderItem = $this->resolveItem($driveSpace, $driveReach, $folderPath, $accountId);
        if (!$folderItem->isFolder()) {
            throw new BadRequestException('showDriveFolder opens a folder; a file is shown with showFiles.');
        }
        $driveFolderWidget = new DriveFolderConversationWidget();
        $driveFolderWidget->driveSpaceId = (int)$driveSpace->id;
        $driveFolderWidget->externalItemId = (int)$folderItem->id;
        $driveFolderWidget->reference = $folderItem->buildReference();
        $isRoot = $folderItem->parentProviderItemId === null;
        $driveFolderWidget->name = $isRoot ? null : mb_substr(DriveNode::escapeUnsafeNameCharacters((string)$folderItem->displayName), 0, 160);
        $driveFolderWidget->path = '/' . trim((string)$folderItem->path, '/');
        $driveFolderWidget->spaceTitle = mb_substr(DriveNode::escapeUnsafeNameCharacters((string)$driveSpace->title), 0, 160);
        try {
            $driveFolderWidget->applyFolderContentsOfExternalItems($this->getContentService()->listFolder($driveSpace, $driveReach, trim((string)$folderItem->path, '/'), $accountId));
        } catch (NotFoundException|ForbiddenException|BadRequestException $listingRefusal) {
            // the card still opens the folder; its facts are left out
            DDDService::instance()->getLogger()->info('[CloudDrive] the facts of a connected folder card were not read', ['reason' => $listingRefusal->getMessage()]);
        }
        return $driveFolderWidget;
    }

    public function buildAgentDriveFile(AgentDriveMount $agentDriveMount, DriveExternalItem $driveExternalItem): AgentDriveFile
    {
        $agentDriveFile = new AgentDriveFile();
        $agentDriveFile->storeName = CloudDriveAgentDriveStoreService::STORE_NAME;
        $agentDriveFile->reference = $driveExternalItem->buildReference();
        $agentDriveFile->path = $agentDriveMount->getPathPrefix() . (string)$driveExternalItem->path;
        $agentDriveFile->name = (string)$driveExternalItem->filesystemName;
        $agentDriveFile->isFolder = $driveExternalItem->isFolder();
        $agentDriveFile->sizeBytes = $driveExternalItem->isFolder() ? null : $driveExternalItem->sizeBytes;
        $agentDriveFile->contentType = $driveExternalItem->mimeType;
        $agentDriveFile->modifiedAt = $driveExternalItem->modifiedAt;
        $agentDriveFile->versionNumber = $driveExternalItem->surrogateVersion;
        $agentDriveFile->state = match (true) {
            // a Sheet's read view is no text: its figures come from the cells
            $driveExternalItem->kind === AgentConnectionDriveItem::KIND_GOOGLE_SHEET => 'Google Sheet: figures and rows with describeSpreadsheet / readSheetRange (Agent.Connections.Documents), not readDocument',
            $driveExternalItem->isNativeDocument() => 'native document (read view; edit with the document tools)',
            $agentDriveMount->mode === AgentDriveMount::MODE_READ_ONLY => 'external, read-only',
            default => 'external',
        };
        if ((string)$driveExternalItem->webViewLink !== '') {
            $agentDriveFile->setOpenLinkIfSafe($driveExternalItem->webViewLink);
        }
        return $agentDriveFile;
    }

    /**
     * The space of the path's mount (its reach is checked by the caller on every call).
     *
     * @throws NotFoundException|BadRequestException
     */
    protected function requireSpaceOfPath(AgentDrivePath $agentDrivePath): DriveSpace
    {
        $agentDriveMount = $agentDrivePath->agentDriveMount;
        if (!static::isExternalMount($agentDriveMount)) {
            throw new BadRequestException(sprintf('"%s" is no path of an external drive.', $agentDrivePath->argument));
        }
        $driveSpaceId = (int)substr($agentDriveMount->spaceKey, strlen(static::SPACE_KEY_PREFIX));
        // an EXTERNAL space is SYSTEM-only in the drive service; its reach is checked by the caller on every call
        $driveSpace = $this->getExternalDriveBlobsService()->findSpace($driveSpaceId);
        if (!$driveSpace instanceof DriveSpace || !$driveSpace->isExternal()) {
            throw new NotFoundException('This external drive no longer exists.');
        }
        return $driveSpace;
    }

    /** @throws ForbiddenException */
    protected function requireActingAccountId(AgentToolCallProvenance $callProvenance): int
    {
        $accountId = $this->findActingAccountId($callProvenance);
        if ($accountId === null) {
            throw new ForbiddenException('No account for this call.');
        }
        return $accountId;
    }

    /** @var int Known folders handed to the search walk (ends the walk inside at once) */
    public const int MAXIMUM_KNOWN_FOLDERS = 5000;

    /** @var array<string, string> A findFiles kind → the provider's document type of {@see AgentConnectionDriveSearchFilters::TYPES} */
    public const array SEARCH_TYPES_BY_KIND = [
        AgentDriveFindRequest::KIND_FOLDER => 'FOLDER', AgentDriveFindRequest::KIND_PDF => 'PDF',
        AgentDriveFindRequest::KIND_DOCUMENT => 'DOCUMENT', AgentDriveFindRequest::KIND_SPREADSHEET => 'SPREADSHEET',
        AgentDriveFindRequest::KIND_PRESENTATION => 'PRESENTATION', AgentDriveFindRequest::KIND_IMAGE => 'IMAGE',
        AgentDriveFindRequest::KIND_TEXT => 'TEXT', AgentDriveFindRequest::KIND_GOOGLE_DOC => 'GOOGLE_DOC',
        AgentDriveFindRequest::KIND_GOOGLE_SHEET => 'GOOGLE_SHEET', AgentDriveFindRequest::KIND_GOOGLE_SLIDES => 'GOOGLE_SLIDES',
    ];

    /**
     * One page of `findFiles` in an external mount: the provider's search (name and content) inside THIS space's root,
     * under the reach of the call (level, roots, the gate's read), with the hits mirrored with their ancestors so
     * their paths and `external/<id>` references hold. Kinds, the change date and a folder go to the provider as
     * filters; FILE (every non-folder) is applied to the answer.
     *
     * @throws BadRequestException|ForbiddenException|NotFoundException
     */
    public function findFiles(AgentToolCallProvenance $callProvenance, AgentDriveMount $agentDriveMount, AgentDriveFindRequest $agentDriveFindRequest): AgentDriveFindResult
    {
        $externalDriveFindPlan = $this->buildFindPlan($callProvenance, $agentDriveMount, $agentDriveFindRequest);
        $driveReach = $externalDriveFindPlan->driveReach;
        /** @var AgentConnectionOperationsService $operationsService */
        $operationsService = DDDService::instance()->getService(AgentConnectionOperationsService::class);
        /** @var AgentConnectionDriveScopeService $driveScopeService */
        $driveScopeService = DDDService::instance()->getService(AgentConnectionDriveScopeService::class);
        // a search over several places has a deadline (ddd-agents' `findFiles`): the walk over the provider stops there
        // and answers what it found with a continuation
        $searchDeadlineHr = property_exists($agentDriveFindRequest, 'searchDeadlineHr') ? $agentDriveFindRequest->searchDeadlineHr : null;
        $searchDeadlineHrBefore = $searchDeadlineHr !== null && method_exists($driveScopeService, 'setSearchDeadlineHr') ? $driveScopeService->setSearchDeadlineHr($searchDeadlineHr) : null;
        try {
            /** @var AgentConnectionDriveItems $foundItems */
            $foundItems = $operationsService->runRead(
                $this->getContentService()->buildReadOperation($driveReach, $externalDriveFindPlan->accountId, AgentConnectionAction::OPERATION_SEARCH, 'findFiles'),
                AgentConnectionProviderCall::of(
                    $driveScopeService,
                    'searchInsideRoots',
                    $driveReach->driveAdapter,
                    $driveReach->agentConnection,
                    $driveReach->agentConnectionAccess,
                    $externalDriveFindPlan->providerQuery,
                    $agentDriveFindRequest->limit,
                    $agentDriveFindRequest->continuation,
                    $externalDriveFindPlan->rootItemId,
                    $externalDriveFindPlan->knownInsideItemIds,
                    $externalDriveFindPlan->searchFilters
                ),
                'search'
            );
        } finally {
            if ($searchDeadlineHr !== null && method_exists($driveScopeService, 'setSearchDeadlineHr')) {
                $driveScopeService->setSearchDeadlineHr($searchDeadlineHrBefore);
            }
        }
        return $this->buildFindResultOfFoundItems($agentDriveFindRequest, $externalDriveFindPlan, $foundItems);
    }

    /**
     * The plan of one external mount's search before the provider is called: the reach of the call (level, roots, the
     * gate's read), the root, the provider's words and filters (a filter the provider does not take is named as not
     * applied, never sent), what the answer is checked against (`*.ext` words, FILE alone), the folders the mirror
     * knows inside the root.
     *
     * @throws BadRequestException|ForbiddenException|NotFoundException
     */
    public function buildFindPlan(AgentToolCallProvenance $callProvenance, AgentDriveMount $agentDriveMount, AgentDriveFindRequest $agentDriveFindRequest): ExternalDriveFindPlan
    {
        $accountId = $this->requireActingAccountId($callProvenance);
        $agentDrivePath = new AgentDrivePath();
        $agentDrivePath->agentDriveMount = $agentDriveMount;
        $driveSpace = $this->requireSpaceOfPath($agentDrivePath);
        $spacesService = $this->getSpacesService();
        $driveReach = $spacesService->requireReachOfSpace($driveSpace, $accountId, $callProvenance);
        $contentService = $this->getContentService();
        $rootItemId = (string)$spacesService->findRootItemIdOfSpace($driveSpace);
        // `*.json` words name extensions: the provider searches the rest (or the one extension as a word), the exact
        // ending is checked here
        $driveExtensionQuery = DriveNameQuery::extractExtensions($agentDriveFindRequest->query);
        $nameQuery = $driveExtensionQuery->nameQuery;
        $extensions = $driveExtensionQuery->extensions;
        $providerQuery = $nameQuery !== '' ? $nameQuery : (count($extensions) === 1 ? $extensions[0] : '');
        $searchTypes = [];
        $onlyFiles = false;
        foreach ($agentDriveFindRequest->kinds as $kind) {
            if ($kind === AgentDriveFindRequest::KIND_FILE) {
                $onlyFiles = true;
                continue;
            }
            $searchTypes[] = static::SEARCH_TYPES_BY_KIND[$kind];
        }
        if ($onlyFiles && $searchTypes !== []) {
            // FILE beside named types: the named types are files already
            $onlyFiles = false;
        }
        $inFolderId = null;
        if ($agentDriveFindRequest->pathInMount !== '') {
            $folderPath = new AgentDrivePath();
            $folderPath->agentDriveMount = $agentDriveMount;
            if (str_starts_with($agentDriveFindRequest->pathInMount, static::SPACE_KEY_PREFIX)) {
                $folderPath->reference = $agentDriveFindRequest->pathInMount;
            } else {
                $folderPath->pathInMount = $agentDriveFindRequest->pathInMount;
            }
            $folderItem = $this->resolveItem($driveSpace, $driveReach, $folderPath, $accountId);
            if (!$folderItem->isFolder()) {
                throw new BadRequestException(sprintf('"%s" is a file; `in` names a folder.', $agentDriveFindRequest->pathInMount));
            }
            $inFolderId = (string)$folderItem->providerItemId !== $rootItemId ? (string)$folderItem->providerItemId : null;
        }
        // a filter the provider does not take is named as not applied, never sent (the search would be refused)
        $supportedFilters = $driveReach->driveAdapter->getSupportedDriveItemSearchFilters();
        $unappliedFilters = $agentDriveFindRequest->tags !== [] ? ['tags'] : [];
        // who uploaded a file and how it came in are facts of our drive: a provider's drive has neither
        foreach (static::findRequestedOwnDriveOnlyFilters($agentDriveFindRequest) as $ownDriveOnlyFilter) {
            $unappliedFilters[] = $ownDriveOnlyFilter;
        }
        $optionalFilters = [
            AgentConnectionDriveSearchFilters::FILTER_MODIFIED_TO => ['changedUntil', $agentDriveFindRequest->changedUntil?->format('Y-m-d')],
            AgentConnectionDriveSearchFilters::FILTER_MIN_SIZE_BYTES => ['minSizeBytes', $agentDriveFindRequest->minSizeBytes],
            AgentConnectionDriveSearchFilters::FILTER_MAX_SIZE_BYTES => ['maxSizeBytes', $agentDriveFindRequest->maxSizeBytes],
            AgentConnectionDriveSearchFilters::FILTER_CREATED_FROM => ['createdSince', property_exists($agentDriveFindRequest, 'createdSince') ? $agentDriveFindRequest->createdSince?->format('Y-m-d') : null],
            AgentConnectionDriveSearchFilters::FILTER_CREATED_TO => ['createdUntil', property_exists($agentDriveFindRequest, 'createdUntil') ? $agentDriveFindRequest->createdUntil?->format('Y-m-d') : null],
        ];
        $appliedOptionalFilters = [];
        foreach ($optionalFilters as $filterName => [$requestName, $filterValue]) {
            if ($filterValue === null) {
                continue;
            }
            if (in_array($filterName, $supportedFilters, true)) {
                $appliedOptionalFilters[$filterName] = $filterValue;
            } else {
                $unappliedFilters[] = $requestName;
            }
        }
        try {
            $searchFilters = new AgentConnectionDriveSearchFilters(
                modifiedFrom: $agentDriveFindRequest->changedSince?->format('Y-m-d'),
                modifiedTo: $appliedOptionalFilters[AgentConnectionDriveSearchFilters::FILTER_MODIFIED_TO] ?? null,
                createdFrom: $appliedOptionalFilters[AgentConnectionDriveSearchFilters::FILTER_CREATED_FROM] ?? null,
                createdTo: $appliedOptionalFilters[AgentConnectionDriveSearchFilters::FILTER_CREATED_TO] ?? null,
                types: array_values(array_unique($searchTypes)),
                minSizeBytes: $appliedOptionalFilters[AgentConnectionDriveSearchFilters::FILTER_MIN_SIZE_BYTES] ?? null,
                maxSizeBytes: $appliedOptionalFilters[AgentConnectionDriveSearchFilters::FILTER_MAX_SIZE_BYTES] ?? null,
                inFolderId: $inFolderId
            );
            if (!$searchFilters->isEmpty()) {
                $searchFilters->requireSupported($driveReach->driveAdapter->getSupportedDriveItemSearchFilters());
            }
        } catch (AgentConnectionRefusedException $refused) {
            throw new BadRequestException($refused->getMessage());
        }
        $knownInsideItemIds = [];
        foreach ($contentService->findKnownFolders($driveSpace, static::MAXIMUM_KNOWN_FOLDERS)->getElements() as $knownFolderItem) {
            $knownInsideItemIds[] = (string)$knownFolderItem->providerItemId;
        }
        $externalDriveFindPlan = new ExternalDriveFindPlan();
        $externalDriveFindPlan->agentDriveMount = $agentDriveMount;
        $externalDriveFindPlan->driveSpace = $driveSpace;
        $externalDriveFindPlan->driveReach = $driveReach;
        $externalDriveFindPlan->accountId = $accountId;
        $externalDriveFindPlan->rootItemId = $rootItemId;
        $externalDriveFindPlan->providerQuery = $providerQuery;
        $externalDriveFindPlan->extensions = $extensions;
        $externalDriveFindPlan->onlyFiles = $onlyFiles;
        $externalDriveFindPlan->inFolderId = $inFolderId;
        $externalDriveFindPlan->searchFilters = $searchFilters->isEmpty() ? null : $searchFilters;
        $externalDriveFindPlan->unappliedFilters = $unappliedFilters;
        $externalDriveFindPlan->knownInsideItemIds = $knownInsideItemIds;
        return $externalDriveFindPlan;
    }

    /**
     * The mount's result from the provider's hits inside its root: each hit mirrored with its ancestors (its path and
     * `external/<id>` reference hold), checked against FILE, the `*.ext` words and the kinds; past the deadline the
     * place answers the hits mirrored so far, named as partial, and goes on at the next hit.
     */
    public function buildFindResultOfFoundItems(AgentDriveFindRequest $agentDriveFindRequest, ExternalDriveFindPlan $externalDriveFindPlan, AgentConnectionDriveItems $foundItems): AgentDriveFindResult
    {
        $agentDriveMount = $externalDriveFindPlan->agentDriveMount;
        $driveSpace = $externalDriveFindPlan->driveSpace;
        $driveReach = $externalDriveFindPlan->driveReach;
        $contentService = $this->getContentService();
        $accountId = $externalDriveFindPlan->accountId;
        $rootItemId = $externalDriveFindPlan->rootItemId;
        $onlyFiles = $externalDriveFindPlan->onlyFiles;
        $extensions = $externalDriveFindPlan->extensions;
        $unappliedFilters = $externalDriveFindPlan->unappliedFilters;
        $agentDriveFindResult = new AgentDriveFindResult();
        $agentDriveFindResult->agentDriveMount = $agentDriveMount;
        $agentDriveFindResult->placeLine = $this->buildPlaceLine($agentDriveMount, $driveReach, (string)$driveSpace->title);
        if (property_exists($agentDriveFindResult, 'isCutByDeadline') && property_exists($foundItems, 'isCutByDeadline')) {
            $agentDriveFindResult->isCutByDeadline = $foundItems->isCutByDeadline;
        }
        $agentDriveFindResult->continuation = $foundItems->nextPageToken !== null && $foundItems->nextPageToken !== '' ? $foundItems->nextPageToken : null;
        $continuationTokensBeforeItems = property_exists($foundItems, 'continuationTokensBeforeItems') ? $foundItems->continuationTokensBeforeItems : [];
        foreach (array_values($foundItems->getElements()) as $foundItemIndex => $foundItem) {
            if ($foundItem->isTrashed || $foundItem->itemId === $rootItemId) {
                continue;
            }
            // mirroring a hit with its folders costs provider reads: past the search's deadline the place answers the
            // hits mirrored so far, named as partial, and goes on at this hit
            if (static::isFindDeadlinePassed($agentDriveFindRequest) && isset($continuationTokensBeforeItems[$foundItemIndex])) {
                $agentDriveFindResult->continuation = $continuationTokensBeforeItems[$foundItemIndex];
                if (property_exists($agentDriveFindResult, 'isCutByDeadline')) {
                    $agentDriveFindResult->isCutByDeadline = true;
                }
                break;
            }
            $driveExternalItem = $contentService->mirrorItemWithAncestors($driveSpace, $driveReach, $foundItem, $accountId);
            if ($driveExternalItem === null || ($onlyFiles && $driveExternalItem->isFolder())) {
                continue;
            }
            if ($extensions !== [] && ($driveExternalItem->isFolder() || !DriveNameQuery::hasOneOfExtensions((string)$driveExternalItem->displayName, $extensions))) {
                continue;
            }
            // the provider's type filter is coarse (`text/*`, `image/*`): the kinds are checked with the file families
            // of our drive, so TEXT, IMAGE … mean the same files in every place
            if (!static::matchesKindsOfItem($driveExternalItem, $agentDriveFindRequest->kinds)) {
                continue;
            }
            $agentDriveFile = $this->buildAgentDriveFile($agentDriveMount, $driveExternalItem);
            $agentDriveFindResult->agentDriveFiles->add($agentDriveFile);
        }
        $agentDriveFindResult->unappliedFilters = [...$agentDriveFindResult->unappliedFilters, ...$unappliedFilters];
        return $agentDriveFindResult;
    }

    /** @var string The prefix of the group key of the external mounts searched with one provider search (connection and reach follow) */
    public const string FIND_GROUP_KEY_PREFIX = 'connection:';

    /** @var string The method of ddd-agents 2.26+ that searches several roots of one connection with one query */
    public const string SEARCH_INSIDE_ROOTS_OF_CONNECTION_METHOD = 'searchInsideRootsOfConnection';

    /**
     * The group of an external mount whose first page is searched with the other roots of its connection in ONE
     * provider search (ddd-agents' `AgentDriveGroupedFileFinder`): the connection and the reach of the call. Null —
     * the mount is searched alone — for a continued page, a folder named with `in`, and a root that is no folder root
     * (a shared drive as root is searched in one request of its own, `corpora=drive`; a rule root alone). The kind
     * comes from the connection's root entry, never from the provider.
     *
     * @throws BadRequestException|ForbiddenException|NotFoundException
     */
    public function findFindGroupKeyOfMount(AgentToolCallProvenance $callProvenance, AgentDriveMount $agentDriveMount, AgentDriveFindRequest $agentDriveFindRequest): ?string
    {
        if (!static::isExternalMount($agentDriveMount) || ($agentDriveFindRequest->continuation ?? '') !== '' || $agentDriveFindRequest->pathInMount !== '') {
            return null;
        }
        /** @var AgentConnectionDriveScopeService $driveScopeService */
        $driveScopeService = DDDService::instance()->getService(AgentConnectionDriveScopeService::class);
        if (!method_exists($driveScopeService, static::SEARCH_INSIDE_ROOTS_OF_CONNECTION_METHOD)) {
            return null;
        }
        $accountId = $this->requireActingAccountId($callProvenance);
        $agentDrivePath = new AgentDrivePath();
        $agentDrivePath->agentDriveMount = $agentDriveMount;
        $driveSpace = $this->requireSpaceOfPath($agentDrivePath);
        $driveReach = $this->getSpacesService()->requireReachOfSpace($driveSpace, $accountId, $callProvenance);
        $rootItemId = (string)$this->getSpacesService()->findRootItemIdOfSpace($driveSpace);
        $rootKind = null;
        foreach ($this->findRootsOfConnection($driveReach->agentConnection)->getElements() as $agentConnectionDriveRoot) {
            if ($agentConnectionDriveRoot->isActive() && trim((string)$agentConnectionDriveRoot->itemId) === $rootItemId) {
                $rootKind = $agentConnectionDriveRoot->rootKind;
                break;
            }
        }
        if ($rootItemId === '' || $rootKind !== AgentConnectionDriveRoot::KIND_FOLDER) {
            return null;
        }
        return static::FIND_GROUP_KEY_PREFIX . (int)$driveReach->agentConnection->id . ':' . $driveReach->agentConnectionAccess->fingerprint($driveReach->agentConnection);
    }

    /**
     * The first page of several folder roots of ONE connection (the mounts of one group of
     * {@see findFindGroupKeyOfMount()}) with ONE provider search over the connection (ddd-agents'
     * `AgentConnectionDriveScopeService::searchInsideRootsOfConnection()`): each hit assigned to its root by its
     * ancestry (the mirror's known folders first), a hit under no root dropped, a small root paged until its hits come
     * or named as not searched completely at the deadline. Every mount gets its own result and continuation (the one
     * its search alone reads on).
     *
     * @throws BadRequestException|ForbiddenException|NotFoundException
     */
    public function findFilesOfMountsInOneSearch(AgentToolCallProvenance $callProvenance, AgentDriveMounts $agentDriveMounts, AgentDriveFindRequest $agentDriveFindRequest): AgentDriveFindResults
    {
        $externalDriveFindPlans = [];
        foreach ($agentDriveMounts->getElements() as $agentDriveMount) {
            $externalDriveFindPlans[] = $this->buildFindPlan($callProvenance, $agentDriveMount, $agentDriveFindRequest);
        }
        $agentDriveFindResults = new AgentDriveFindResults();
        if ($externalDriveFindPlans === []) {
            return $agentDriveFindResults;
        }
        $firstPlan = $externalDriveFindPlans[0];
        $driveReach = $firstPlan->driveReach;
        $rootItemIds = [];
        $knownInsideItemIdsByRoot = [];
        foreach ($externalDriveFindPlans as $externalDriveFindPlan) {
            $rootItemIds[] = $externalDriveFindPlan->rootItemId;
            $knownInsideItemIdsByRoot[$externalDriveFindPlan->rootItemId] = $externalDriveFindPlan->knownInsideItemIds;
        }
        /** @var AgentConnectionOperationsService $operationsService */
        $operationsService = DDDService::instance()->getService(AgentConnectionOperationsService::class);
        /** @var AgentConnectionDriveScopeService $driveScopeService */
        $driveScopeService = DDDService::instance()->getService(AgentConnectionDriveScopeService::class);
        $searchDeadlineHrBefore = $driveScopeService->setSearchDeadlineHr($agentDriveFindRequest->searchDeadlineHr);
        try {
            /** @var AgentConnectionDriveRootSearches $rootSearches */
            $rootSearches = $operationsService->runRead(
                $this->getContentService()->buildReadOperation($driveReach, $firstPlan->accountId, AgentConnectionAction::OPERATION_SEARCH, 'findFiles'),
                AgentConnectionProviderCall::of(
                    $driveScopeService,
                    static::SEARCH_INSIDE_ROOTS_OF_CONNECTION_METHOD,
                    $driveReach->driveAdapter,
                    $driveReach->agentConnection,
                    $driveReach->agentConnectionAccess,
                    $firstPlan->providerQuery,
                    $agentDriveFindRequest->limit,
                    $rootItemIds,
                    $knownInsideItemIdsByRoot,
                    $firstPlan->searchFilters
                ),
                'search'
            );
        } finally {
            $driveScopeService->setSearchDeadlineHr($searchDeadlineHrBefore);
        }
        foreach ($externalDriveFindPlans as $externalDriveFindPlan) {
            $rootSearch = $rootSearches->findByRootItemId($externalDriveFindPlan->rootItemId);
            if ($rootSearch === null) {
                // no answer for this root: ddd-agents searches the mount alone
                continue;
            }
            $agentDriveFindResult = $this->buildFindResultOfFoundItems($agentDriveFindRequest, $externalDriveFindPlan, $rootSearch->driveItems);
            $agentDriveFindResults->add($agentDriveFindResult);
        }
        return $agentDriveFindResults;
    }

    /** Whether the deadline of a search over several places (ddd-agents' `AgentDriveFindRequest::$searchDeadlineHr`) has passed */
    public static function isFindDeadlinePassed(AgentDriveFindRequest $agentDriveFindRequest): bool
    {
        $searchDeadlineHr = property_exists($agentDriveFindRequest, 'searchDeadlineHr') ? $agentDriveFindRequest->searchDeadlineHr : null;
        return $searchDeadlineHr !== null && hrtime(true) >= $searchDeadlineHr;
    }

    /**
     * The filters of the request that only our drive knows (who uploaded a file, how it came in), by their `findFiles`
     * names: a provider's drive names them as not applied
     *
     * @return string[]
     */
    public static function findRequestedOwnDriveOnlyFilters(AgentDriveFindRequest $agentDriveFindRequest): array
    {
        $ownDriveOnlyFilters = [];
        if ((property_exists($agentDriveFindRequest, 'uploadedByMe') && $agentDriveFindRequest->uploadedByMe)
            || (property_exists($agentDriveFindRequest, 'uploadedBy') && $agentDriveFindRequest->uploadedBy !== null)) {
            $ownDriveOnlyFilters[] = 'uploadedBy';
        }
        if (property_exists($agentDriveFindRequest, 'origins') && $agentDriveFindRequest->origins !== []) {
            $ownDriveOnlyFilters[] = 'origins';
        }
        return $ownDriveOnlyFilters;
    }

    /**
     * Whether an item of a connected drive is of one of the kinds (empty = every kind), with the file families of our
     * drive ({@see CloudDriveAgentDriveFileFinderService::FAMILIES_BY_KIND}, from the name and the content type): FILE
     * every file, FOLDER every folder, a family kind the files of that family, a provider's native kind its documents
     *
     * @param string[] $kinds
     */
    public static function matchesKindsOfItem(DriveExternalItem $driveExternalItem, array $kinds): bool
    {
        if ($kinds === []) {
            return true;
        }
        foreach ($kinds as $kind) {
            if ($kind === AgentDriveFindRequest::KIND_FOLDER && $driveExternalItem->isFolder()) {
                return true;
            }
            if ($driveExternalItem->isFolder()) {
                continue;
            }
            if ($kind === AgentDriveFindRequest::KIND_FILE) {
                return true;
            }
            if (in_array($kind, CloudDriveAgentDriveFileFinderService::PROVIDER_ONLY_KINDS, true)) {
                if ($driveExternalItem->kind === static::SEARCH_TYPES_BY_KIND[$kind] || ($driveExternalItem->kind !== null && strtoupper((string)$driveExternalItem->kind) === $kind)) {
                    return true;
                }
                continue;
            }
            if (isset(CloudDriveAgentDriveFileFinderService::FAMILIES_BY_KIND[$kind])) {
                if ($driveExternalItem->isNativeDocument()) {
                    // a native Google Doc, Sheet or Slides is a document, a spreadsheet, a presentation of ours
                    $nativeKindsByKind = [
                        AgentDriveFindRequest::KIND_DOCUMENT => AgentConnectionDriveItem::KIND_GOOGLE_DOC,
                        AgentDriveFindRequest::KIND_SPREADSHEET => AgentConnectionDriveItem::KIND_GOOGLE_SHEET,
                        AgentDriveFindRequest::KIND_PRESENTATION => AgentConnectionDriveItem::KIND_GOOGLE_SLIDES,
                    ];
                    if (isset($nativeKindsByKind[$kind]) && $driveExternalItem->kind === $nativeKindsByKind[$kind]) {
                        return true;
                    }
                    continue;
                }
                if (in_array(DriveFileFamily::findFamily($driveExternalItem->mimeType, (string)$driveExternalItem->displayName), CloudDriveAgentDriveFileFinderService::FAMILIES_BY_KIND[$kind], true)) {
                    return true;
                }
            }
        }
        return false;
    }

    /** The identity card of an external mount: its path, the drive root, the connection and the account it reads as */
    public function buildPlaceLine(AgentDriveMount $agentDriveMount, AgentConnectionDriveReach $driveReach, string $rootTitle): string
    {
        $agentConnection = $driveReach->agentConnection;
        return DriveNode::escapeUnsafeNameCharacters(sprintf(
            '%s · Google Drive "%s" · connection %s · account %s · %s',
            rtrim($agentDriveMount->getPathPrefix(), '/'),
            $rootTitle,
            $agentConnection->getLabel(),
            (string)($agentConnection->externalAddress ?? '?'),
            match ($agentDriveMount->mode) {
                AgentDriveMount::MODE_READ_WRITE => 'writable (each write through the connection): new folders, rename, move, trash with createDriveFolder / organizeDriveFiles / trashDriveFiles, files in with copyFiles',
                AgentDriveMount::MODE_WRITE_WITH_CONSENT => 'writable with the owner\'s consent (each write through the connection): new folders, rename, move, trash with createDriveFolder / organizeDriveFiles / trashDriveFiles, files in with copyFiles',
                default => 'read-only for the shell; create, rename, move, trash: Agent.Connections.Files',
            }
        ));
    }

    /**
     * An external file into a folder of one of OUR spaces for the agent: under the call's reach (roots, level, the
     * gate's read), fetched for the copy ({@see ExternalDriveContentService::fetchContentForCopy()}, no intake here) and
     * written by the drive's import (write right, flow rule, origin; our scan after the call or the provider's verdict).
     *
     * @throws NotFoundException|ForbiddenException|BadRequestException
     */
    public function copyItemIntoDrive(AgentToolCallProvenance $callProvenance, AgentDrivePath $sourcePath, DriveSpace $targetSpace, string $targetFolderPath, bool $hasOwnerConsent): DriveImportResult
    {
        $accountId = $this->requireActingAccountId($callProvenance);
        $driveSpace = $this->requireSpaceOfPath($sourcePath);
        $driveReach = $this->getSpacesService()->requireReachOfSpace($driveSpace, $accountId, $callProvenance);
        $driveExternalItem = $this->resolveItem($driveSpace, $driveReach, $sourcePath, $accountId);
        if ($driveExternalItem->isFolder()) {
            throw new BadRequestException('a folder is copied by its files');
        }
        return $this->getAdminService()->importItemIntoDrive($driveSpace, $driveReach, $driveExternalItem, $accountId, $targetSpace, $targetFolderPath, $hasOwnerConsent);
    }

    /**
     * A whole transfer into an external mount as ONE gated step ({@see AgentConnectionDriveStepsService::STEP_COPY_BATCH}):
     * one approval names account, connection, drive and target ({@see AgentConnectionOperationsService::addFileTargetLine()}).
     * A source of the same connection goes as its provider item with the revision read now (the provider copies it, a
     * moved revision is refused at the write); every other source as a snapshot of its bytes in the target's space.
     * Folders of the target path that do not exist yet are created by the step, the plan's empty folders as folder
     * parts of the same step.
     *
     * @throws NotFoundException|ForbiddenException|BadRequestException
     */
    public function transferIntoMount(AgentToolCallProvenance $callProvenance, AgentFileTransferPlan $agentFileTransferPlan, CloudDriveAgentDriveStoreService $cloudDriveAgentDriveStoreService): AgentDriveSaveResult
    {
        $accountId = $this->requireActingAccountId($callProvenance);
        $targetPath = $agentFileTransferPlan->targetPath;
        $targetMount = $targetPath->agentDriveMount;
        $targetSpace = $this->requireSpaceOfPath($targetPath);
        $targetReach = $this->getSpacesService()->requireReachOfSpace($targetSpace, $accountId, $callProvenance);
        $targetConnectionId = (int)$targetReach->agentConnection->id;
        $driveExternalTargetFolder = $this->findDeepestExistingFolder($targetSpace, $targetReach, $targetPath, $accountId);
        $targetFolderItem = $driveExternalTargetFolder->folderItem;
        $missingFolderPath = $driveExternalTargetFolder->missingFolderPath;
        // the folders of the target path the step would create are new names: a refused one stops the whole copy
        // before any card or provider call
        $unsafeTargetFolderReason = static::findUnsafeNewPathReason($missingFolderPath);
        if ($unsafeTargetFolderReason !== null) {
            throw new DriveUnsafeNodeNameException(sprintf('%s refused, nothing was copied: %s.', DriveNode::escapeUnsafeNameCharacters($targetPath->getWorkspacePath()), $unsafeTargetFolderReason));
        }
        $agentDriveSaveResult = new AgentDriveSaveResult();
        $agentDriveSaveResult->savedFiles = new AgentDriveFiles();
        $driveExternalCopyParts = new DriveExternalCopyParts();
        $partLabels = [];
        foreach ($agentFileTransferPlan->parts->getElements() as $agentFileTransferPart) {
            $sourcePath = $agentFileTransferPart->sourcePath;
            $folderPath = static::joinPath($missingFolderPath, substr($agentFileTransferPart->targetFolderPath, strlen(trim((string)$targetPath->pathInMount, '/'))));
            try {
                // the folders below the target come from the source's folder names: new names in the connected drive
                static::requireSafeNewPath($folderPath);
                if (static::isExternalMount($sourcePath->agentDriveMount)) {
                    $copyPart = $this->buildExternalCopyPart($callProvenance, $sourcePath, $targetSpace, $targetConnectionId, $accountId);
                } else {
                    $driveTransferSource = $cloudDriveAgentDriveStoreService->requireSourceBlobForTransfer($callProvenance, $sourcePath);
                    // the copy takes the source's name: a stored name with such characters is not copied (no snapshot made)
                    static::requireSafeNewPath((string)$driveTransferSource->name);
                    $copyPart = $this->buildOwnCopyPart(
                        $driveTransferSource->name,
                        $driveTransferSource->driveBlob,
                        $targetSpace,
                        $driveTransferSource->driveNodeId ?? null,
                        $driveTransferSource->driveFileVersionId ?? null
                    );
                }
                // the name the provider creates (a rendition's name included)
                static::requireSafeNewPath($copyPart->name);
            } catch (NotFoundException|BadRequestException|ForbiddenException|AgentConnectionRefusedException $partRefusal) {
                $agentDriveSaveResult->refusedLines[] = DriveNode::escapeUnsafeNameCharacters($sourcePath->argument . ': ' . ($partRefusal instanceof DriveUnsafeNodeNameException ? 'not copied, ' : '') . $partRefusal->getMessage());
                continue;
            }
            $copyPart->folderPath = $folderPath;
            $driveExternalCopyParts->add($copyPart);
            $partLabels[] = static::joinPath($folderPath, $copyPart->name);
        }
        $fileCount = $driveExternalCopyParts->count();
        foreach ($agentFileTransferPlan->emptyFolderPaths as $emptyFolderPath) {
            // an empty folder of the source: made by the same step (no file part would make it)
            $emptyFolderPathBelowTarget = static::joinPath($missingFolderPath, substr($emptyFolderPath, strlen(trim((string)$targetPath->pathInMount, '/'))));
            $unsafeFolderReason = static::findUnsafeNewPathReason($emptyFolderPathBelowTarget);
            if ($unsafeFolderReason !== null) {
                $agentDriveSaveResult->refusedLines[] = DriveNode::escapeUnsafeNameCharacters($emptyFolderPath . '/') . ': not made, ' . $unsafeFolderReason . '.';
                continue;
            }
            $folderPart = DriveExternalCopyPart::ofFolder(basename($emptyFolderPathBelowTarget), str_contains($emptyFolderPathBelowTarget, '/') ? dirname($emptyFolderPathBelowTarget) : '');
            $driveExternalCopyParts->add($folderPart);
            $partLabels[] = $emptyFolderPathBelowTarget . '/';
        }
        if ($driveExternalCopyParts->isEmpty()) {
            return $agentDriveSaveResult;
        }
        $agentConnectionOperation = AgentConnectionOperation::create($targetReach->agentConnection, AgentConnectionPermission::CAPABILITY_FILES, AgentConnectionAction::OPERATION_CREATE, 'copyFiles', $accountId, $callProvenance);
        $stepArguments = AgentConnectionStepArguments::forDriveStep(AgentConnectionDriveStepsService::STEP_COPY_BATCH);
        $stepArguments->parentFolderId = (string)$targetFolderItem->providerItemId;
        $stepArguments->copyPartsJson = $driveExternalCopyParts->buildStepPartsJson();
        $agentConnectionOperation->stepArguments = $stepArguments;
        $folderCount = $driveExternalCopyParts->count() - $fileCount;
        // the owner's card: every name and path written visibly (`<U+202E>`); a line without such characters is unchanged,
        // so its hash is too
        $agentConnectionOperation->approvalSummary = DriveNode::escapeUnsafeNameCharacters(sprintf('Copy %d file(s)%s into %s (%s)', $fileCount, $folderCount > 0 ? sprintf(' and %d empty folder(s)', $folderCount) : '', $targetPath->getWorkspacePath(), $targetReach->agentConnection->getLabel()));
        $agentConnectionOperation->approvalContent = DriveNode::escapeUnsafeNameCharacters('Copies: ' . implode(', ', array_slice($partLabels, 0, 20)) . (count($partLabels) > 20 ? sprintf(' and %d more', count($partLabels) - 20) : '') . '. Names that exist there already are not overwritten.');
        $sendResult = $this->getAgentConnectionOperationsService()->runOutwardStep($agentConnectionOperation);
        foreach ($sendResult->writtenLines as $writtenLine) {
            $agentDriveFile = new AgentDriveFile();
            $agentDriveFile->storeName = CloudDriveAgentDriveStoreService::STORE_NAME;
            $writtenPath = trim(explode(' → ', $writtenLine)[0]);
            $agentDriveFile->path = $targetMount->getPathPrefix() . static::joinPath((string)$targetFolderItem->path, $writtenPath);
            $agentDriveFile->name = basename($writtenPath);
            $agentDriveSaveResult->savedFiles->add($agentDriveFile);
        }
        foreach ($sendResult->folderLines as $folderLine) {
            $madePath = trim(explode(' → ', $folderLine)[0], '/ ');
            $agentDriveSaveResult->createdFolderPaths[] = $targetMount->getPathPrefix() . static::joinPath((string)$targetFolderItem->path, $madePath);
        }
        $agentDriveSaveResult->refusedLines = [
            ...$agentDriveSaveResult->refusedLines,
            ...array_map(static fn (string $refusedLine): string => DriveNode::escapeUnsafeNameCharacters($refusedLine), array_values($sendResult->refusedLines)),
        ];
        return $agentDriveSaveResult;
    }

    /**
     * A new folder in a folder of a writable EXTERNAL mount, as the outward step `CREATE_FOLDER` of the connection
     * (`parentFolderId` = the folder: the place level decides; with consent the owner is asked). The caller checked
     * the name's character rule and that the mount is writable.
     *
     * @return string the line of the new folder for the agent (its path, and its reference once the provider lists it)
     * @throws NotFoundException|ForbiddenException|BadRequestException
     */
    public function createFolderInMount(AgentToolCallProvenance $callProvenance, AgentDrivePath $parentPath, string $folderName, string $toolName): string
    {
        $accountId = $this->requireActingAccountId($callProvenance);
        $driveSpace = $this->requireSpaceOfPath($parentPath);
        $driveReach = $this->getSpacesService()->requireReachOfSpace($driveSpace, $accountId, $callProvenance);
        $parentItem = $this->resolveItem($driveSpace, $driveReach, $parentPath, $accountId);
        if (!$parentItem->isFolder()) {
            throw new BadRequestException(sprintf('%s is a file: a folder is created in a folder.', DriveNode::escapeUnsafeNameCharacters($parentPath->getWorkspacePath())));
        }
        static::requireSafeNewPath($folderName);
        $folderPath = static::joinPath((string)$parentItem->path, $folderName);
        $workspacePath = $parentPath->agentDriveMount->getPathPrefix() . $folderPath;
        $stepArguments = AgentConnectionStepArguments::forDriveStep(AgentConnectionDriveStepsService::STEP_CREATE_FOLDER);
        $stepArguments->parentFolderId = (string)$parentItem->providerItemId;
        $stepArguments->fileName = $folderName;
        $this->runMountWriteStep(
            $callProvenance,
            $driveReach,
            $accountId,
            $toolName,
            $stepArguments,
            sprintf('Create the folder %s', $workspacePath),
            sprintf('Creates the folder "%s" in %s.', $folderName, $parentPath->agentDriveMount->getPathPrefix() . (string)$parentItem->path)
        );
        $contentService = $this->getContentService();
        $contentService->forgetFolderListing($driveSpace, $parentItem);
        try {
            $folderItem = $contentService->requireItemByPath($driveSpace, $driveReach, $folderPath, $accountId);
            return '- ' . $this->buildAgentDriveFile($parentPath->agentDriveMount, $folderItem)->buildLlmLine();
        } catch (NotFoundException|ForbiddenException|BadRequestException) {
            // made; the next listing shows it
            return '- ' . DriveNode::escapeUnsafeNameCharacters($workspacePath) . '/';
        }
    }

    /**
     * Renames an item of a writable EXTERNAL mount in its folder, as the outward step `RENAME` (`itemId` = the item);
     * the mirror follows through the listener of the step ({@see ExternalDriveMirrorFollowService}).
     *
     * @return string the item's line after the rename
     * @throws NotFoundException|ForbiddenException|BadRequestException
     */
    public function renameItemInMount(AgentToolCallProvenance $callProvenance, AgentDrivePath $itemPath, string $newName, string $toolName): string
    {
        $accountId = $this->requireActingAccountId($callProvenance);
        $driveSpace = $this->requireSpaceOfPath($itemPath);
        $driveReach = $this->getSpacesService()->requireReachOfSpace($driveSpace, $accountId, $callProvenance);
        $driveExternalItem = $this->resolveItem($driveSpace, $driveReach, $itemPath, $accountId);
        static::requireSafeNewPath($newName);
        $workspacePath = $itemPath->agentDriveMount->getPathPrefix() . (string)$driveExternalItem->path;
        $stepArguments = AgentConnectionStepArguments::forDriveStep(AgentConnectionDriveStepsService::STEP_RENAME);
        $stepArguments->itemId = (string)$driveExternalItem->providerItemId;
        $stepArguments->fileName = $newName;
        $this->runMountWriteStep(
            $callProvenance,
            $driveReach,
            $accountId,
            $toolName,
            $stepArguments,
            sprintf('Rename %s to "%s"', $workspacePath, $newName),
            sprintf('Renames %s to "%s" (same folder).', $workspacePath, $newName)
        );
        return $this->buildLineOfWrittenItem($itemPath->agentDriveMount, $driveSpace, $driveExternalItem, 'renamed ' . $workspacePath);
    }

    /**
     * Moves an item of a writable EXTERNAL mount into another folder of the same mount, as the outward step `MOVE`
     * (`itemId` = the item, `parentFolderId` = the target: the stricter of the two places decides). A released root is
     * never moved; a folder never into itself (the step refuses both again).
     *
     * @return string the item's line after the move
     * @throws NotFoundException|ForbiddenException|BadRequestException
     */
    public function moveItemInMount(AgentToolCallProvenance $callProvenance, AgentDrivePath $itemPath, AgentDrivePath $targetFolderPath, string $toolName): string
    {
        if ($targetFolderPath->agentDriveMount?->spaceKey !== $itemPath->agentDriveMount?->spaceKey) {
            throw new BadRequestException('`moveTo` must be a folder of the same connected drive; into another drive copy with copyFiles.');
        }
        $accountId = $this->requireActingAccountId($callProvenance);
        $driveSpace = $this->requireSpaceOfPath($itemPath);
        $driveReach = $this->getSpacesService()->requireReachOfSpace($driveSpace, $accountId, $callProvenance);
        $driveExternalItem = $this->resolveItem($driveSpace, $driveReach, $itemPath, $accountId);
        $targetFolderItem = $this->resolveItem($driveSpace, $driveReach, $targetFolderPath, $accountId);
        if (!$targetFolderItem->isFolder()) {
            throw new BadRequestException('`moveTo` must be a folder.');
        }
        if ($driveExternalItem->parentProviderItemId === null) {
            throw new BadRequestException('The top folder of a connected drive is not moved here; change the released folders in the connection settings.');
        }
        if ((string)$targetFolderItem->providerItemId === (string)$driveExternalItem->providerItemId
            || ($driveExternalItem->isFolder() && str_starts_with(trim((string)$targetFolderItem->path, '/') . '/', trim((string)$driveExternalItem->path, '/') . '/'))
        ) {
            throw new BadRequestException('A folder is not moved into itself or into one of its own folders.');
        }
        $prefix = $itemPath->agentDriveMount->getPathPrefix();
        $workspacePath = $prefix . (string)$driveExternalItem->path;
        $stepArguments = AgentConnectionStepArguments::forDriveStep(AgentConnectionDriveStepsService::STEP_MOVE);
        $stepArguments->itemId = (string)$driveExternalItem->providerItemId;
        $stepArguments->parentFolderId = (string)$targetFolderItem->providerItemId;
        $this->runMountWriteStep(
            $callProvenance,
            $driveReach,
            $accountId,
            $toolName,
            $stepArguments,
            sprintf('Move %s into %s', $workspacePath, rtrim($prefix . (string)$targetFolderItem->path, '/')),
            sprintf('Moves %s into the folder %s of the same drive.', $workspacePath, rtrim($prefix . (string)$targetFolderItem->path, '/'))
        );
        return $this->buildLineOfWrittenItem($itemPath->agentDriveMount, $driveSpace, $driveExternalItem, 'moved ' . $workspacePath);
    }

    /**
     * Moves an item of a writable EXTERNAL mount into the provider's trash (restorable there), as the outward step
     * `TRASH` (`itemId` = the item; a delete counts as a write of the place); a released root is never trashed.
     *
     * @return string the result line
     * @throws NotFoundException|ForbiddenException|BadRequestException
     */
    public function trashItemInMount(AgentToolCallProvenance $callProvenance, AgentDrivePath $itemPath, string $toolName): string
    {
        $accountId = $this->requireActingAccountId($callProvenance);
        $driveSpace = $this->requireSpaceOfPath($itemPath);
        $driveReach = $this->getSpacesService()->requireReachOfSpace($driveSpace, $accountId, $callProvenance);
        $driveExternalItem = $this->resolveItem($driveSpace, $driveReach, $itemPath, $accountId);
        if ($driveExternalItem->parentProviderItemId === null) {
            throw new BadRequestException('The top folder of a connected drive is not trashed here; change the released folders in the connection settings.');
        }
        $workspacePath = $itemPath->agentDriveMount->getPathPrefix() . (string)$driveExternalItem->path;
        $stepArguments = AgentConnectionStepArguments::forDriveStep(AgentConnectionDriveStepsService::STEP_TRASH);
        $stepArguments->itemId = (string)$driveExternalItem->providerItemId;
        $this->runMountWriteStep(
            $callProvenance,
            $driveReach,
            $accountId,
            $toolName,
            $stepArguments,
            sprintf('Move %s to the trash of the drive', $workspacePath),
            sprintf('Moves %s to the trash of the connected drive (restorable there).', $workspacePath)
        );
        return DriveNode::escapeUnsafeNameCharacters('- trashed ' . $workspacePath . ' · restore it in the connected drive itself');
    }

    /**
     * One write of the agent through a mount of a connected drive: the connection's outward step
     * ({@see AgentConnectionOperationsService::runOutwardStep()}) with the item and folder named (`itemId`,
     * `parentFolderId`), so the FILES level of the place decides (READ refuses, WRITE_WITH_APPROVAL asks the owner or
     * opens an approval request, SEND_BY_RULE writes), beside the connection's level, the stage guard and the limits.
     *
     * @throws AgentConnectionRefusedException
     */
    protected function runMountWriteStep(
        AgentToolCallProvenance $callProvenance,
        AgentConnectionDriveReach $driveReach,
        int $accountId,
        string $toolName,
        AgentConnectionStepArguments $stepArguments,
        string $approvalSummary,
        string $approvalContent
    ): AgentConnectionSendResult {
        $operation = AgentConnectionDriveStepsService::operationOfStep($stepArguments->stepKind) ?? AgentConnectionAction::OPERATION_UPDATE;
        $agentConnectionOperation = AgentConnectionOperation::create($driveReach->agentConnection, AgentConnectionPermission::CAPABILITY_FILES, $operation, $toolName, $accountId, $callProvenance);
        $agentConnectionOperation->stepArguments = $stepArguments;
        // names and paths of the owner's card are written visibly (`<U+202E>`)
        $agentConnectionOperation->approvalSummary = DriveNode::escapeUnsafeNameCharacters($approvalSummary . ' (' . $driveReach->agentConnection->getLabel() . ')');
        $agentConnectionOperation->approvalContent = DriveNode::escapeUnsafeNameCharacters($approvalContent);
        // refusals (the level of the place or the connection, the stage guard, the limits), the consent and the approval
        // request reach the tool as ddd-agents throws them
        return $this->getAgentConnectionOperationsService()->runOutwardStep($agentConnectionOperation);
    }

    /** The line of an item after a rename or a move: the mirror's row as the step's listener left it, else `$fallbackLine` */
    protected function buildLineOfWrittenItem(AgentDriveMount $agentDriveMount, DriveSpace $driveSpace, DriveExternalItem $driveExternalItem, string $fallbackLine): string
    {
        $writtenItem = $this->getContentService()->findItemById($driveSpace, (int)$driveExternalItem->id);
        return $writtenItem !== null
            ? '- ' . $this->buildAgentDriveFile($agentDriveMount, $writtenItem)->buildLlmLine()
            : DriveNode::escapeUnsafeNameCharacters('- ' . $fallbackLine . ' (outside the released folders now)');
    }

    /**
     * Why a relative path of names a transfer creates in a connected drive (folders, a file's name) is refused by the
     * character rule of new names ({@see DriveNode::findUnsafeNameCharactersReason()}): the reason of its first such
     * segment, the characters written as `<U+202E>`; null when every segment passes
     */
    public static function findUnsafeNewPathReason(string $relativePath): ?string
    {
        foreach (preg_split('#/+#', trim($relativePath, '/'), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $pathSegment) {
            $unsafeNameCharactersReason = DriveNode::findUnsafeNameCharactersReason($pathSegment);
            if ($unsafeNameCharactersReason !== null) {
                return $unsafeNameCharactersReason;
            }
        }
        return null;
    }

    /**
     * {@see findUnsafeNewPathReason()} as a refusal: 400 `NAME_UNSAFE_CHARACTERS`
     *
     * @throws DriveUnsafeNodeNameException
     */
    protected static function requireSafeNewPath(string $relativePath): void
    {
        $unsafeNameCharactersReason = static::findUnsafeNewPathReason($relativePath);
        if ($unsafeNameCharactersReason !== null) {
            throw new DriveUnsafeNodeNameException($unsafeNameCharactersReason);
        }
    }

    /**
     * The deepest folder of the target path that exists in the mirror, and the rest of the path (created by the step).
     *
     * @throws NotFoundException|BadRequestException
     */
    protected function findDeepestExistingFolder(DriveSpace $driveSpace, AgentConnectionDriveReach $driveReach, AgentDrivePath $targetPath, int $accountId): DriveExternalTargetFolder
    {
        $segments = preg_split('#/+#', trim((string)$targetPath->pathInMount, '/'), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $missingSegments = [];
        while (true) {
            try {
                $folderItem = $this->getContentService()->requireItemByPath($driveSpace, $driveReach, implode('/', $segments), $accountId);
            } catch (NotFoundException $notThere) {
                if ($segments === []) {
                    throw $notThere;
                }
                array_unshift($missingSegments, array_pop($segments));
                continue;
            }
            if (!$folderItem->isFolder()) {
                throw new BadRequestException(sprintf('%s is a file, not a folder: nothing was copied.', $targetPath->getWorkspacePath()));
            }
            return DriveExternalTargetFolder::of($folderItem, implode('/', $missingSegments));
        }
    }

    /**
     * @throws NotFoundException|ForbiddenException|BadRequestException
     */
    protected function buildExternalCopyPart(AgentToolCallProvenance $callProvenance, AgentDrivePath $sourcePath, DriveSpace $targetSpace, int $targetConnectionId, int $accountId): DriveExternalCopyPart
    {
        $sourceSpace = $this->requireSpaceOfPath($sourcePath);
        $sourceReach = $this->getSpacesService()->requireReachOfSpace($sourceSpace, $accountId, $callProvenance);
        $sourceItem = $this->resolveItem($sourceSpace, $sourceReach, $sourcePath, $accountId);
        if ($sourceItem->isFolder()) {
            throw new BadRequestException('a folder is copied by its files');
        }
        // the copy takes the provider's name: a stored name with such characters is not copied (nothing materialised)
        static::requireSafeNewPath((string)$sourceItem->displayName);
        if ((int)$sourceReach->agentConnection->id === $targetConnectionId) {
            // the same connection: the provider copies, checked against this revision when the step runs
            return DriveExternalCopyPart::ofProviderItem((string)$sourceItem->displayName, (string)$sourceItem->providerItemId, (string)$sourceItem->providerRevision);
        }
        $driveExternalRendition = $this->getContentService()->materialize($sourceSpace, $sourceReach, $sourceItem, $accountId);
        $sourceBlob = $this->getAdminService()->requireReleasedBlob($driveExternalRendition);
        $partName = $driveExternalRendition->format === DriveExternalRendition::FORMAT_ORIGINAL ? (string)$sourceItem->displayName : (string)$driveExternalRendition->fileName;
        return $this->buildOwnCopyPart($partName, $sourceBlob, $targetSpace);
    }

    /**
     * A snapshot of bytes in the target's space, which the step uploads (`driveBlob/<id>`, opened only for that space's
     * connection by {@see ExternalDriveStepContentSourceService}): a blob of another EXTERNAL space is copied inside
     * the store (K15, then released by K11); a file of our own drive is read under the caller's context (D4: its READ
     * right) and goes through the intake of the target space (K9, F3, K11).
     *
     * @param DriveBlob $sourceBlob released content
     * @throws BadRequestException|NotFoundException
     */
    protected function buildOwnCopyPart(string $name, DriveBlob $sourceBlob, DriveSpace $targetSpace, ?int $sourceDriveNodeId = null, ?int $sourceDriveFileVersionId = null): DriveExternalCopyPart
    {
        $externalDriveBlobsService = $this->getExternalDriveBlobsService();
        $isExternalSource = $sourceBlob->driveSpaceId !== null && $this->getSpacesService()->findCheckedBindingOfSpaceId((int)$sourceBlob->driveSpaceId) !== null;
        if ($isExternalSource) {
            // an external space and its blobs are SYSTEM-only: the caller proved the source readable through its
            // connection, the gate proves the reach before the step uploads the snapshot
            $driveExternalUpload = $externalDriveBlobsService->copyBlobIntoSpace((int)$sourceBlob->id, (int)$targetSpace->id);
            // the step needs the verdict: K11 waits for it (a multi-tenant service scans in its queue)
            $snapshotBlob = $externalDriveBlobsService->ingestBlobWaitingForVerdict($driveExternalUpload->getDriveBlobId(), $name);
        } else {
            if ($sourceDriveNodeId === null) {
                throw new BadRequestException('the source file of the drive is not named (no node to read)');
            }
            $content = $this->readOwnDriveFileContent($sourceDriveNodeId, $sourceDriveFileVersionId, min(ExternalDriveSpacesService::EXTERNAL_MAXIMUM_FILE_BYTES, $targetSpace->getEffectiveMaxFileSizeBytes()));
            $snapshotBlob = $externalDriveBlobsService->storeThroughIntakeWaitingForVerdict((int)$targetSpace->id, $content, $sourceBlob->contentType, $name);
        }
        if ($snapshotBlob->state !== DriveBlob::STATE_RELEASED) {
            throw new BadRequestException(sprintf('the drive did not release the copy (%s)', strtolower((string)$snapshotBlob->state)));
        }
        return DriveExternalCopyPart::ofContentReference($name, ExternalDriveStepContentSourceService::buildContentReference($snapshotBlob));
    }

    /** D4: the bytes of a released version of our own drive under the caller's context (its READ right decides) */
    protected function readOwnDriveFileContent(int $driveNodeId, ?int $driveFileVersionId, int $maxBytes): string
    {
        /** @var DriveServiceClient $driveServiceClient */
        $driveServiceClient = DDDService::instance()->getService(DriveServiceClient::class);
        $response = $driveServiceClient->requestBytes('GET', '/nodes/' . $driveNodeId . '/bytes', ['versionId' => $driveFileVersionId, 'maxBytes' => $maxBytes], null, [], $maxBytes);
        return (string)$response->bytes;
    }

    protected function getExternalDriveBlobsService(): ExternalDriveBlobsService
    {
        /** @var ExternalDriveBlobsService $externalDriveBlobsService */
        $externalDriveBlobsService = DDDService::instance()->getService(ExternalDriveBlobsService::class);
        return $externalDriveBlobsService;
    }

    public static function joinPath(string $folderPath, string $name): string
    {
        $folderPath = trim($folderPath, '/');
        $name = trim($name, '/');
        return $folderPath === '' ? $name : ($name === '' ? $folderPath : $folderPath . '/' . $name);
    }

    protected function getAdminService(): ExternalDriveAdminService
    {
        /** @var ExternalDriveAdminService $externalDriveAdminService */
        $externalDriveAdminService = DDDService::instance()->getService(ExternalDriveAdminService::class);
        return $externalDriveAdminService;
    }

    protected function getAgentConnectionOperationsService(): AgentConnectionOperationsService
    {
        /** @var AgentConnectionOperationsService $agentConnectionOperationsService */
        $agentConnectionOperationsService = DDDService::instance()->getService(AgentConnectionOperationsService::class);
        return $agentConnectionOperationsService;
    }

    public function getReferencePrefix(): string
    {
        return static::SPACE_KEY_PREFIX;
    }

    /** The call's mount of the item's space (`external/<space id>`); null when the item is unknown or its space is not mounted */
    public function findMountOfReference(AgentDriveMounts $agentDriveMounts, int $itemId): ?AgentDriveMount
    {
        $driveSpaceId = $this->getContentService()->findSpaceIdOfItem($itemId);
        if ($driveSpaceId === null) {
            return null;
        }
        foreach ($agentDriveMounts->getElements() as $agentDriveMount) {
            if ($agentDriveMount->spaceKey === static::SPACE_KEY_PREFIX . $driveSpaceId) {
                return $agentDriveMount;
            }
        }
        return null;
    }

    /**
     * `external/<id>` for the connection tools: the connection and provider item, only for a space the call reaches
     * (one of its mounts). The tools check the item against the roots again.
     */
    public function resolveConnectionItemReference(string $reference, AgentToolCallProvenance $callProvenance): ?AgentConnectionItemReference
    {
        if (preg_match('#^external/(\d+)$#', trim($reference), $referenceMatches) !== 1) {
            return $this->resolveConnectionItemOfWorkspacePath(trim($reference), $callProvenance);
        }
        $agentDriveMount = $this->findMountOfReference($this->buildMountsOfCall($callProvenance), (int)$referenceMatches[1]);
        if ($agentDriveMount === null) {
            return null;
        }
        $driveSpace = $this->requireSpaceOfMountKey($agentDriveMount->spaceKey);
        $driveExternalItem = $this->getContentService()->findItemById($driveSpace, (int)$referenceMatches[1]);
        $driveExternalSpace = $this->getSpacesService()->findBindingOfSpace((int)$driveSpace->id);
        if ($driveExternalItem === null || $driveExternalSpace === null || (string)$driveExternalItem->providerItemId === '') {
            return null;
        }
        $agentConnectionItemReference = new AgentConnectionItemReference();
        $agentConnectionItemReference->agentConnectionId = (int)$driveExternalSpace->agentConnectionId;
        $agentConnectionItemReference->providerItemId = (string)$driveExternalItem->providerItemId;
        return $agentConnectionItemReference;
    }

    /**
     * A bare provider id for the connection tools: the known mirror item of each space the call mounts that carries
     * it, with its reference (`external/<id>`) and connection. Only what the mirror knows; the provider is not asked.
     */
    public function findConnectionItemsOfProviderItem(string $providerItemId, AgentToolCallProvenance $callProvenance): AgentConnectionItemReferences
    {
        $agentConnectionItemReferences = new AgentConnectionItemReferences();
        $providerItemId = trim($providerItemId);
        if ($providerItemId === '') {
            return $agentConnectionItemReferences;
        }
        foreach ($this->buildMountsOfCall($callProvenance)->getElements() as $agentDriveMount) {
            $driveSpace = $this->requireSpaceOfMountKey($agentDriveMount->spaceKey);
            $driveExternalItem = $this->getContentService()->findItemByProviderId($driveSpace, $providerItemId);
            $driveExternalSpace = $this->getSpacesService()->findBindingOfSpace((int)$driveSpace->id);
            if ($driveExternalItem === null || $driveExternalSpace === null) {
                continue;
            }
            $agentConnectionItemReference = new AgentConnectionItemReference();
            $agentConnectionItemReference->agentConnectionId = (int)$driveExternalSpace->agentConnectionId;
            $agentConnectionItemReference->providerItemId = $providerItemId;
            $agentConnectionItemReference->reference = static::SPACE_KEY_PREFIX . $driveExternalItem->id;
            $agentConnectionItemReferences->add($agentConnectionItemReference);
        }
        return $agentConnectionItemReferences;
    }

    /**
     * A workspace path of an external mount (`drivespaces/Vertrieb`, `drivespaces/Vertrieb/Angebote`): the mount's
     * root or the folder or file at that path, as an item of its connection; null for a path of another store.
     */
    protected function resolveConnectionItemOfWorkspacePath(string $workspacePath, AgentToolCallProvenance $callProvenance): ?AgentConnectionItemReference
    {
        if (!str_starts_with($workspacePath, AgentDriveMount::MOUNTED_SPACES_FOLDER . '/')) {
            return null;
        }
        $externalMounts = $this->buildMountsOfCall($callProvenance);
        $isExternalPath = false;
        foreach ($externalMounts->getElements() as $externalMount) {
            $mountPrefix = rtrim($externalMount->getPathPrefix(), '/');
            if (mb_strtolower($workspacePath) === mb_strtolower($mountPrefix) || str_starts_with(mb_strtolower($workspacePath), mb_strtolower($mountPrefix) . '/')) {
                $isExternalPath = true;
                break;
            }
        }
        if (!$isExternalPath) {
            return null;
        }
        /** @var AgentDriveStoresService $agentDriveStoresService */
        $agentDriveStoresService = DDDService::instance()->getService(AgentDriveStoresService::class);
        $agentDrivePath = $agentDriveStoresService->resolveDrivePath($externalMounts, $workspacePath);
        $driveSpace = $this->requireSpaceOfPath($agentDrivePath);
        $spacesService = $this->getSpacesService();
        $driveExternalSpace = $spacesService->findBindingOfSpace((int)$driveSpace->id);
        if ($driveExternalSpace === null) {
            return null;
        }
        $providerItemId = trim($agentDrivePath->pathInMount, '/') === ''
            ? (string)$spacesService->findRootItemIdOfSpace($driveSpace)
            : (string)$this->resolveItem($driveSpace, $spacesService->requireReachOfSpace($driveSpace, $this->requireActingAccountId($callProvenance), $callProvenance), $agentDrivePath, $this->requireActingAccountId($callProvenance))->providerItemId;
        if ($providerItemId === '') {
            return null;
        }
        $agentConnectionItemReference = new AgentConnectionItemReference();
        $agentConnectionItemReference->agentConnectionId = (int)$driveExternalSpace->agentConnectionId;
        $agentConnectionItemReference->providerItemId = $providerItemId;
        return $agentConnectionItemReference;
    }

    /** @throws NotFoundException */
    protected function requireSpaceOfMountKey(string $spaceKey): DriveSpace
    {
        $agentDrivePath = new AgentDrivePath();
        $agentDrivePath->argument = $spaceKey;
        $agentDrivePath->agentDriveMount = new AgentDriveMount();
        $agentDrivePath->agentDriveMount->spaceKey = $spaceKey;
        return $this->requireSpaceOfPath($agentDrivePath);
    }

    /** The mirror item a path or an `external/<id>` reference of the space names */
    protected function resolveItem(DriveSpace $driveSpace, AgentConnectionDriveReach $driveReach, AgentDrivePath $agentDrivePath, int $accountId): DriveExternalItem
    {
        $contentService = $this->getContentService();
        if ($agentDrivePath->reference !== null) {
            if (preg_match('#^external/(\d+)$#', $agentDrivePath->reference, $referenceMatches) !== 1) {
                throw new NotFoundException(sprintf('"%s" is no reference of an external drive.', $agentDrivePath->reference));
            }
            $driveExternalItem = $contentService->findItemById($driveSpace, (int)$referenceMatches[1]);
            // a reference may be old: the provider's item now, proved inside the roots (moved out = gone for the agent)
            $driveExternalItem = $driveExternalItem !== null ? $contentService->refreshItem($driveSpace, $driveReach, $driveExternalItem, $accountId) : null;
            if ($driveExternalItem === null) {
                throw new NotFoundException(sprintf('%s is no longer in the released folders of this drive.', $agentDrivePath->reference));
            }
            return $driveExternalItem;
        }
        return $contentService->requireItemByPath($driveSpace, $driveReach, $agentDrivePath->pathInMount, $accountId);
    }

    protected function findActingAccountId(AgentToolCallProvenance $callProvenance): ?int
    {
        $authAccountId = AuthService::instance()->getAccount()?->id;
        return $callProvenance->getConversationOwnerAccountIdOrAuthAccountId($authAccountId !== null ? (int)$authAccountId : null);
    }

    protected function getAgentConnectionsService(): AgentConnectionsService
    {
        /** @var AgentConnectionsService $agentConnectionsService */
        $agentConnectionsService = DDDService::instance()->getService(AgentConnectionsService::class);
        return $agentConnectionsService;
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
}
