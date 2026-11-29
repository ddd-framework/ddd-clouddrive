<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\AI\External;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use Throwable;
use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Connections\AgentConnection;
use DDD\Domain\AI\Entities\Connections\AgentConnectionDriveRoot;
use DDD\Domain\AI\Entities\Connections\AgentConnectionPermission;
use DDD\Domain\AI\Entities\Connections\AgentConnections;
use DDD\Domain\AI\Entities\Connections\AgentConnectionsConfiguration;
use DDD\Domain\AI\Exceptions\Connections\AgentConnectionRefusedException;
use DDD\Domain\AI\Libs\Connections\AgentConnectionDriveReach;
use DDD\Domain\AI\Listeners\Connections\AgentConnectionDriveRootsChangedListener;
use DDD\Domain\AI\Services\Connections\Adapters\DriveAgentConnectionAdapter;
use DDD\Domain\AI\Services\Connections\Adapters\GoogleDocumentsAgentConnectionAdapter;
use DDD\Domain\AI\Services\Connections\AgentConnectionAdaptersService;
use DDD\Domain\AI\Services\Connections\AgentConnectionDriveReleasesService;
use DDD\Domain\AI\Services\Connections\AgentConnectionDriveScopeService;
use DDD\Domain\AI\Services\Connections\AgentConnectionDriveRootRulesService;
use DDD\Domain\AI\Services\Connections\AgentConnectionReach;
use DDD\Domain\AI\Services\Connections\AgentConnectionsService;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalSpace;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalSpaces;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpaces;
use DDD\Domain\CloudDrive\Services\DriveSpacesService;
use DDD\Infrastructure\Exceptions\ForbiddenException;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;

/**
 * EXTERNAL drive spaces: one space (spaceKind externalDrive, bound by a DriveExternalSpace row) per ACTIVE root of a drive connection (AgentConnections capability FILES). The space
 * is authorized only through its connection's access check (owner, or a release to a space the account belongs to,
 * the host's membership hook; fail closed) and the roots of that reach, never through the drive's own space rights.
 * When the roots of a connection change, its spaces are synced: a new root gets a space, a removed root's space stays
 * dormant (unreachable, kept with binding and mirror) and is reused when that root is released again.
 * A disconnected (REVOKED) connection's spaces are deleted with binding, mirror and renditions (our copies only).
 */
class ExternalDriveSpacesService extends Service implements AgentConnectionDriveRootsChangedListener
{
    /** @var int no quota of ours: the provider keeps the content; renditions count against this ceiling only */
    public const int EXTERNAL_QUOTA_BYTES = 1099511627776;

    public const int EXTERNAL_MAXIMUM_FILE_BYTES = 104857600;

    public function afterDriveRootsChanged(AgentConnection $agentConnection): void
    {
        $this->syncSpacesOfConnection($agentConnection);
    }

