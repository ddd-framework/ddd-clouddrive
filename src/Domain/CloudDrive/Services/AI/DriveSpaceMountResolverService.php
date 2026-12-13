<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\AI;

use DDD\Domain\AI\Entities\AgentSpaces\AgentSpace;
use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Drives\AgentDriveMount;
use DDD\Domain\CloudDrive\Entities\AI\Mounts\DriveSpaceMount;
use DDD\Domain\CloudDrive\Entities\AI\Mounts\DriveSpaceMounts;
use DDD\Domain\CloudDrive\Entities\Contexts\DriveCallContext;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpaces;
use DDD\Domain\CloudDrive\Services\DriveCallContextProvider;
use DDD\Domain\CloudDrive\Services\DriveCallContextsService;
use DDD\Domain\CloudDrive\Services\DriveSpacesService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;
use DDD\Domain\Base\Repo\DB\Doctrine\Scopes\ScopeBoundServiceStateInterface;
use DDD\Symfony\Messenger\WorkerStateResetterInterface;

/**
 * Which spaces the sandbox of an agent space works on: its own drive (the workspace itself) and the further spaces
 * mounted below `drivespaces/`. A host overrides this service at the same path: it knows which spaces every operator
 * allowed on the agent space may read, and may give an own drive other scope keys.
 *
 * The default (E10):
 * - one own drive per agent space, found and created on the drive service by its key `agentSpace:<agentSpaceId>`
 *   (K2, then K1; SYSTEM `system:agent-drive`; the service's unique key decides between concurrent creations), kind
 *   `agentSpace`, owned by the agent space's account (`ownerPrincipalKey` `account:<id>`), with the scope key of the
 *   call context provider for that account ({@see DriveCallContextProvider::buildOwnDriveScopeKey()}, default
 *   `agentDrive:account:<id>`): the account holds READ and WRITE on it through the provider's own-drive grant;
 * - every library space (`spaceKind` library) the caller may read (B4) is mounted read-only.
 */
class DriveSpaceMountResolverService extends Service implements ScopeBoundServiceStateInterface, WorkerStateResetterInterface
{
    public const string LIBRARY_SPACE_KIND = 'library';

    /** @var string The kind of an agent space's own drive (its defaults in the service's space kinds) */
    public const string OWN_DRIVE_SPACE_KIND = 'agentSpace';

    /** @var string The prefix of an own drive's space key: `agentSpace:<agentSpaceId>` */
    public const string OWN_DRIVE_SPACE_KEY_PREFIX = 'agentSpace:';

    /** @var int Seconds a found own drive is kept in the process (a tool call resolves its mounts several times) */
    public const int OWN_DRIVE_MEMO_SECONDS = 30;

    /** @var array<int, DriveSpace> Own drives found in this process, by agent space id */
    protected array $ownDriveSpacesByAgentSpaceId = [];

    /** @var array<int, float> When the own drive of an agent space was found, by agent space id */
    protected array $ownDriveFoundAtByAgentSpaceId = [];

    /** @var string The prefix of an eval case's scratch drive key: `evalScratch:<workspaceKey>` (decision 11) */
    public const string SCRATCH_SPACE_KEY_PREFIX = 'evalScratch:';

    /** The space key of the scratch drive of an eval case's workspace */
    public static function buildScratchSpaceKey(string $workspaceKey): string
    {
        return self::SCRATCH_SPACE_KEY_PREFIX . $workspaceKey;
    }

    /** The space key of an agent space's own drive */
    public static function buildOwnDriveSpaceKey(int $agentSpaceId): string
    {
        return self::OWN_DRIVE_SPACE_KEY_PREFIX . $agentSpaceId;
    }

    /** The agent space id of an own drive's space key; null for any other key */
    public static function parseAgentSpaceIdOfSpaceKey(?string $spaceKey): ?int
    {
        if ($spaceKey === null || preg_match('/^' . preg_quote(self::OWN_DRIVE_SPACE_KEY_PREFIX, '/') . '([1-9][0-9]{0,17})$/', $spaceKey, $spaceKeyMatches) !== 1) {
            return null;
        }
        return (int)$spaceKeyMatches[1];
    }

