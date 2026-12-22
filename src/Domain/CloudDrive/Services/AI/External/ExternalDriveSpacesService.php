<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\AI\External;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Repo\DB\External\DBDriveExternalItemModel;
use DDD\Domain\CloudDrive\Repo\DB\External\DBDriveExternalRenditionModel;
use DDD\Domain\CloudDrive\Repo\DB\External\DBDriveExternalSpaceModel;
use DDD\Domain\CloudDrive\Services\Outbox\DriveHostTransactionsService;
use DDD\Domain\CloudDrive\Services\Outbox\DriveOutboxService;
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
use DDD\Infrastructure\Exceptions\ForbiddenException;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;

/**
 * EXTERNAL drive spaces: one space (spaceKind externalDrive, bound by a DriveExternalSpace row) per ACTIVE root of a drive connection (AgentConnections capability FILES). The space
 * is authorized only through its connection's access check (owner, or a release to a space the account belongs to,
 * the host's membership hook; fail closed) and the roots of that reach, never through the drive's own space rights.
 * When the roots of a connection change, its spaces are synced: a new root gets a space, a removed root's space stays
 * dormant (unreachable, kept with binding and mirror) and is reused when that root is released again.
 * A disconnected (REVOKED) connection's spaces are revoked: binding, mirror and renditions go in the host's transaction,
 * the space with its blobs by K8 through the outbox (our copies only). The spaces live in the drive service under the
 * key `external:<agentConnectionId>:<rootItemId>` and are reached only as SYSTEM ({@see ExternalDriveBlobsService}).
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
     * the spaces of the ACTIVE roots. A REVOKED connection's spaces are revoked ({@see revokeSpace()}).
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
        // a rule root fans out: one space per item it stands for now (each shared drive; My Drive for WHOLE_ACCOUNT and MY_DRIVE);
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
        // the number of places, once: the loop below forgets the roots it handled, so a count inside it shrinks and
        // dropped the root's name from the title of the connection's last place
        $rootCount = count($rootNamesById);
        $keptSpaces = DriveSpaces::newInstance();
        $driveExternalSpaces = $this->findBindingsOfConnection((int)$agentConnection->id);
        $spacesById = $this->findSpacesOfBindings($driveExternalSpaces);
        foreach ($driveExternalSpaces->getElements() as $driveExternalSpace) {
            $rootId = (string)$driveExternalSpace->externalRootItemId;
            // only the space the binding stands for: an id the service gave to another space (a new service database)
            // is never renamed, used or erased ({@see self::findSpacesOfBindings()})
            $driveSpace = $spacesById[(int)$driveExternalSpace->driveSpaceId] ?? null;
            if ($agentConnection->status === AgentConnection::STATUS_REVOKED) {
                // disconnected for good: binding, mirror and renditions go here, the space and its blobs in the
                // service by K8 through the outbox (nothing at the provider is touched); a binding whose id names
                // no space of its own loses only its host rows
                if ($driveSpace instanceof DriveSpace) {
                    $this->revokeSpace($driveExternalSpace);
                } else {
                    $this->deleteMirrorOfSpace((int)$driveExternalSpace->driveSpaceId);
                }
                continue;
            }
            if (!$driveSpace instanceof DriveSpace) {
                // the service has no such space any more (erased) or the id names another space: the binding and its
                // mirror point nowhere; the root, still released, gets its own space again below
                $this->deleteMirrorOfSpace((int)$driveExternalSpace->driveSpaceId);
                continue;
            }
            if (!$isUsable || !isset($rootNamesById[$rootId])) {
                // dormant, not deleted: one space per (connection, root) for good, so a root released again gets
                // the same space back (deep links, mirror). Unreachable meanwhile: listing and every access check
                // the root against the roots of the reach.
                continue;
            }
            $spaceTitle = $this->buildSpaceTitle($agentConnection, $rootNamesById[$rootId], $rootCount);
            if ((string)$driveSpace->title !== $spaceTitle) {
                $driveSpace = $this->getExternalDriveBlobsService()->updateSpaceTitle((int)$driveSpace->id, $spaceTitle);
            }
            $keptSpaces->add($driveSpace);
            unset($rootNamesById[$rootId]);
        }
        if ($isUsable) {
            foreach ($rootNamesById as $rootId => $rootName) {
                $spaceTitle = $this->buildSpaceTitle($agentConnection, (string)$rootName, $rootCount);
                // ObjectSet::add() takes its elements by reference: a variable, never a call
                $boundSpace = $this->createBoundSpace($agentConnection, (string)$rootId, $spaceTitle);
                $keptSpaces->add($boundSpace);
            }
        }
        return $keptSpaces;
    }

    /**
     * A new EXTERNAL space and its binding: K1 with the key `external:<agentConnectionId>:<rootItemId>` (idempotent
     * by key), then the binding row in the host's transaction. A crash between the two repeats K1 and finds the
     * space; a binding that exists already is kept.
     */
    public function createBoundSpace(AgentConnection $agentConnection, string $rootId, string $spaceTitle): DriveSpace
    {
        $driveSpace = $this->getExternalDriveBlobsService()->ensureSpace(
            ExternalDriveBlobsService::buildSpaceKey((int)$agentConnection->id, $rootId),
            $spaceTitle,
            static::EXTERNAL_QUOTA_BYTES,
            static::EXTERNAL_MAXIMUM_FILE_BYTES
        );
        if ((string)$driveSpace->title !== $spaceTitle) {
            // the key's space existed (a root released again after its binding went): the title of now
            $driveSpace = $this->getExternalDriveBlobsService()->updateSpaceTitle((int)$driveSpace->id, $spaceTitle);
        }
        $this->getDriveHostTransactionsService()->runInTransaction($this->bindSpaceOnce(...), (int)$driveSpace->id, (int)$agentConnection->id, $rootId);
        return $driveSpace;
    }

    /** The binding of a space to its connection and root, unless it has one (inside the host transaction) */
    protected function bindSpaceOnce(int $driveSpaceId, int $agentConnectionId, string $rootId): void
    {
        $existingBinding = $this->findBindingOfSpace($driveSpaceId);
        if ($existingBinding !== null) {
            if ((int)$existingBinding->agentConnectionId === $agentConnectionId && (string)$existingBinding->externalRootItemId === $rootId) {
                return;
            }
            // a stale binding of another connection or root holds the id the service gave this root's space: its
            // host rows go (no erase: the space is this root's now), then this root is bound
            $this->deleteMirrorOfSpace($driveSpaceId);
        }
        $driveExternalSpace = DriveExternalSpace::newInstance();
        $driveExternalSpace->driveSpaceId = $driveSpaceId;
        $driveExternalSpace->agentConnectionId = $agentConnectionId;
        $driveExternalSpace->externalRootItemId = $rootId;
        $this->storeBinding($driveExternalSpace);
    }

    /**
     * Revoke of one space: its binding, mirror items and renditions are deleted in the host's
     * transaction and the erase of the space (K8: rows, blobs, objects; writes SPACE_ERASED) goes into the outbox in
     * that same transaction, retried with one operation key until the service took it.
     */
    public function revokeSpace(DriveExternalSpace $driveExternalSpace): void
    {
        $driveSpaceId = (int)$driveExternalSpace->driveSpaceId;
        $this->getDriveHostTransactionsService()->runInTransaction($this->revokeSpaceInTransaction(...), $driveSpaceId);
    }

    /** The mirror rows go and the erase goes into the outbox, in one host transaction */
    protected function revokeSpaceInTransaction(int $driveSpaceId): void
    {
        $driveExternalSpace = $this->findBindingOfSpace($driveSpaceId);
        $this->deleteMirrorOfSpace($driveSpaceId);
        if ($driveExternalSpace === null) {
            return;
        }
        // the erase names the key of the binding's space: a service that holds another space under that id refuses it
        $this->getDriveOutboxService()->enqueueSpaceEraseOfKey(
            $driveSpaceId,
            ExternalDriveBlobsService::buildSpaceKey((int)$driveExternalSpace->agentConnectionId, (string)$driveExternalSpace->externalRootItemId),
            ExternalDriveBlobsService::SYSTEM_JOB
        );
    }

    /**
     * The host rows of an EXTERNAL space: renditions, mirror items, binding (no foreign key cascades them; repeatable:
     * rows already gone are fine). Also run by the feed consumer on SPACE_ERASED.
     */
    public function deleteMirrorOfSpace(int $driveSpaceId): void
    {
        $entityManager = EntityManagerFactory::getInstance();
        $itemIds = array_map('intval', array_column($entityManager->createQueryBuilder()
            ->select('item.id')->from(DBDriveExternalItemModel::class, 'item')
            ->where('item.driveSpaceId = :driveSpaceId')->setParameter('driveSpaceId', $driveSpaceId)
            ->getQuery()->getArrayResult(), 'id'));
        foreach (array_chunk($itemIds, 1000) as $itemIdsChunk) {
            $entityManager->createQueryBuilder()->delete(DBDriveExternalRenditionModel::class, 'rendition')
                ->where('rendition.driveExternalItemId IN (:itemIds)')->setParameter('itemIds', $itemIdsChunk)
                ->getQuery()->execute();
        }
        $entityManager->createQueryBuilder()->delete(DBDriveExternalItemModel::class, 'item')
            ->where('item.driveSpaceId = :driveSpaceId')->setParameter('driveSpaceId', $driveSpaceId)
            ->getQuery()->execute();
        $entityManager->createQueryBuilder()->delete(DBDriveExternalSpaceModel::class, 'binding')
            ->where('binding.driveSpaceId = :driveSpaceId')->setParameter('driveSpaceId', $driveSpaceId)
            ->getQuery()->execute();
    }

    /**
     * The spaces of bindings, by id, in one call (K5): only a space that IS the binding's space
     * ({@see self::isSpaceOfBinding()}); an id the service gave to another space is left out like an erased one
     *
     * @return array<int, DriveSpace>
     */
    protected function findSpacesOfBindings(DriveExternalSpaces $driveExternalSpaces): array
    {
        $driveSpaceIds = [];
        $bindingsBySpaceId = [];
        foreach ($driveExternalSpaces->getElements() as $driveExternalSpace) {
            $driveSpaceIds[] = (int)$driveExternalSpace->driveSpaceId;
            $bindingsBySpaceId[(int)$driveExternalSpace->driveSpaceId] = $driveExternalSpace;
        }
        $spacesById = [];
        foreach ($this->getExternalDriveBlobsService()->findSpacesByIds($driveSpaceIds)->getElements() as $driveSpace) {
            $driveExternalSpace = $bindingsBySpaceId[(int)$driveSpace->id] ?? null;
            if ($driveExternalSpace !== null && static::isSpaceOfBinding($driveSpace, $driveExternalSpace)) {
                $spacesById[(int)$driveSpace->id] = $driveSpace;
            }
        }
        return $spacesById;
    }

    /**
     * Whether a space of the service is the space a binding stands for: an EXTERNAL space whose key is
     * `external:<agentConnectionId>:<rootItemId>` of the binding (a service that sends no key: the kind alone). An id
     * reused for an own drive or another connection's root is not.
     */
    public static function isSpaceOfBinding(DriveSpace $driveSpace, DriveExternalSpace $driveExternalSpace): bool
    {
        if (!$driveSpace->isExternal()) {
            return false;
        }
        $spaceKey = $driveSpace->spaceKey;
        return $spaceKey === null || $spaceKey === ''
            || $spaceKey === ExternalDriveBlobsService::buildSpaceKey((int)$driveExternalSpace->agentConnectionId, (string)$driveExternalSpace->externalRootItemId);
    }

    protected function storeBinding(DriveExternalSpace $driveExternalSpace): void
    {
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            $driveExternalSpace->update();
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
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
     * The account's own drive connections a call leaves out because its conversation is read by others (visibility
     * "Only for me"): usable for the account outside that conversation, not in it, and holding at least one place.
     * Empty for a reach without a conversation.
     */
    public function findOwnConnectionsLeftOutOfConversation(int $accountId, AgentConnectionReach $agentConnectionReach, ?string $onlyProvider = null): AgentConnections
    {
        $leftOutConnections = AgentConnections::newInstance();
        if ($agentConnectionReach->aIConversationId === null || !AgentConnectionsConfiguration::current()->isEnabled()) {
            return $leftOutConnections;
        }
        $agentConnectionsService = $this->getAgentConnectionsService();
        $reachOutsideConversation = AgentConnectionReach::inSpace($agentConnectionReach->agentSpaceId);
        $usableInConversationIds = [];
        foreach ($agentConnectionsService->findUsableConnectionsOfAccount($accountId, $agentConnectionReach)->getElements() as $agentConnection) {
            $usableInConversationIds[(int)$agentConnection->id] = true;
        }
        foreach ($agentConnectionsService->findUsableConnectionsOfAccount($accountId, $reachOutsideConversation)->getElements() as $agentConnection) {
            if (isset($usableInConversationIds[(int)$agentConnection->id]) || (int)$agentConnection->accountId !== $accountId || $agentConnection->isAgentOwned()) {
                continue;
            }
            $singleConnection = AgentConnections::newInstance();
            $singleConnection->add($agentConnection);
            if ($this->findSpacesOfConnections($singleConnection, $accountId, $reachOutsideConversation, $onlyProvider)->count() > 0) {
                $leftOutConnections->add($agentConnection);
            }
        }
        return $leftOutConnections;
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
            $driveExternalSpaces = $this->findBindingsOfConnection((int)$agentConnection->id);
            $reachedBindings = DriveExternalSpaces::newInstance();
            foreach ($driveExternalSpaces->getElements() as $driveExternalSpace) {
                $rootItemId = (string)$driveExternalSpace->externalRootItemId;
                $rootIdsOfReach = $agentConnectionReach->acrossMemberSpaces
                    ? $this->findAllowedRootIds($agentConnection, $accountId, $agentConnectionReach->withDriveRoot($rootItemId))
                    : $allowedRootIds;
                if ($rootIdsOfReach !== null && in_array($rootItemId, $rootIdsOfReach, true)) {
                    $reachedBindings->add($driveExternalSpace);
                }
            }
            foreach ($this->findSpacesOfBindings($reachedBindings) as $driveSpace) {
                $reachableSpaces->add($driveSpace);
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
        $agentConnectionReach = $isPersonRequest
            ? AgentConnectionReach::ofPerson((string)($this->findBindingOfSpace((int)$driveSpace->id)?->externalRootItemId ?? ''))
            : AgentConnectionReach::ofCall($callProvenance);
        return $this->requireReachOfSpaceWithConnectionReach($driveSpace, $accountId, $callProvenance, $agentConnectionReach, $isPersonRequest);
    }

    /**
     * The reach of an EXTERNAL space for a person who views a file of a conversation of `$agentSpaceId` (a file card
     * in that conversation, never a tool call): only the account's own connection or a release to THAT agent space —
     * of which the account must be a member — whose roots hold the space's root count. A root restricted to agent
     * spaces is so read under the release the conversation's space has, never under another space's.
     *
     * @throws ForbiddenException
     */
    public function requireReachOfSpaceForPersonInAgentSpace(DriveSpace $driveSpace, int $accountId, int $agentSpaceId): AgentConnectionDriveReach
    {
        $rootItemId = (string)($this->findBindingOfSpace((int)$driveSpace->id)?->externalRootItemId ?? '');
        return $this->requireReachOfSpaceWithConnectionReach($driveSpace, $accountId, null, AgentConnectionReach::inSpace($agentSpaceId)->withDriveRoot($rootItemId), true);
    }

    /**
     * The checks of every reach of an EXTERNAL space with the connection reach the caller chose: `$keepsReach` true (a
     * person's request) keeps it on the drive reach, so every provider call built from it is checked with it.
     *
     * @throws ForbiddenException
     */
    protected function requireReachOfSpaceWithConnectionReach(
        DriveSpace $driveSpace,
        int $accountId,
        ?AgentToolCallProvenance $callProvenance,
        AgentConnectionReach $agentConnectionReach,
        bool $keepsReach
    ): AgentConnectionDriveReach {
        if (!AgentConnectionsConfiguration::current()->isEnabled()) {
            throw new ForbiddenException('External drives are not available.');
        }
        $driveExternalSpace = $this->findBindingOfDriveSpace($driveSpace);
        if ($driveExternalSpace === null) {
            throw new ForbiddenException('This space is no external drive.');
        }
        $agentConnectionsService = $this->getAgentConnectionsService();
        $agentConnection = $agentConnectionsService->findIgnoringRights((int)$driveExternalSpace->agentConnectionId);
        if (!$agentConnection instanceof AgentConnection || !$agentConnection->isUsable()) {
            throw new ForbiddenException('The drive connection of this space is not usable (disconnected, expired or paused).');
        }
        $this->syncRuleSpacesIfStale($agentConnection);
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
        return new AgentConnectionDriveReach($agentConnection, $agentConnectionAccess, $adapter, $adapter, $callProvenance, $keepsReach ? $agentConnectionReach : null);
    }

    /** The provider's root of an EXTERNAL space (null for a space of our own) */
    public function findRootItemIdOfSpace(DriveSpace $driveSpace): ?string
    {
        return $this->findBindingOfDriveSpace($driveSpace)?->externalRootItemId;
    }

    /**
     * The binding of a space of the service, only when the space IS the binding's ({@see self::isSpaceOfBinding()}):
     * null for a space of our own and for a space whose id a stale binding still names
     */
    public function findBindingOfDriveSpace(DriveSpace $driveSpace): ?DriveExternalSpace
    {
        if (!$driveSpace->isExternal()) {
            return null;
        }
        $driveExternalSpace = $this->findBindingOfSpace((int)$driveSpace->id);
        return $driveExternalSpace !== null && static::isSpaceOfBinding($driveSpace, $driveExternalSpace) ? $driveExternalSpace : null;
    }

    /**
     * The binding of a space id whose space the service still holds as the binding's: the space is read (K5) and
     * checked ({@see self::findBindingOfDriveSpace()}); null without a binding or for another space under the id
     */
    public function findCheckedBindingOfSpaceId(int $driveSpaceId): ?DriveExternalSpace
    {
        if ($this->findBindingOfSpace($driveSpaceId) === null) {
            return null;
        }
        $driveSpace = $this->getExternalDriveBlobsService()->findSpace($driveSpaceId);
        return $driveSpace !== null ? $this->findBindingOfDriveSpace($driveSpace) : null;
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

    /**
     * The ids of the connections that have bindings, ascending (a repair over all of them)
     *
     * @return int[]
     */
    public function findConnectionIdsWithBindings(): array
    {
        $repository = DriveExternalSpaces::getRepoClassInstance();
        $alias = $repository::getBaseModelAlias();
        $queryBuilder = $repository::createQueryBuilder(true);
        $queryBuilder->select("DISTINCT {$alias}.agentConnectionId AS agentConnectionId")->orderBy("{$alias}.agentConnectionId", 'ASC');
        return array_values(array_map('intval', array_column($queryBuilder->getQuery()->getArrayResult(), 'agentConnectionId')));
    }

    /**
     * The bindings of a connection whose space the service no longer holds as theirs: erased, or its id given to
     * another space ({@see self::isSpaceOfBinding()}). A sync of the connection deletes them and binds each root that is
     * still released to its own space again ({@see self::syncSpacesOfConnection()}).
     */
    public function findStaleBindingsOfConnection(int $agentConnectionId): DriveExternalSpaces
    {
        $driveExternalSpaces = $this->findBindingsOfConnection($agentConnectionId);
        $spacesById = $this->findSpacesOfBindings($driveExternalSpaces);
        $staleBindings = DriveExternalSpaces::newInstance();
        foreach ($driveExternalSpaces->getElements() as $driveExternalSpace) {
            if (!isset($spacesById[(int)$driveExternalSpace->driveSpaceId])) {
                $staleBindings->add($driveExternalSpace);
            }
        }
        return $staleBindings;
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
     * The effective FILES level of the account for an EXTERNAL space in that reach (AgentConnectionPermission::LEVEL_*);
     * null when the space is no external drive, its connection is not usable or the account does not reach it there.
     */
    public function findFilesLevelOfSpace(int $driveSpaceId, int $accountId, AgentConnectionReach $agentConnectionReach): ?string
    {
        $driveExternalSpace = $this->findCheckedBindingOfSpaceId($driveSpaceId);
        if ($driveExternalSpace === null) {
            return null;
        }
        $agentConnectionsService = $this->getAgentConnectionsService();
        $agentConnection = $agentConnectionsService->findIgnoringRights((int)$driveExternalSpace->agentConnectionId);
        if (!$agentConnection instanceof AgentConnection || !$agentConnection->isUsable()) {
            return null;
        }
        if ($agentConnectionsService->getAccessOfAccount($agentConnection, $accountId, $agentConnectionReach, AgentConnectionPermission::CAPABILITY_FILES) === null) {
            return null;
        }
        return $agentConnectionsService->getEffectiveLevel($agentConnection, AgentConnectionPermission::CAPABILITY_FILES, $accountId, $agentConnectionReach);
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

    protected function getExternalDriveBlobsService(): ExternalDriveBlobsService
    {
        /** @var ExternalDriveBlobsService $externalDriveBlobsService */
        $externalDriveBlobsService = DDDService::instance()->getService(ExternalDriveBlobsService::class);
        return $externalDriveBlobsService;
    }

    protected function getDriveHostTransactionsService(): DriveHostTransactionsService
    {
        /** @var DriveHostTransactionsService $driveHostTransactionsService */
        $driveHostTransactionsService = DDDService::instance()->getService(DriveHostTransactionsService::class);
        return $driveHostTransactionsService;
    }

    protected function getDriveOutboxService(): DriveOutboxService
    {
        /** @var DriveOutboxService $driveOutboxService */
        $driveOutboxService = DDDService::instance()->getService(DriveOutboxService::class);
        return $driveOutboxService;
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