    /**
     * One space per (connection, root): an ACTIVE root without a space gets one; the space of a root that went (or of
     * a connection that is not usable) stays dormant and comes back unchanged when the root is released again. Returns
     * the spaces of the ACTIVE roots.
     */
    public function syncSpacesOfConnection(AgentConnection $agentConnection): DriveSpaces
    {
        /** @var AgentConnectionDriveReleasesService $agentConnectionDriveReleasesService */
        $agentConnectionDriveReleasesService = DDDService::instance()->getService(AgentConnectionDriveReleasesService::class);
        $rootNamesById = [];
        $ruleValues = [];
        foreach ($agentConnectionDriveReleasesService->findRootsOfConnection($agentConnection)->getElements() as $agentConnectionDriveRoot) {
            if ($agentConnectionDriveRoot->status !== AgentConnectionDriveRoot::STATUS_ACTIVE) {
                continue;
            }
            if (AgentConnectionDriveRootRulesService::isRuleRoot($agentConnectionDriveRoot)) {
                $ruleValues[] = (string)$agentConnectionDriveRoot->rootKind;
                continue;
            }
            $rootNamesById[(string)$agentConnectionDriveRoot->itemId] = (string)$agentConnectionDriveRoot->itemName;
        }
        // a rule root fans out: one space per item it stands for now (each shared drive; My Drive for WHOLE_ACCOUNT);
        // an item no longer listed leaves its space dormant like a removed root
        if ($ruleValues !== [] && $agentConnection->status !== AgentConnection::STATUS_REVOKED) {
            foreach ($this->getRootRulesService()->resolveRuleItems($agentConnection, $ruleValues)->getElements() as $ruleItem) {
                $rootNamesById[$ruleItem->itemId] ??= $ruleItem->name !== '' ? $ruleItem->name : $ruleItem->itemId;
            }
        }
        foreach ($agentConnection->getScopeBoundaryValues(AgentConnectionDriveScopeService::BOUNDARY_KIND_FOLDER) as $folderId) {
            $rootNamesById[$folderId] ??= $folderId;
        }
        $isUsable = $agentConnection->isUsable();
        $keptSpaces = DriveSpaces::newInstance();
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            foreach ($this->findBindingsOfConnection((int)$agentConnection->id)->getElements() as $driveExternalSpace) {
                $rootId = (string)$driveExternalSpace->externalRootItemId;
                $driveSpace = $this->getDriveSpacesService()->find((int)$driveExternalSpace->driveSpaceId, false);
                if (!$driveSpace instanceof DriveSpace) {
                    $driveExternalSpace->delete();
                    continue;
                }
                if ($agentConnection->status === AgentConnection::STATUS_REVOKED) {
                    // disconnected for good: its spaces go with binding, mirror and renditions (our rows only;
                    // nothing at the provider is touched)
                    $driveSpace->delete();
                    continue;
                }
                if (!$isUsable || !isset($rootNamesById[$rootId])) {
                    // dormant, not deleted: one space per (connection, root) for good, so a root released again gets
                    // the same space back (deep links, mirror). Unreachable meanwhile: listing and every access check
                    // the root against the roots of the reach.
                    continue;
                }
                $driveSpace->title = $this->buildSpaceTitle($agentConnection, $rootNamesById[$rootId], count($rootNamesById));
                $driveSpace->updatePartialIgnoringRights('title');
                $keptSpaces->add($driveSpace);
                unset($rootNamesById[$rootId]);
            }
            if ($isUsable) {
                foreach ($rootNamesById as $rootId => $rootName) {
                    $spaceTitle = $this->buildSpaceTitle($agentConnection, (string)$rootName, count($rootNamesById) + $keptSpaces->count());
                    // ObjectSet::add() takes its elements by reference: a variable, never a call
                    $boundSpace = $this->createBoundSpace($agentConnection, (string)$rootId, $spaceTitle);
                    $keptSpaces->add($boundSpace);
                }
            }
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
        return $keptSpaces;
    }