    /**
     * The agent space's own drive space, found or created; null when the agent space is not stored or a host gives
     * agent spaces no drive (override returning null).
     */
    public function findOrCreateOwnDriveSpace(AgentSpace $agentSpace): ?DriveSpace
    {
        $agentSpaceId = static::findStoredAgentSpaceId($agentSpace);
        if ($agentSpaceId === null) {
            return null;
        }
        $ownDriveSpace = $this->findOwnDriveSpace($agentSpace);
        if ($ownDriveSpace !== null) {
            return $ownDriveSpace;
        }
        $ownDriveSpace = $this->createOwnDriveSpace($agentSpace, $agentSpaceId);
        $this->ownDriveSpacesByAgentSpaceId[$agentSpaceId] = $ownDriveSpace;
        $this->ownDriveFoundAtByAgentSpaceId[$agentSpaceId] = microtime(true);
        return $ownDriveSpace;
    }

    /** The agent space's own drive space when it exists (K2 as SYSTEM); never creates one (rights are the caller's concern) */
    public function findOwnDriveSpace(AgentSpace $agentSpace): ?DriveSpace
    {
        $agentSpaceId = static::findStoredAgentSpaceId($agentSpace);
        if ($agentSpaceId === null) {
            return null;
        }
        $memoizedSpace = $this->ownDriveSpacesByAgentSpaceId[$agentSpaceId] ?? null;
        if ($memoizedSpace !== null && microtime(true) - ($this->ownDriveFoundAtByAgentSpaceId[$agentSpaceId] ?? 0.0) < static::OWN_DRIVE_MEMO_SECONDS) {
            return $memoizedSpace;
        }
        $ownDriveSpace = $this->getAgentDriveServiceCallsService()->findSpaceByKey(static::buildOwnDriveSpaceKey($agentSpaceId));
        if ($ownDriveSpace === null) {
            unset($this->ownDriveSpacesByAgentSpaceId[$agentSpaceId], $this->ownDriveFoundAtByAgentSpaceId[$agentSpaceId]);
            return null;
        }
        $this->ownDriveSpacesByAgentSpaceId[$agentSpaceId] = $ownDriveSpace;
        $this->ownDriveFoundAtByAgentSpaceId[$agentSpaceId] = microtime(true);
        return $ownDriveSpace;
    }

    /** A new worker job: no own drive of an earlier job is kept */
    public function reset(): void
    {
        $this->ownDriveSpacesByAgentSpaceId = [];
        $this->ownDriveFoundAtByAgentSpaceId = [];
    }

    /** A new own drive (staff audience, owned by the agent space's account, its own-drive scope key) by K1 */
    protected function createOwnDriveSpace(AgentSpace $agentSpace, int $agentSpaceId): DriveSpace
    {
        $driveSpace = DriveSpace::newInstance();
        $driveSpace->spaceKind = static::OWN_DRIVE_SPACE_KIND;
        $driveSpace->audience = DriveSpace::AUDIENCE_INTERNAL;
        $driveSpace->title = $this->buildOwnDriveSpaceTitle($agentSpace, $agentSpaceId);
        $ownerAccountId = isset($agentSpace->accountId) && (int)$agentSpace->accountId > 0 ? (int)$agentSpace->accountId : null;
        $driveSpace->ownerPrincipalKey = $ownerAccountId !== null ? DriveCallContext::principalKeyOfAccount($ownerAccountId) : null;
        return $this->getAgentDriveServiceCallsService()->findOrCreateSpaceByKey(
            static::buildOwnDriveSpaceKey($agentSpaceId),
            $driveSpace,
            $this->buildOwnDriveScopeKeys($agentSpace, $ownerAccountId)
        );
    }

    /**
     * The scope keys an own drive of `$agentSpace` gets ({@see buildOwnDriveScopeKeys()}, a host's override included),
     * for a space that has to be reached by the same callers (an eval case's scratch drive)
     *
     * @return string[]
     */
    public function findOwnDriveScopeKeysOfAgentSpace(AgentSpace $agentSpace): array
    {
        $ownerAccountId = isset($agentSpace->accountId) && (int)$agentSpace->accountId > 0 ? (int)$agentSpace->accountId : null;
        return $this->buildOwnDriveScopeKeys($agentSpace, $ownerAccountId);
    }

    /**
     * The scope keys of a new own drive: the provider's own-drive key of the agent space's account (none without an
     * account: then only callers with unrestricted rights reach it). A host whose own drives belong to a World or a
     * campaign overrides this (e.g. `agentDrive:area:<id>`).
     *
     * @return string[]
     */
    protected function buildOwnDriveScopeKeys(AgentSpace $agentSpace, ?int $ownerAccountId): array
    {
        if ($ownerAccountId === null) {
            return [];
        }
        return [$this->getDriveCallContextsService()->getDriveCallContextProvider()->buildOwnDriveScopeKey($ownerAccountId)];
    }