    /**
     * A new EXTERNAL space and its binding in one transaction: a space without its binding would be an internal space
     * nobody reaches, a binding without its space points nowhere. Called with the rights restrictions switched off.
     */
    protected function createBoundSpace(AgentConnection $agentConnection, string $rootId, string $spaceTitle): DriveSpace
    {
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $connection->beginTransaction();
        try {
            $driveSpace = DriveSpace::newInstance();
            $driveSpace->spaceKind = DriveSpace::EXTERNAL_SPACE_KIND;
            $driveSpace->audience = DriveSpace::AUDIENCE_INTERNAL;
            $driveSpace->title = $spaceTitle;
            $driveSpace->quotaBytes = static::EXTERNAL_QUOTA_BYTES;
            $driveSpace->maxFileSizeBytes = static::EXTERNAL_MAXIMUM_FILE_BYTES;
            /** @var DriveSpace $storedSpace */
            $storedSpace = $driveSpace->update();
            $driveExternalSpace = DriveExternalSpace::newInstance();
            $driveExternalSpace->driveSpaceId = (int)$storedSpace->id;
            $driveExternalSpace->agentConnectionId = (int)$agentConnection->id;
            $driveExternalSpace->externalRootItemId = $rootId;
            $driveExternalSpace->update();
            $connection->commit();
        } catch (Throwable $throwable) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $throwable;
        }
        return $storedSpace;
    }

    /**
     * The EXTERNAL spaces the account reaches with a reach (a call: its space and conversation): its usable drive
     * connections there (own connections where nobody else reads, releases to that space), their roots of that reach. Nothing while AgentConnections is off.
     * `$onlyProvider` keeps the connections of one provider (an eval run: FAKE only).
     */
    public function findReachableSpacesOfAccount(int $accountId, AgentConnectionReach $agentConnectionReach, ?string $onlyProvider = null): DriveSpaces
    {
        if (!AgentConnectionsConfiguration::current()->isEnabled()) {
            return DriveSpaces::newInstance();
        }
        $usableConnections = $this->getAgentConnectionsService()->findUsableConnectionsOfAccount($accountId, $agentConnectionReach);
        return $this->findSpacesOfConnections($usableConnections, $accountId, $agentConnectionReach, $onlyProvider);
    }

    /**
     * The EXTERNAL spaces a person's list shows ({@see AgentConnectionsService::findListedConnectionsOfAccount()}):
     * those of {@see findReachableSpacesOfAccount()} and also the places of a connection in ERROR, listed with its
     * state (nothing of them is read). Only for lists: the agent and every read ask
     * {@see findReachableSpacesOfAccount()}.
     */
    public function findListedSpacesOfAccount(int $accountId, AgentConnectionReach $agentConnectionReach): DriveSpaces
    {
        if (!AgentConnectionsConfiguration::current()->isEnabled()) {
            return DriveSpaces::newInstance();
        }
        $listedConnections = $this->getAgentConnectionsService()->findListedConnectionsOfAccount($accountId, $agentConnectionReach);
        return $this->findSpacesOfConnections($listedConnections, $accountId, $agentConnectionReach, null);
    }

    /** The spaces of the roots `$agentConnections` allow the account with the reach (see {@see findReachableSpacesOfAccount()}) */
    protected function findSpacesOfConnections(AgentConnections $agentConnections, int $accountId, AgentConnectionReach $agentConnectionReach, ?string $onlyProvider): DriveSpaces
    {
        $reachableSpaces = DriveSpaces::newInstance();
        foreach ($agentConnections->getElements() as $agentConnection) {
            if ($onlyProvider !== null && (string)$agentConnection->provider !== $onlyProvider) {
                continue;
            }
            $this->syncRuleSpacesIfStale($agentConnection);
            // a view across the member spaces asks per root: the release that holds a root decides it, so the roots
            // of a second release (another space, other roots) are not lost behind the release with the higher level
            $allowedRootIds = $agentConnectionReach->acrossMemberSpaces ? [] : $this->findAllowedRootIds($agentConnection, $accountId, $agentConnectionReach);
            if ($allowedRootIds === null) {
                continue;
            }
            DDDService::instance()->deactivateEntityRightsRestrictions();
            try {
                foreach ($this->findBindingsOfConnection((int)$agentConnection->id)->getElements() as $driveExternalSpace) {
                    $rootItemId = (string)$driveExternalSpace->externalRootItemId;
                    $rootIdsOfReach = $agentConnectionReach->acrossMemberSpaces
                        ? $this->findAllowedRootIds($agentConnection, $accountId, $agentConnectionReach->withDriveRoot($rootItemId))
                        : $allowedRootIds;
                    if ($rootIdsOfReach === null || !in_array($rootItemId, $rootIdsOfReach, true)) {
                        continue;
                    }
                    $driveSpace = $this->getDriveSpacesService()->find((int)$driveExternalSpace->driveSpaceId, false);
                    if ($driveSpace instanceof DriveSpace) {
                        $reachableSpaces->add($driveSpace);
                    }
                }
            } finally {
                DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
            }
        }
        return $reachableSpaces;
    }

    /**
     * The reach of an EXTERNAL space for an account in an agent space: its connection, the account's access (owner,
     * or a release to that agent space), the adapters. Refused when AgentConnections is off, the connection is not
     * usable, the account does not reach it there, its FILES level is OFF, or the space's root is outside the roots
     * of that reach.
     *
     * @throws ForbiddenException
     */
    public function requireReachOfSpace(DriveSpace $driveSpace, int $accountId, ?AgentToolCallProvenance $callProvenance): AgentConnectionDriveReach
    {
        return $this->requireReachOfSpaceThroughReach($driveSpace, $accountId, $callProvenance, false);
    }

    /**
     * The reach of an EXTERNAL space for a person in a management screen (the file manager; never a tool call): the
     * same checks as {@see requireReachOfSpace()} with the person's reach for THIS space's root
     * ({@see AgentConnectionReach::ofPerson()}: the owner, or a release — to a space the account is a member of —
     * whose roots hold the root, so level and roots come from the same release). The drive reach carries that reach;
     * every provider call built from it is checked with it.
     *
     * @throws ForbiddenException
     */
    public function requireReachOfSpaceForPerson(DriveSpace $driveSpace, int $accountId): AgentConnectionDriveReach
    {
        return $this->requireReachOfSpaceThroughReach($driveSpace, $accountId, null, true);
    }

    /**
     * The checks both ways share: `$isPersonRequest` false = the reach of the tool call, true = the person's reach
     * for the space's root.
     *
     * @throws ForbiddenException
     */
    protected function requireReachOfSpaceThroughReach(DriveSpace $driveSpace, int $accountId, ?AgentToolCallProvenance $callProvenance, bool $isPersonRequest): AgentConnectionDriveReach
    {
        if (!AgentConnectionsConfiguration::current()->isEnabled()) {
            throw new ForbiddenException('External drives are not available.');
        }
        $driveExternalSpace = $driveSpace->isExternal() ? $this->findBindingOfSpace((int)$driveSpace->id) : null;
        if ($driveExternalSpace === null) {
            throw new ForbiddenException('This space is no external drive.');
        }
        $agentConnectionsService = $this->getAgentConnectionsService();
        $agentConnection = $agentConnectionsService->findIgnoringRights((int)$driveExternalSpace->agentConnectionId);
        if (!$agentConnection instanceof AgentConnection || !$agentConnection->isUsable()) {
            throw new ForbiddenException('The drive connection of this space is not usable (disconnected, expired or paused).');
        }
        $this->syncRuleSpacesIfStale($agentConnection);
        $agentConnectionReach = $isPersonRequest
            ? AgentConnectionReach::ofPerson((string)$driveExternalSpace->externalRootItemId)
            : AgentConnectionReach::ofCall($callProvenance);
        $allowedRootIds = $this->findAllowedRootIds($agentConnection, $accountId, $agentConnectionReach);
        if ($allowedRootIds === null) {
            throw new ForbiddenException('This external drive is not released for you here.');
        }
        if (!in_array((string)$driveExternalSpace->externalRootItemId, $allowedRootIds, true)) {
            throw new ForbiddenException('This folder of the external drive is not released for you.');
        }
        /** @var AgentConnectionAdaptersService $agentConnectionAdaptersService */
        $agentConnectionAdaptersService = DDDService::instance()->getService(AgentConnectionAdaptersService::class);
        $adapter = $agentConnectionAdaptersService->getAdapterOfConnection($agentConnection);
        if (!$adapter instanceof DriveAgentConnectionAdapter || !$adapter instanceof GoogleDocumentsAgentConnectionAdapter) {
            throw new AgentConnectionRefusedException("The connection \"{$agentConnection->getLabel()}\" is no drive.");
        }
        $agentConnectionAccess = $agentConnectionsService->getAccessOfAccount($agentConnection, $accountId, $agentConnectionReach, AgentConnectionPermission::CAPABILITY_FILES);
        if ($agentConnectionAccess === null) {
            throw new ForbiddenException('This external drive is not released for you here.');
        }
        return new AgentConnectionDriveReach($agentConnection, $agentConnectionAccess, $adapter, $adapter, $callProvenance, $isPersonRequest ? $agentConnectionReach : null);
    }

    /** The provider's root of an EXTERNAL space (null for a space of our own) */
    public function findRootItemIdOfSpace(DriveSpace $driveSpace): ?string
    {
        if (!$driveSpace->isExternal()) {
            return null;
        }
        $driveExternalSpace = $this->findBindingOfSpace((int)$driveSpace->id);
        return $driveExternalSpace?->externalRootItemId;
    }

    /** The mount name of a space: the connection's name (and the root's when the connection has several), filesystem-safe */
    public function buildMountName(DriveSpace $driveSpace): string
    {
        $mountName = preg_replace('/[^A-Za-z0-9._-]+/', '-', (string)$driveSpace->title) ?? '';
        $mountName = trim($mountName, '-.');
        return ($mountName !== '' ? mb_substr($mountName, 0, 60) : 'external') . '-' . (int)$driveSpace->id;
    }

    public function findBindingsOfConnection(int $agentConnectionId): DriveExternalSpaces
    {
        $repository = DriveExternalSpaces::getRepoClassInstance();
        $alias = $repository::getBaseModelAlias();
        $queryBuilder = $repository::createQueryBuilder(true);
        $queryBuilder->andWhere("{$alias}.agentConnectionId = :agentConnectionId")->setParameter('agentConnectionId', $agentConnectionId);
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            $driveExternalSpaces = $repository->find($queryBuilder, false);
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
        return $driveExternalSpaces instanceof DriveExternalSpaces ? $driveExternalSpaces : DriveExternalSpaces::newInstance();
    }

    public function findBindingOfSpace(int $driveSpaceId): ?DriveExternalSpace
    {
        $repository = DriveExternalSpaces::getRepoClassInstance();
        $alias = $repository::getBaseModelAlias();
        $queryBuilder = $repository::createQueryBuilder(true);
        $queryBuilder->andWhere("{$alias}.driveSpaceId = :driveSpaceId")->setParameter('driveSpaceId', $driveSpaceId)->setMaxResults(1);
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            $driveExternalSpaces = $repository->find($queryBuilder, false);
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
        $driveExternalSpace = $driveExternalSpaces?->first();
        return $driveExternalSpace instanceof DriveExternalSpace ? $driveExternalSpace : null;
    }

    /**
     * The roots of the connection's FILES reach for the account in that reach; null when the account does not reach
     * the connection there or its FILES level is OFF.
     *
     * @return string[]|null
     */
    protected function findAllowedRootIds(AgentConnection $agentConnection, int $accountId, AgentConnectionReach $agentConnectionReach): ?array
    {
        $agentConnectionsService = $this->getAgentConnectionsService();
        $agentConnectionAccess = $agentConnectionsService->getAccessOfAccount($agentConnection, $accountId, $agentConnectionReach, AgentConnectionPermission::CAPABILITY_FILES);
        if ($agentConnectionAccess === null
            || $agentConnectionsService->getEffectiveLevel($agentConnection, AgentConnectionPermission::CAPABILITY_FILES, $accountId, $agentConnectionReach) === AgentConnectionPermission::LEVEL_OFF) {
            return null;
        }
        return $agentConnectionAccess->getAllowedBoundaryValues($agentConnection, AgentConnectionDriveScopeService::BOUNDARY_KIND_FOLDER) ?? [];
    }

    /**
     * A connection with a rule root follows the provider: when this process has no resolution of its rules yet (a new
     * worker) or an old one, its spaces are synced first, so a new shared drive gets its space and a gone one turns
     * dormant before a space list or an access is answered. Nothing for a connection without a rule root.
     */
    public function syncRuleSpacesIfStale(AgentConnection $agentConnection): void
    {
        /** @var AgentConnectionDriveReleasesService $agentConnectionDriveReleasesService */
        $agentConnectionDriveReleasesService = DDDService::instance()->getService(AgentConnectionDriveReleasesService::class);
        $ruleValues = [];
        foreach ($agentConnectionDriveReleasesService->findRootsOfConnection($agentConnection)->getElements() as $agentConnectionDriveRoot) {
            if ($agentConnectionDriveRoot->status === AgentConnectionDriveRoot::STATUS_ACTIVE && AgentConnectionDriveRootRulesService::isRuleRoot($agentConnectionDriveRoot)) {
                $ruleValues[] = (string)$agentConnectionDriveRoot->rootKind;
            }
        }
        if ($ruleValues === [] || !$this->getRootRulesService()->isResolutionStale($agentConnection, $ruleValues)) {
            return;
        }
        $this->getRootRulesService()->forgetResolutions($agentConnection);
        $this->syncSpacesOfConnection($agentConnection);
    }

    protected function getRootRulesService(): AgentConnectionDriveRootRulesService
    {
        /** @var AgentConnectionDriveRootRulesService $agentConnectionDriveRootRulesService */
        $agentConnectionDriveRootRulesService = DDDService::instance()->getService(AgentConnectionDriveRootRulesService::class);
        return $agentConnectionDriveRootRulesService;
    }

    protected function getDriveSpacesService(): DriveSpacesService
    {
        /** @var DriveSpacesService $driveSpacesService */
        $driveSpacesService = DDDService::instance()->getService(DriveSpacesService::class);
        return $driveSpacesService;
    }

    protected function buildSpaceTitle(AgentConnection $agentConnection, string $rootName, int $rootCount): string
    {
        $connectionName = $agentConnection->getLabel();
        return mb_substr($rootCount > 1 ? $connectionName . ' · ' . $rootName : $connectionName, 0, 255);
    }

    protected function getAgentConnectionsService(): AgentConnectionsService
    {
        /** @var AgentConnectionsService $agentConnectionsService */
        $agentConnectionsService = DDDService::instance()->getService(AgentConnectionsService::class);
        return $agentConnectionsService;
    }
}