    /**
     * The title of a new own drive: the label of its record in the language of stored titles
     * ({@see DriveSpacesService::buildStoredTitleOfSpaceKey()}, the host's DriveSpaceAnchorsService), else
     * "Agent space <id>". Later renames of the record follow through DriveSpaceTitlesService.
     */
    protected function buildOwnDriveSpaceTitle(AgentSpace $agentSpace, int $agentSpaceId): string
    {
        /** @var DriveSpacesService $driveSpacesService */
        $driveSpacesService = DDDService::instance()->getService(DriveSpacesService::class);
        return $driveSpacesService->buildStoredTitleOfSpaceKey(self::OWN_DRIVE_SPACE_KIND, static::buildOwnDriveSpaceKey($agentSpaceId))
            ?? 'Agent space ' . $agentSpaceId;
    }

    /**
     * The working copy key of the call's sandbox on the own drive: the call's workspace key, else null (the store then
     * takes the newest working copy of the own drive). A host whose workspace keys follow a rule overrides this.
     */
    public function findWorkingCopyKeyOfCall(AgentToolCallProvenance $callProvenance): ?string
    {
        return $callProvenance->workspaceKey !== null && $callProvenance->workspaceKey !== '' ? $callProvenance->workspaceKey : null;
    }

    /**
     * The audience the agent acts as for a call ({@see DriveCallContextsService::getCurrentAudience()}): INTERNAL (the
     * staff) by default. A host whose agent works for a partner on shared spaces answers SHARED: the partner's write
     * lock, type policy and content variants then apply to the drive tools.
     */
    public function findAgentAudienceOfCall(AgentToolCallProvenance $callProvenance): string
    {
        return DriveSpace::AUDIENCE_INTERNAL;
    }

    /** The further spaces the sandbox mounts: only spaces every operator allowed on the agent space may read */
    public function findMountsOfAgentSpace(AgentSpace $agentSpace): DriveSpaceMounts
    {
        $driveSpaceMounts = new DriveSpaceMounts();
        foreach ($this->findLibrarySpaces()->getElements() as $librarySpace) {
            $driveSpaceMount = new DriveSpaceMount();
            $driveSpaceMount->driveSpace = $librarySpace;
            $driveSpaceMount->mountName = $librarySpace->buildMountName();
            $driveSpaceMount->mode = AgentDriveMount::MODE_READ_ONLY;
            $driveSpaceMounts->add($driveSpaceMount);
        }
        return $driveSpaceMounts;
    }

    /** The library spaces the caller may read (B4 by kind), at most 20, oldest first */
    protected function findLibrarySpaces(): DriveSpaces
    {
        $librarySpaces = new DriveSpaces();
        $readableSpaces = $this->getAgentDriveServiceCallsService()->findReadableSpacesOfKind(self::LIBRARY_SPACE_KIND)->getElements();
        usort($readableSpaces, static fn(DriveSpace $firstSpace, DriveSpace $secondSpace): int => (int)$firstSpace->id <=> (int)$secondSpace->id);
        foreach (array_slice($readableSpaces, 0, 20) as $librarySpace) {
            $librarySpaces->add($librarySpace);
        }
        return $librarySpaces;
    }

    /** The id of a stored agent space; null for one not stored yet */
    public static function findStoredAgentSpaceId(AgentSpace $agentSpace): ?int
    {
        return isset($agentSpace->id) && (int)$agentSpace->id > 0 ? (int)$agentSpace->id : null;
    }

    protected function getAgentDriveServiceCallsService(): AgentDriveServiceCallsService
    {
        /** @var AgentDriveServiceCallsService $agentDriveServiceCallsService */
        $agentDriveServiceCallsService = DDDService::instance()->getService(AgentDriveServiceCallsService::class);
        return $agentDriveServiceCallsService;
    }

    protected function getDriveCallContextsService(): DriveCallContextsService
    {
        /** @var DriveCallContextsService $driveCallContextsService */
        $driveCallContextsService = DDDService::instance()->getService(DriveCallContextsService::class);
        return $driveCallContextsService;
    }

    /** The own drives found are rows of the scope database (keyed by agent space id): forgotten on a scope switch */
    public function resetStateForScopeChange(): void
    {
        $this->reset();
    }

    /** A new worker job looks its own drives up again */
    public function resetWorkerStateForNewJob(): void
    {
        $this->reset();
    }
}
