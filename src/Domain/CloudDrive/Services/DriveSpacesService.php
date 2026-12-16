<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services;

use DDD\Domain\Base\Entities\EntitySet;
use DDD\Domain\Base\Services\EntitiesService;
use DDD\Domain\CloudDrive\Entities\Contexts\DriveScopeGrant;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveCopyNameTemplates;
use DDD\Domain\CloudDrive\Entities\Spaces\Anchors\DriveSpaceAnchor;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpaceAnswer;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpaceLabel;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpaceListItem;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpaceListItems;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpaceNesting;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpaceQuota;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpaces;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpacesAnswer;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpaceUsage;
use DDD\Domain\CloudDrive\Entities\Spaces\Offers\DriveSpaceOffer;
use DDD\Domain\CloudDrive\Entities\Spaces\Offers\DriveSpaceOfferListItem;
use DDD\Domain\CloudDrive\Entities\Spaces\Offers\DriveSpaceOfferListItems;
use DDD\Domain\CloudDrive\Entities\Spaces\Offers\DriveSpaceOffers;
use DDD\Domain\CloudDrive\Entities\Remote\DriveServiceCall;
use DDD\Domain\CloudDrive\Entities\Remote\DriveServiceCalls;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceNotFoundException;
use DDD\Domain\CloudDrive\Services\Anchors\DriveSpaceAnchorsService;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceCallsTrait;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceResponse;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\Exception;
use DDD\Infrastructure\Exceptions\ForbiddenException;
use DDD\Infrastructure\Exceptions\NotFoundException;
use DDD\Infrastructure\Services\DDDService;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;
use DDD\Domain\Base\Repo\DB\Doctrine\Scopes\ScopeBoundServiceStateInterface;
use DDD\Symfony\Messenger\WorkerStateResetterInterface;

/**
 * The spaces of the drive service (contract B1–B4, K1–K5) as the host sees them. Rights are the service's: it answers
 * 404 when the current call context cannot read a space and 403 when it reads but lacks WRITE or MANAGE (4.4). The
 * client keeps the host's hooks around the answers: the display name, group and order of a space list
 * ({@see self::buildSpaceDisplayName()}, {@see self::buildSpaceGroupLabel()}, {@see self::getSpaceDisplayGroupRank()})
 * and the mount name of an agent's `drivespaces/<mount>` ({@see self::findReadableSpaceByMountName()}).
 *
 * A space is created or found by its key (`spaceKey`, unique) in SYSTEM mode (K1, K2): the host decides that the
 * space may exist, as 0.9's `createSpace()` did with the rights switched off.
 */
class DriveSpacesService extends EntitiesService implements ResetInterface, ScopeBoundServiceStateInterface, WorkerStateResetterInterface
{
    use DriveServiceCallsTrait;

    public const DEFAULT_ENTITY_CLASS = DriveSpace::class;

    /** @var string[] The audiences a caller acts as */
    public const array AUDIENCES = [DriveSpace::AUDIENCE_INTERNAL, DriveSpace::AUDIENCE_SHARED];

    /** @var string The space key prefix of an eval case's throwaway space (decision 11) */
    public const string EVAL_SCRATCH_SPACE_KEY_PREFIX = 'evalScratch:';

    /** @var string The system job of the key routes K1–K5 */
    public const string SYSTEM_JOB = 'spaces';

    /** @var int B1 answers at most this many spaces */
    public const int MAX_LISTED_SPACES = 500;

    /** @var int B4 takes at most this many ids per call */
    public const int MAX_QUERIED_SPACE_IDS = 5000;

    /** @var string The group of a library space (kind `library`) */
    public const string GROUP_LIBRARY = 'LIBRARY';

    /** @var string A space whose record is gone or the caller may not read ({@see DriveSpaceAnchorsService}) */
    public const string GROUP_UNASSIGNED = 'UNASSIGNED';

    /** @var string The scratch spaces of eval runs (hidden in lists, {@see self::isSpaceHiddenInList()}) */
    public const string GROUP_TESTS = 'TESTS';

    /** @var string The name of a library with the default title (English; {@see self::translate()}) */
    public const string LABEL_LIBRARY = 'Library';

    /** @var string The name of an eval scratch space; %name% = {@see self::buildEvalScratchName()} */
    public const string LABEL_EVAL_SCRATCH = 'Eval · %name%';

    /** @var string The name of a space whose record is gone and that has no title; %id% = the space's id */
    public const string LABEL_FALLBACK = 'Drive space %id%';

    /** @var string The heading of {@see self::GROUP_UNASSIGNED} */
    public const string LABEL_GROUP_UNASSIGNED = 'Unassigned';

    /** @var string The heading of {@see self::GROUP_TESTS} */
    public const string LABEL_GROUP_TESTS = 'Tests';

    /** @var string The heading of the personal spaces ({@see DriveSpaceAnchor::KIND_PERSON}) */
    public const string LABEL_GROUP_PERSONAL = 'Personal spaces';

    /** @var string The heading of the spaces an audience shares ({@see DriveSpaceAnchor::KIND_SHARED_AUDIENCE}) */
    public const string LABEL_GROUP_SHARED_AUDIENCE = 'Shared spaces';

    /**
     * @var string The name of a copy whose name is taken in the target folder (`%name%` = the name without its
     * extension; the service keeps the extension). A host translates it ({@see translate()})
     */
    public const string LABEL_COPY_NAME = '%name% (copy)';

    /** @var string The same when that name is taken too (`%number%` = 2, 3 …) */
    public const string LABEL_COPY_NAME_NUMBERED = '%name% (copy %number%)';

    /** @var int The longest title an operator may give a space */
    public const int MAX_TITLE_LENGTH = 120;

    /**
     * @var array<int, DriveSpaceLabel> The label of each space by its id, for the current request
     * ({@see self::findSpaceLabel()}; a cache of this service, never answered)
     */
    protected array $spaceLabelsBySpaceId = [];

    /** @var string|null The language labels are built in; null = the caller's ({@see self::buildStoredTitleOfSpace()}) */
    protected ?string $labelLanguageCode = null;

    /**
     * @var array<string, DriveSpaceOffers> The spaces offered to the caller by audience, for the current request
     * ({@see self::findSpaceOffers()}; a cache of this service)
     */
    protected array $spaceOffersByAudience = [];

    /** B2: a space by id the current caller may read (SYSTEM: every one), null when it cannot */
    public function find(string|int|null $entityId, bool $useEntityRegistrCache = true): ?DriveSpace
    {
        if ($entityId === null || $entityId === '') {
            return null;
        }
        return $this->findSpaceAndItem((int)$entityId)->driveSpace;
    }

    /** The audience the current caller acts as: INTERNAL (staff) or SHARED (the partner mount) */
    public function getCurrentAudience(): string
    {
        return $this->findCallAudience();
    }

    /**
     * Makes the current caller act as `$audience` and answers the audience before (restore it with
     * {@see restoreAudience()} in `finally`, or leave it for the rest of a request).
     *
     * @throws BadRequestException
     */
    public function enableAudience(string $audience): string
    {
        if (!in_array($audience, static::AUDIENCES, true)) {
            throw new BadRequestException(sprintf('Unknown drive audience "%s"; one of %s.', $audience, implode(', ', static::AUDIENCES)));
        }
        $previousAudience = $this->getCurrentAudience();
        $this->getDriveCallContextsService()->setCurrentAudience($audience);
        return $previousAudience;
    }

    public function restoreAudience(string $previousAudience): void
    {
        $this->getDriveCallContextsService()->setCurrentAudience(in_array($previousAudience, static::AUDIENCES, true) ? $previousAudience : DriveSpace::AUDIENCE_INTERNAL);
    }

    /**
     * Whether `$audience` may write in the space at all (the service applies the same rule; the client uses this for
     * its own answers, e.g. the write switch of a screen). The staff always; the shared audience unless the space is
     * write-locked for it.
     */
    public function isWriteAllowedForAudience(DriveSpace $driveSpace, string $audience): bool
    {
        if ($audience === DriveSpace::AUDIENCE_INTERNAL) {
            return true;
        }
        return !(bool)($driveSpace->isAudienceWriteLocked ?? false);
    }

    /** Whether `$audience` may hold `$right` on the space: READ always, WRITE per {@see isWriteAllowedForAudience()}, MANAGE only the staff */
    public function isRightAllowedForAudience(DriveSpace $driveSpace, string $right, string $audience): bool
    {
        return match ($right) {
            DriveScopeGrant::RIGHT_READ => true,
            DriveScopeGrant::RIGHT_WRITE => $this->isWriteAllowedForAudience($driveSpace, $audience),
            default => $audience === DriveSpace::AUDIENCE_INTERNAL,
        };
    }

    /** A Messenger job starts as the staff (Core's worker-state reset runs it before every job) */
    public function resetWorkerStateForNewJob(): void
    {
        $this->getDriveCallContextsService()->setCurrentAudience(DriveSpace::AUDIENCE_INTERNAL);
        $this->spaceLabelsBySpaceId = [];
        $this->spaceOffersByAudience = [];
    }

    /** A request of a long-running runtime starts as the staff (kernel.reset) */
    public function reset(): void
    {
        $this->getDriveCallContextsService()->setCurrentAudience(DriveSpace::AUDIENCE_INTERNAL);
        $this->spaceLabelsBySpaceId = [];
        $this->spaceOffersByAudience = [];
    }

    /**
     * Finds or creates the space of `$driveSpace->spaceKey` (K1, SYSTEM, idempotent by key) with the space's kind,
     * audience, title, owner, scope keys and limits. A space without a key gets a fresh one (0.9's `createSpace()`
     * made a new space on every call); a found space keeps its own fields.
     *
     * @throws BadRequestException
     * @throws Exception
     */
    public function createSpace(DriveSpace $driveSpace): DriveSpace
    {
        if (!in_array($driveSpace->audience, static::AUDIENCES, true)) {
            throw new BadRequestException('A drive space needs the audience INTERNAL or SHARED.');
        }
        if (($driveSpace->spaceKey ?? null) === null || $driveSpace->spaceKey === '') {
            $driveSpace->spaceKey = 'space:' . bin2hex(random_bytes(12));
        }
        return $this->findOrCreateSpaceByKey($driveSpace);
    }

    /**
     * K1 `PUT /system/spaces/keys/{spaceKey}`: the space of the key, created with the fields of `$driveSpace` when
     * there is none (SYSTEM)
     *
     * @throws BadRequestException
     * @throws Exception
     */
    public function findOrCreateSpaceByKey(DriveSpace $driveSpace): DriveSpace
    {
        $spaceKey = (string)($driveSpace->spaceKey ?? '');
        if ($spaceKey === '') {
            throw new BadRequestException('A drive space is found or created by its spaceKey.');
        }
        $body = [
            'spaceKind' => (string)($driveSpace->spaceKind ?? DriveSpace::DEFAULT_SPACE_KIND),
            'audience' => (string)$driveSpace->audience,
            'title' => $driveSpace->title ?? null,
            'ownerPrincipalKey' => $driveSpace->ownerPrincipalKey ?? null,
            'scopeKeys' => array_values(array_map('strval', $driveSpace->scopeKeys ?? [])),
            'quotaBytes' => $driveSpace->quotaBytes ?? null,
            'maxFileSizeBytes' => $driveSpace->maxFileSizeBytes ?? null,
            'isAudienceWriteLocked' => (bool)($driveSpace->isAudienceWriteLocked ?? false),
        ];
        $driveServiceResponse = $this->runAsSystem(
            self::SYSTEM_JOB,
            $this->writeToService(...), 'PUT', '/system/spaces/keys/' . rawurlencode($spaceKey), $body
        );
        return $this->requireSpaceOfAnswer($driveServiceResponse);
    }

    /**
     * K2 `GET /system/spaces/keys/{spaceKey}`: the space of a key, null when there is none (SYSTEM)
     *
     * @throws Exception
     */
    public function findSpaceByKey(string $spaceKey): ?DriveSpace
    {
        try {
            $driveServiceResponse = $this->runAsSystem(self::SYSTEM_JOB, $this->readFromService(...), 'GET', '/system/spaces/keys/' . rawurlencode($spaceKey));
        } catch (DriveServiceNotFoundException) {
            return null;
        }
        return $this->requireSpaceOfAnswer($driveServiceResponse);
    }

    /** The throwaway space of an eval case's workspace key (`evalScratch:<key>`, decision 11), null when there is none */
    public function findSpaceByScratchKey(string $scratchKey): ?DriveSpace
    {
        return $this->findSpaceByKey(self::EVAL_SCRATCH_SPACE_KEY_PREFIX . $scratchKey);
    }

    /**
     * The space when the caller has `$right` on it; "not found" when not even reading is allowed, "forbidden" when
     * reading is but the right is not (B2 with the item's `canWrite` / `canManage`)
     *
     * @throws NotFoundException
     * @throws ForbiddenException
     */
    public function requireSpaceWithRight(int $driveSpaceId, string $right = DriveScopeGrant::RIGHT_READ): DriveSpace
    {
        $driveSpaceAnswer = $this->findSpaceAndItem($driveSpaceId);
        $driveSpace = $driveSpaceAnswer->driveSpace;
        $driveSpaceListItem = $driveSpaceAnswer->driveSpaceListItem;
        if ($driveSpace === null) {
            throw new NotFoundException(sprintf('Drive space %d not found.', $driveSpaceId));
        }
        if (!$this->isRightInItem($driveSpace, $driveSpaceListItem, $right)) {
            throw new ForbiddenException(sprintf('No %s right on drive space %d.', strtolower($right), $driveSpaceId));
        }
        return $driveSpace;
    }

    /** @var int The space reads {@see prefetchSpaces()} sends at once, at most */
    public const int MAX_SIDE_BY_SIDE_SPACE_READS = 10;

    /**
     * Reads these spaces (B2) side by side into the client's read memo, so the next {@see requireSpaceWithRight()} of
     * each answers from it instead of a round trip of its own (the spaces of a search over many spaces: one window of
     * reads instead of one read after another). Nothing when the memo keeps no space reads (`readMemoEnabled` false,
     * the route set to 0 seconds). Never throws: a failed read is read again by its own call.
     *
     * @param int[] $driveSpaceIds
     */
    public function prefetchSpaces(array $driveSpaceIds): void
    {
        $driveSpaceIds = array_values(array_unique(array_filter(array_map('intval', $driveSpaceIds), static fn(int $driveSpaceId): bool => $driveSpaceId > 0)));
        $driveServiceClient = $this->getDriveServiceClient();
        if (count($driveSpaceIds) < 2 || $driveServiceClient->findReadMemoSeconds('GET', '/spaces/' . $driveSpaceIds[0]) <= 0) {
            return;
        }
        $driveServiceCalls = new DriveServiceCalls();
        foreach ($driveSpaceIds as $driveSpaceId) {
            $driveServiceCall = DriveServiceCall::create('GET', '/spaces/' . $driveSpaceId);
            $driveServiceCalls->add($driveServiceCall);
        }
        try {
            $driveServiceClient->requestJsonSideBySide($driveServiceCalls, static::MAX_SIDE_BY_SIDE_SPACE_READS);
        } catch (Throwable) {
        }
    }

    /** True when the caller has `$right` on the space (B2) */
    public function hasRightOnSpace(DriveSpace $driveSpace, string $right): bool
    {
        return isset($driveSpace->id) && $this->findSpaceWithRight((int)$driveSpace->id, $right) !== null;
    }

    /** The space when the caller has `$right` on it, read fresh from the service (B2), else null */
    public function findSpaceWithRight(int $driveSpaceId, string $right): ?DriveSpace
    {
        $driveSpaceAnswer = $this->findSpaceAndItem($driveSpaceId);
        $driveSpace = $driveSpaceAnswer->driveSpace;
        $driveSpaceListItem = $driveSpaceAnswer->driveSpaceListItem;
        if ($driveSpace === null) {
            return null;
        }
        return $this->isRightInItem($driveSpace, $driveSpaceListItem, $right) ? $driveSpace : null;
    }

    /**
     * The space the caller may read whose agent mount folder is `$mountName` (`library`, `space-12`; the folder below
     * `drivespaces/` of a sandbox). Mount names are the host's (decision 5): a host whose mount resolver names mounts
     * differently overrides this at the same path, so a pasted sandbox path finds its space.
     */
    public function findReadableSpaceByMountName(string $mountName): ?DriveSpace
    {
        if (preg_match('/^space-(\d+)$/', $mountName, $mountNameMatches) === 1) {
            $driveSpace = $this->findSpaceWithRight((int)$mountNameMatches[1], DriveScopeGrant::RIGHT_READ);
            return $driveSpace !== null && $driveSpace->buildMountName() === $mountName ? $driveSpace : null;
        }
        foreach ($this->findReadableSpaces()->getElements() as $readableDriveSpace) {
            if ($readableDriveSpace->buildMountName() === $mountName) {
                return $readableDriveSpace;
            }
        }
        return null;
    }

    /**
     * B3: the settings a manager of the space sets: the audience's write lock, the quota and the largest file in bytes
     * (0 returns to the kind's default; null leaves a setting). MANAGE (decision 1). Answers the stored space.
     *
     * @throws NotFoundException
     * @throws ForbiddenException
     * @throws BadRequestException
     */
    public function updateSpaceSettings(DriveSpace $driveSpace, ?bool $isAudienceWriteLocked, ?int $quotaBytes, ?int $maxFileSizeBytes): DriveSpace
    {
        if (($quotaBytes !== null && $quotaBytes < 0) || ($maxFileSizeBytes !== null && $maxFileSizeBytes < 0)) {
            throw new BadRequestException('A quota or a largest file is 0 (the default of the space\'s kind) or more.');
        }
        $driveServiceResponse = $this->writeToService('POST', '/spaces/' . (int)$driveSpace->id . '/settings', [
            'isAudienceWriteLocked' => $isAudienceWriteLocked,
            'quotaBytes' => $quotaBytes,
            'maxFileSizeBytes' => $maxFileSizeBytes,
        ]);
        return $this->requireSpaceOfAnswer($driveServiceResponse);
    }

    /**
     * K4 (SYSTEM): limits a host sets beyond a manager's settings — quota, largest file, the audience's write lock,
     * the title (a connected drive's root renamed); null leaves a value
     *
     * @throws Exception
     */
    public function updateSpaceLimits(DriveSpace $driveSpace, ?int $quotaBytes, ?int $maxFileSizeBytes, ?bool $isAudienceWriteLocked, ?string $title): DriveSpace
    {
        $driveServiceResponse = $this->runAsSystem(self::SYSTEM_JOB, $this->writeToService(...), 'POST', '/system/spaces/' . (int)$driveSpace->id . '/limits', [
            'quotaBytes' => $quotaBytes,
            'maxFileSizeBytes' => $maxFileSizeBytes,
            'isAudienceWriteLocked' => $isAudienceWriteLocked,
            'title' => $title,
        ]);
        return $this->requireSpaceOfAnswer($driveServiceResponse);
    }

    /**
     * K3 (SYSTEM): replaces the scope keys of a space (its anchor moved)
     *
     * @param string[] $scopeKeys
     * @throws Exception
     */
    public function replaceScopeKeys(DriveSpace $driveSpace, array $scopeKeys): DriveSpace
    {
        $driveServiceResponse = $this->runAsSystem(
            self::SYSTEM_JOB,
            $this->writeToService(...),
            'PUT',
            '/system/spaces/' . (int)$driveSpace->id . '/scopeKeys',
            ['scopeKeys' => array_values(array_unique(array_map('strval', $scopeKeys)))]
        );
        return $this->requireSpaceOfAnswer($driveServiceResponse);
    }

    /**
     * Spaces by id the caller may read (B4; SYSTEM reads every one), in id order; at most 5000 ids per call, more are
     * asked in several calls
     *
     * @param int[] $driveSpaceIds
     * @throws Exception
     */
    public function findSpacesByIds(array $driveSpaceIds, bool $withUsage = false): DriveSpaces
    {
        $driveSpaceIds = array_values(array_unique(array_filter(array_map('intval', $driveSpaceIds))));
        $driveSpaces = new DriveSpaces();
        foreach (array_chunk($driveSpaceIds, self::MAX_QUERIED_SPACE_IDS) as $driveSpaceIdsChunk) {
            foreach ($this->querySpaces(['driveSpaceIds' => $driveSpaceIdsChunk, 'withUsage' => $withUsage])->driveSpaces->getElements() as $driveSpace) {
                $driveSpaces->add($driveSpace);
            }
        }
        return $driveSpaces;
    }

    /**
     * The spaces of a kind (a library list, the seed of libraries): B4 under the caller's rights, K5 over all spaces
     * in a SYSTEM call
     *
     * @throws Exception
     */
    public function findSpacesByKind(string $spaceKind, bool $withUsage = false): DriveSpaces
    {
        return $this->querySpaces(['spaceKind' => $spaceKind, 'withUsage' => $withUsage])->driveSpaces;
    }

    /**
     * Spaces by their keys (B4, or K5 in a SYSTEM call)
     *
     * @param string[] $spaceKeys
     * @throws Exception
     */
    public function findSpacesByKeys(array $spaceKeys, bool $withUsage = false): DriveSpaces
    {
        $spaceKeys = array_values(array_unique(array_filter(array_map('strval', $spaceKeys))));
        if ($spaceKeys === []) {
            return new DriveSpaces();
        }
        return $this->querySpaces(['spaceKeys' => $spaceKeys, 'withUsage' => $withUsage])->driveSpaces;
    }

    /**
     * The spaces that carry one of these exact scope keys (`agentDrive:location:42`): SYSTEM calls only (K5, over all spaces; a
     * USER call answers 400). Finds the drive of a scope whose host row is already gone (an erasure that
     * then erases it with `DriveMaintenanceService::eraseSpace()` or `DriveOutboxService::enqueueSpaceErase()`). Needs clouddrive-server 0.3.2; an older server answers 400.
     *
     * @param string[] $scopeKeys
     * @throws Exception
     */
    public function findSpacesByScopeKeys(array $scopeKeys, bool $withUsage = false): DriveSpaces
    {
        $scopeKeys = array_values(array_unique(array_filter(array_map('strval', $scopeKeys), static fn (string $scopeKey): bool => $scopeKey !== '')));
        if ($scopeKeys === []) {
            return new DriveSpaces();
        }
        return $this->querySpaces(['scopeKeys' => $scopeKeys, 'withUsage' => $withUsage])->driveSpaces;
    }

    /**
     * Every space the caller may read (B1), at most 500
     *
     * @throws Exception
     */
    public function findReadableSpaces(): DriveSpaces
    {
        return $this->listSpaces()->driveSpaces;
    }

    /**
     * B1 as a space picker shows it: the readable spaces with the host's display name, group and order
     *
     * @throws Exception
     */
    public function listReadableSpaces(): DriveSpaceListItems
    {
        $driveSpacesAnswer = $this->listSpaces();
        $driveSpaces = $driveSpacesAnswer->driveSpaces;
        $driveSpaceListItems = $driveSpacesAnswer->driveSpaceListItems;
        return $this->applyHostLabels($driveSpaces, $driveSpaceListItems);
    }

    /** B1 behind Core's `findAll()` (the set has no repository query) */
    public function findAll(?int $offset = null, ?int $limit = null, bool $useEntityRegistrCache = true): ?EntitySet
    {
        $driveSpaces = $this->findReadableSpaces();
        if ($offset === null && $limit === null) {
            return $driveSpaces;
        }
        $slicedDriveSpaces = new DriveSpaces();
        foreach (array_slice($driveSpaces->getElements(), $offset ?? 0, $limit) as $driveSpace) {
            $slicedDriveSpaces->add($driveSpace);
        }
        return $slicedDriveSpaces;
    }

    /**
     * The ids among `$driveSpaceIds` the caller has `$right` on (B4 with the items' rights; one call per 5000 ids)
     *
     * @param int[] $driveSpaceIds
     * @return int[]
     */
    public function findSpaceIdsWithRight(array $driveSpaceIds, string $right): array
    {
        $driveSpaceIds = array_values(array_unique(array_filter(array_map('intval', $driveSpaceIds))));
        $allowedSpaceIds = [];
        foreach (array_chunk($driveSpaceIds, self::MAX_QUERIED_SPACE_IDS) as $driveSpaceIdsChunk) {
            $driveSpacesAnswer = $this->querySpaces(['driveSpaceIds' => $driveSpaceIdsChunk]);
            $driveSpaces = $driveSpacesAnswer->driveSpaces;
            $driveSpaceListItems = $driveSpacesAnswer->driveSpaceListItems;
            foreach ($driveSpaces->getElements() as $driveSpace) {
                $driveSpaceListItem = $driveSpaceListItems->getByUniqueKey(DriveSpaceListItem::uniqueKeyStatic((string)(int)$driveSpace->id));
                if ($this->isRightInItem($driveSpace, $driveSpaceListItem, $right)) {
                    $allowedSpaceIds[] = (int)$driveSpace->id;
                }
            }
        }
        return $allowedSpaceIds;
    }

    /**
     * The quota of a space and its counters from the space's own fields; the split of the used bytes from
     * `$driveSpaceUsage` when given (the service's list items carry the full split: {@see self::buildSpaceListItems()})
     */
    public function buildSpaceQuota(DriveSpace $driveSpace, ?DriveSpaceUsage $driveSpaceUsage = null): DriveSpaceQuota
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
        $this->applySpaceUsageToQuota($driveSpaceQuota, $driveSpaceUsage);
        return $driveSpaceQuota;
    }

    /** Splits the quota's used bytes into the released parts of `$driveSpaceUsage` and the pending rest */
    public function applySpaceUsageToQuota(DriveSpaceQuota $driveSpaceQuota, ?DriveSpaceUsage $driveSpaceUsage): void
    {
        $driveSpaceQuota->currentVersionBytes = $driveSpaceUsage?->currentVersionBytes ?? 0;
        $driveSpaceQuota->olderVersionBytes = $driveSpaceUsage?->olderVersionBytes ?? 0;
        $driveSpaceQuota->trashedBytes = $driveSpaceUsage?->trashedBytes ?? 0;
        $driveSpaceQuota->pendingBytes = max(
            0,
            $driveSpaceQuota->usedBytes - $driveSpaceQuota->currentVersionBytes - $driveSpaceQuota->olderVersionBytes - $driveSpaceQuota->trashedBytes
        );
    }

    /**
     * The spaces as a space picker lists them: the service's items (quota with its split, the caller's write and
     * manage rights; B4) with the host's display name and group, in the order of {@see compareSpaceListItems()}
     *
     * @throws Exception
     */
    public function buildSpaceListItems(DriveSpaces $driveSpaces): DriveSpaceListItems
    {
        $driveSpaceIds = [];
        foreach ($driveSpaces->getElements() as $driveSpace) {
            $driveSpaceIds[] = (int)$driveSpace->id;
        }
        $driveSpaceListItems = new DriveSpaceListItems();
        $answeredSpaces = new DriveSpaces();
        foreach (array_chunk(array_values(array_unique($driveSpaceIds)), self::MAX_QUERIED_SPACE_IDS) as $driveSpaceIdsChunk) {
            $driveSpacesAnswer = $this->querySpaces(['driveSpaceIds' => $driveSpaceIdsChunk, 'withUsage' => true]);
            $chunkSpaces = $driveSpacesAnswer->driveSpaces;
            $chunkItems = $driveSpacesAnswer->driveSpaceListItems;
            foreach ($chunkSpaces->getElements() as $driveSpace) {
                $answeredSpaces->add($driveSpace);
            }
            foreach ($chunkItems->getElements() as $driveSpaceListItem) {
                $driveSpaceListItems->add($driveSpaceListItem);
            }
        }
        return $this->applyHostLabels($answeredSpaces, $driveSpaceListItems);
    }

    /**
     * One space as a picker shows it, built from the space's own fields (no call; the split from `$driveSpaceUsage`);
     * `$canEmptyTrash` null = `$canManage`
     */
    public function buildSpaceListItem(DriveSpace $driveSpace, bool $canWrite, bool $canManage, ?DriveSpaceUsage $driveSpaceUsage = null, ?bool $canEmptyTrash = null): DriveSpaceListItem
    {
        $driveSpaceListItem = new DriveSpaceListItem();
        $driveSpaceListItem->id = (int)$driveSpace->id;
        $driveSpaceListItem->title = $driveSpace->title ?? null;
        $driveSpaceListItem->displayName = $this->buildSpaceDisplayName($driveSpace);
        $driveSpaceListItem->groupLabel = $this->buildSpaceGroupLabel($driveSpace);
        $driveSpaceListItem->displayGroup = $this->buildSpaceDisplayGroup($driveSpace);
        $this->applySpaceNestingToItem($driveSpace, $driveSpaceListItem);
        $driveSpaceListItem->spaceKind = $driveSpace->spaceKind ?? null;
        $driveSpaceListItem->audience = $driveSpace->audience ?? null;
        $driveSpaceListItem->rootNodeId = $driveSpace->rootNodeId ?? null;
        $driveSpaceListItem->quota = $this->buildSpaceQuota($driveSpace, $driveSpaceUsage);
        $driveSpaceListItem->canWrite = $canWrite;
        $driveSpaceListItem->canManage = $canManage;
        $driveSpaceListItem->canEmptyTrash = $canEmptyTrash ?? $canManage;
        return $driveSpaceListItem;
    }

    /**
     * The space's item of a B2 answer with the host's labels (a single space's header, the agent's `getDriveSpace`),
     * null when the caller cannot read it
     */
    public function findSpaceListItem(int $driveSpaceId): ?DriveSpaceListItem
    {
        $driveSpaceAnswer = $this->findSpaceAndItem($driveSpaceId);
        $driveSpace = $driveSpaceAnswer->driveSpace;
        $driveSpaceListItem = $driveSpaceAnswer->driveSpaceListItem;
        if ($driveSpace === null || $driveSpaceListItem === null) {
            return null;
        }
        $this->applyHostLabelsToItem($driveSpace, $driveSpaceListItem);
        return $driveSpaceListItem;
    }

    /**
     * The name a picker shows for the space: the label of its record ({@see self::findSpaceLabel()}; the host's anchors,
     * {@see DriveSpaceAnchorsService}), else its title. A host overrides the anchors, not this hook.
     */
    public function buildSpaceDisplayName(DriveSpace $driveSpace): string
    {
        return $this->findSpaceLabel($driveSpace)->displayName;
    }

    /**
     * The group a picker lists the space under: the translated label of its group code ({@see self::getGroupLabels()}),
     * else the kind's `label` of the drive service (L2 `spaceKinds`), else null (no group).
     */
    public function buildSpaceGroupLabel(DriveSpace $driveSpace): ?string
    {
        return $this->findSpaceLabel($driveSpace)->groupLabel;
    }

    /**
     * A code of the space's group for ordering and icons: the anchor's group, `LIBRARY`, `TESTS` (eval scratch spaces),
     * `UNASSIGNED` (a space whose record is gone or unreadable), else the kind in upper case (`default` → `DEFAULT`),
     * null without a kind.
     */
    public function buildSpaceDisplayGroup(DriveSpace $driveSpace): ?string
    {
        return $this->findSpaceLabel($driveSpace)->displayGroup;
    }

    /**
     * The nesting of a space inside its group (fields `parentGroupKey`, `parentLabel`, `roleKey`, `roleLabel`,
     * `sortRank` of {@see DriveSpaceListItem}): from its anchor ({@see DriveSpaceAnchor::nestUnder()}), none without.
     */
    public function applySpaceNestingToItem(DriveSpace $driveSpace, DriveSpaceListItem $driveSpaceListItem): void
    {
        $driveSpaceNesting = $this->findSpaceLabel($driveSpace)->nesting;
        $driveSpaceListItem->parentGroupKey = $driveSpaceNesting?->parentGroupKey;
        $driveSpaceListItem->parentLabel = $driveSpaceNesting?->parentLabel;
        $driveSpaceListItem->roleKey = $driveSpaceNesting?->roleKey;
        $driveSpaceListItem->roleLabel = $driveSpaceNesting?->roleLabel;
        $driveSpaceListItem->sortRank = $driveSpaceNesting->sortRank ?? 0;
    }

    /**
     * Whether a list (`spaces/list`) leaves the space out unless the caller asks for hidden spaces and may see them
     * ({@see mayListHiddenSpaces()}): the scratch spaces of eval runs.
     */
    public function isSpaceHiddenInList(DriveSpace $driveSpace): bool
    {
        return ($driveSpace->spaceKind ?? null) === DriveSpace::EVAL_SCRATCH_SPACE_KIND;
    }

    /** Whether the caller may ask a list for the hidden spaces (`includeHiddenSpaces`). The default: nobody; a host names who. */
    public function mayListHiddenSpaces(): bool
    {
        return false;
    }

    /**
     * The group, name, group label and nesting of a space, once per space and request: its anchor read under the
     * caller's rights ({@see DriveSpaceAnchorsService::resolveAnchor()}), the rule in {@see self::buildSpaceLabel()}.
     */
    public function findSpaceLabel(DriveSpace $driveSpace): DriveSpaceLabel
    {
        $driveSpaceId = (int)($driveSpace->id ?? 0);
        if ($driveSpaceId > 0 && isset($this->spaceLabelsBySpaceId[$driveSpaceId])) {
            return $this->spaceLabelsBySpaceId[$driveSpaceId];
        }
        $spaceLabel = $this->buildSpaceLabel($driveSpace, $this->resolveAnchorOfSpace($driveSpace));
        if ($driveSpaceId > 0) {
            $this->spaceLabelsBySpaceId[$driveSpaceId] = $spaceLabel;
        }
        return $spaceLabel;
    }

    /**
     * The rule of a space's label:
     *
     * | Space | Group | Name |
     * |---|---|---|
     * | kind `library` | `LIBRARY` | its title, "Library" while it has the default title |
     * | eval scratch (`evalScratch`) | `TESTS` | "Eval · <case> #<repetition> (<run>)" |
     * | an anchor the caller reads | the anchor's group | the anchor's label |
     * | an anchor gone | `UNASSIGNED` | "Deleted <kind> · <title>" ({@see DriveSpaceAnchorsService::getDeletedLabelTemplate()}) |
     * | an anchor the caller may not read | `UNASSIGNED` | its stored title |
     * | an anchor without readable record and without title | `UNASSIGNED` | "Drive space <id>" |
     * | no anchor | the kind in upper case | its title ({@see DriveSpace::buildDisplayTitle()}) |
     */
    public function buildSpaceLabel(DriveSpace $driveSpace, ?DriveSpaceAnchor $driveSpaceAnchor): DriveSpaceLabel
    {
        $storedTitle = trim((string)($driveSpace->title ?? ''));
        $spaceKind = trim((string)($driveSpace->spaceKind ?? ''));
        $nesting = null;
        if ($spaceKind === DriveSpace::LIBRARY_SPACE_KIND) {
            $isDefaultTitle = $storedTitle === '' || $storedTitle === static::LABEL_LIBRARY;
            $displayGroup = static::GROUP_LIBRARY;
            $displayName = $isDefaultTitle ? $this->translate(static::LABEL_LIBRARY) : $storedTitle;
        } elseif ($spaceKind === DriveSpace::EVAL_SCRATCH_SPACE_KIND) {
            $displayGroup = static::GROUP_TESTS;
            $displayName = $this->translate(static::LABEL_EVAL_SCRATCH, ['name' => static::buildEvalScratchName($driveSpace)]);
        } elseif ($driveSpaceAnchor === null) {
            return $this->buildUnanchoredSpaceLabel($driveSpace);
        } elseif ($driveSpaceAnchor->hasLabel()) {
            $displayGroup = $driveSpaceAnchor->getDisplayGroup();
            $displayName = $this->translateTemplate((string)$driveSpaceAnchor->labelTemplate, $driveSpaceAnchor->labelPlaceholders);
            if ($driveSpaceAnchor->parentGroupKey !== null) {
                $nesting = DriveSpaceNesting::create(
                    $driveSpaceAnchor->parentGroupKey,
                    (string)$driveSpaceAnchor->parentLabel,
                    (string)$driveSpaceAnchor->roleKey,
                    $this->translateTemplate((string)$driveSpaceAnchor->roleLabelTemplate, $driveSpaceAnchor->roleLabelPlaceholders),
                    $driveSpaceAnchor->sortRank
                );
            }
        } else {
            $displayGroup = static::GROUP_UNASSIGNED;
            if ($storedTitle === '') {
                $displayName = $this->translate(static::LABEL_FALLBACK, ['id' => (string)($driveSpace->id ?? '')]);
            } elseif ($driveSpaceAnchor->isGone) {
                $driveDeletedLabelTemplate = $this->getDriveSpaceAnchorsService()->getDeletedLabelTemplate($driveSpaceAnchor->anchorKind);
                $deletedLabelPlaceholders = array_map($this->translate(...), $driveDeletedLabelTemplate->placeholders);
                $displayName = $this->translate($driveDeletedLabelTemplate->template, ['name' => $storedTitle] + $deletedLabelPlaceholders);
            } else {
                $displayName = $storedTitle;
            }
        }
        $groupLabelText = $this->getGroupLabels()[$displayGroup] ?? null;
        return DriveSpaceLabel::create(
            $displayGroup,
            $displayName,
            $groupLabelText !== null ? $this->translate($groupLabelText) : $this->buildKindGroupLabel($driveSpace),
            $nesting
        );
    }

    /**
     * The English label of each group code ({@see self::translate()}): the package's codes; a host adds its own
     * (`[...] + parent::getGroupLabels()`). A code without a label here (`LIBRARY`, a kind) takes the kind's `label` of
     * the drive service (L2 `spaceKinds`).
     *
     * @return array<string, string>
     */
    public function getGroupLabels(): array
    {
        return [
            static::GROUP_UNASSIGNED => static::LABEL_GROUP_UNASSIGNED,
            static::GROUP_TESTS => static::LABEL_GROUP_TESTS,
            DriveSpaceAnchor::KIND_PERSON => static::LABEL_GROUP_PERSONAL,
            DriveSpaceAnchor::KIND_SHARED_AUDIENCE => static::LABEL_GROUP_SHARED_AUDIENCE,
        ];
    }

    /**
     * The case and run of an eval scratch space: its space key `evalScratch:<workspace key>` (else its title `eval
     * <key>`) is the eval runner's workspace key `eval-<case>[-r<repetition>]-<run token>` (ddd-agents
     * AgentEvalRunnerService::buildWorkspaceKeyOfCase()), named `<case> #<repetition> (<run token>)`; another key is
     * shown as it is, an empty one by the space's id.
     */
    public static function buildEvalScratchName(DriveSpace $driveSpace): string
    {
        $spaceKey = (string)($driveSpace->spaceKey ?? '');
        $workspaceKey = str_starts_with($spaceKey, static::EVAL_SCRATCH_SPACE_KEY_PREFIX)
            ? trim(substr($spaceKey, strlen(static::EVAL_SCRATCH_SPACE_KEY_PREFIX)))
            : '';
        if ($workspaceKey === '') {
            $workspaceKey = trim((string)preg_replace('/^eval\s+/', '', trim((string)($driveSpace->title ?? ''))));
        }
        if ($workspaceKey === '') {
            return '#' . (string)($driveSpace->id ?? '');
        }
        if (preg_match('/^eval-(.+?)(?:-r(\d+))?-([a-z0-9]+)$/', $workspaceKey, $workspaceKeyMatches) !== 1) {
            return $workspaceKey;
        }
        $repetition = $workspaceKeyMatches[2] !== '' ? ' #' . $workspaceKeyMatches[2] : '';
        return $workspaceKeyMatches[1] . $repetition . ' (' . $workspaceKeyMatches[3] . ')';
    }

    /**
     * The title stored on an anchored space: its anchor's label in {@see DriveSpaceAnchorsService::getStoredTitleLanguageCode()},
     * the record read without rights (the title is the same for everyone), so the space stays understandable once the
     * record is gone. Null when no record names the space (no anchor, gone): its title stays.
     */
    public function buildStoredTitleOfSpace(DriveSpace $driveSpace): ?string
    {
        $driveSpaceAnchorsService = $this->getDriveSpaceAnchorsService();
        $labelLanguageCodeBefore = $this->labelLanguageCode;
        $this->labelLanguageCode = $driveSpaceAnchorsService->getStoredTitleLanguageCode();
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            $driveSpaceAnchor = $driveSpaceAnchorsService->resolveAnchor($driveSpace);
            if ($driveSpaceAnchor === null || !$driveSpaceAnchor->hasLabel()) {
                return null;
            }
            return $this->translateTemplate((string)$driveSpaceAnchor->labelTemplate, $driveSpaceAnchor->labelPlaceholders);
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
            $this->labelLanguageCode = $labelLanguageCodeBefore;
        }
    }

    /** {@see self::buildStoredTitleOfSpace()} for a space not created yet, by its kind and key */
    public function buildStoredTitleOfSpaceKey(string $spaceKind, string $spaceKey): ?string
    {
        $driveSpace = DriveSpace::newInstance();
        $driveSpace->spaceKind = $spaceKind;
        $driveSpace->spaceKey = $spaceKey;
        return $this->buildStoredTitleOfSpace($driveSpace);
    }

    /** Whether an operator may rename the space: only a kind the host or the drive does not title ({@see DriveSpaceAnchorsService::getSpaceKindsWithSystemTitle()}) */
    public function isSpaceTitleEditable(DriveSpace $driveSpace): bool
    {
        return !in_array((string)($driveSpace->spaceKind ?? ''), $this->getDriveSpaceAnchorsService()->getSpaceKindsWithSystemTitle(), true);
    }

    /**
     * Renames a space whose title no record sets (a library, a free space) for an operator with the MANAGE right on it
     * (`POST …/spaces/{driveSpaceId}/title`). Whitespace is collapsed.
     *
     * @throws NotFoundException the caller cannot read the space
     * @throws ForbiddenException the caller does not manage it
     * @throws BadRequestException a space whose title follows its record, an empty or too long title
     */
    public function renameSpace(int $driveSpaceId, string $title): DriveSpace
    {
        $driveSpace = $this->requireSpaceWithRight($driveSpaceId, DriveScopeGrant::RIGHT_MANAGE);
        if (!$this->isSpaceTitleEditable($driveSpace)) {
            throw new BadRequestException('The name of this space follows its record and cannot be changed here.');
        }
        $title = trim((string)preg_replace('/\s+/u', ' ', $title));
        if ($title === '') {
            throw new BadRequestException('A space needs a name.');
        }
        if (mb_strlen($title) > static::MAX_TITLE_LENGTH) {
            // a literal (a host's text export reads it): keep the number in step with MAX_TITLE_LENGTH
            throw new BadRequestException('The name of a space has at most 120 characters.');
        }
        return $this->updateStoredTitle($driveSpace, $title);
    }

    /** Writes a space's title as the host (K4, SYSTEM); the space's label is built again */
    public function updateStoredTitle(DriveSpace $driveSpace, string $title): DriveSpace
    {
        unset($this->spaceLabelsBySpaceId[(int)$driveSpace->id]);
        return $this->updateSpaceLimits($driveSpace, null, null, null, $title);
    }

    /** The anchor of a space for its label (the caller's rights); a host's lookup failure leaves the package's label */
    protected function resolveAnchorOfSpace(DriveSpace $driveSpace): ?DriveSpaceAnchor
    {
        return $this->getDriveSpaceAnchorsService()->resolveAnchor($driveSpace);
    }

    /**
     * The label of a space without anchor (not a library, not an eval scratch space; {@see DriveSpaceAnchorsService::resolveAnchor()}
     * answered null): the kind in upper case as its group, its title ({@see DriveSpace::buildDisplayTitle()}), the
     * kind's label of the drive service. A host that lists such spaces in a group of its own overrides it (e.g.
     * {@see self::GROUP_UNASSIGNED}).
     */
    protected function buildUnanchoredSpaceLabel(DriveSpace $driveSpace): DriveSpaceLabel
    {
        $spaceKind = trim((string)($driveSpace->spaceKind ?? ''));
        return DriveSpaceLabel::create(
            $spaceKind !== '' ? strtoupper($spaceKind) : null,
            $driveSpace->buildDisplayTitle(),
            $this->buildKindGroupLabel($driveSpace)
        );
    }

    /**
     * A template of an anchor ({@see self::translate()}); a template that is one bare placeholder (`%name%`: a record's
     * own name) is no text and is not translated.
     *
     * @param array<string, string> $placeholders
     */
    protected function translateTemplate(string $template, array $placeholders = []): string
    {
        if (preg_match('/^%([A-Za-z0-9_]+)%$/', $template, $placeholderMatches) === 1) {
            return (string)($placeholders[$placeholderMatches[1]] ?? '');
        }
        return $this->translate($template, $placeholders);
    }

    /** The kind's `label` of the drive service (L2 `spaceKinds`), else null */
    protected function buildKindGroupLabel(DriveSpace $driveSpace): ?string
    {
        $groupLabel = $driveSpace->getSpaceKindSetting('label');
        return is_string($groupLabel) && $groupLabel !== '' ? $groupLabel : null;
    }

    /**
     * A label text in the label language ({@see self::$labelLanguageCode}, null = the caller's): the English text with
     * its placeholders by default. A host overrides it with its translations (e.g. `__('web.' . $englishText)`); the
     * texts are the `LABEL_*` constants of this service and of {@see DriveSpaceAnchorsService}, and its anchors' templates.
     *
     * @param array<string, string> $placeholders %name% values
     */
    protected function translate(string $englishText, array $placeholders = []): string
    {
        foreach ($placeholders as $placeholderName => $placeholderValue) {
            $englishText = str_replace('%' . $placeholderName . '%', (string)$placeholderValue, $englishText);
        }
        return $englishText;
    }

    /**
     * The copy name templates of a copy (`nodes/copy`, connected drives' `items/copy`) in the label language: the
     * placeholders stay for the service to fill
     */
    public function buildCopyNameTemplates(): DriveCopyNameTemplates
    {
        $copyNameTemplate = $this->translate(static::LABEL_COPY_NAME, ['name' => '%name%']);
        $copyNameTemplateNumbered = $this->translate(static::LABEL_COPY_NAME_NUMBERED, ['name' => '%name%', 'number' => '%number%']);
        // a translation that lost a placeholder is not used
        return DriveCopyNameTemplates::create(
            str_contains($copyNameTemplate, '%name%') ? $copyNameTemplate : static::LABEL_COPY_NAME,
            str_contains($copyNameTemplateNumbered, '%name%') && str_contains($copyNameTemplateNumbered, '%number%') ? $copyNameTemplateNumbered : static::LABEL_COPY_NAME_NUMBERED
        );
    }

    /**
     * The name a copy takes among `$takenNames`: its own while free, else the copy name, then the numbered one
     *
     * @param string[] $takenNames
     */
    public static function findFreeCopyName(string $name, bool $isFile, array $takenNames, string $copyNameTemplate, string $copyNameTemplateNumbered): string
    {
        $takenNames = array_flip($takenNames);
        if (!isset($takenNames[$name])) {
            return $name;
        }
        $extensionPosition = $isFile ? strrpos($name, '.') : false;
        $baseName = $extensionPosition !== false && $extensionPosition > 0 ? substr($name, 0, $extensionPosition) : $name;
        $extension = $extensionPosition !== false && $extensionPosition > 0 ? substr($name, $extensionPosition) : '';
        $candidateName = str_replace('%name%', $baseName, $copyNameTemplate) . $extension;
        for ($number = 2; isset($takenNames[$candidateName]) && $number < 1000; $number++) {
            $candidateName = str_replace(['%name%', '%number%'], [$baseName, (string)$number], $copyNameTemplateNumbered) . $extension;
        }
        return $candidateName;
    }

    /**
     * The spaces offered to the caller in the audience it acts as ({@see DriveSpaceAnchorsService::findSpaceOffers()}),
     * once per request and audience; offers with an invalid key or without label are left out.
     */
    public function findSpaceOffers(): DriveSpaceOffers
    {
        $audience = $this->getCurrentAudience();
        if (isset($this->spaceOffersByAudience[$audience])) {
            return $this->spaceOffersByAudience[$audience];
        }
        $driveSpaceOffers = new DriveSpaceOffers();
        foreach ($this->getDriveSpaceAnchorsService()->findSpaceOffers($audience)->getElements() as $driveSpaceOffer) {
            if (preg_match(DriveSpaceOffer::OFFER_KEY_PATTERN, $driveSpaceOffer->offerKey) === 1 && trim($driveSpaceOffer->labelTemplate) !== ''
                && $driveSpaceOffers->findOfferOfKey($driveSpaceOffer->offerKey) === null) {
                $driveSpaceOffers->add($driveSpaceOffer);
            }
        }
        $this->spaceOffersByAudience[$audience] = $driveSpaceOffers;
        return $driveSpaceOffers;
    }

    /**
     * Names a listed space by the offer that stands for it (same space key): the offer's key, label and group on the
     * list item ({@see DriveSpaceListItem::$offerKey}); every other item stays as it is.
     */
    public function applySpaceOfferToItem(DriveSpace $driveSpace, DriveSpaceListItem $driveSpaceListItem): void
    {
        $spaceKey = $driveSpace->spaceKey ?? null;
        if ($spaceKey === null || $spaceKey === '') {
            return;
        }
        foreach ($this->findSpaceOffers()->getElements() as $driveSpaceOffer) {
            if ($driveSpaceOffer->spaceKey !== $spaceKey) {
                continue;
            }
            $driveSpaceListItem->offerKey = $driveSpaceOffer->offerKey;
            $driveSpaceListItem->displayName = $this->translateTemplate($driveSpaceOffer->labelTemplate, $driveSpaceOffer->labelPlaceholders);
            if ($driveSpaceOffer->parentGroupKey !== null) {
                $driveSpaceListItem->parentGroupKey = $driveSpaceOffer->parentGroupKey;
                $driveSpaceListItem->parentLabel = $driveSpaceOffer->parentLabel;
                $driveSpaceListItem->roleKey = $driveSpaceOffer->roleKey;
                $driveSpaceListItem->roleLabel = $this->translateTemplate((string)$driveSpaceOffer->roleLabelTemplate, $driveSpaceOffer->roleLabelPlaceholders);
                $driveSpaceListItem->sortRank = $driveSpaceOffer->sortRank;
            }
            if ($driveSpaceOffer->displayGroup !== null) {
                $driveSpaceListItem->displayGroup = $driveSpaceOffer->displayGroup;
                $groupLabelText = $this->getGroupLabels()[$driveSpaceOffer->displayGroup] ?? null;
                $driveSpaceListItem->groupLabel = $groupLabelText !== null ? $this->translate($groupLabelText) : $driveSpaceListItem->groupLabel;
            }
            return;
        }
    }

    /**
     * The offered spaces that do not exist yet among `$driveSpaces` (no space of the offer's key is listed), as entries
     * of a space list: their name and group, and where each stands in the order of `$driveSpaceListItems` (sorted by
     * {@see self::compareSpaceListItems()}). Builds nothing on the drive service: listing never creates a space.
     *
     * @param DriveSpace[] $driveSpaces the listed spaces
     */
    public function buildOfferedSpaceListItems(DriveSpaceListItems $driveSpaceListItems, array $driveSpaces): DriveSpaceOfferListItems
    {
        $listedSpaceKeys = [];
        foreach ($driveSpaces as $driveSpace) {
            if ($driveSpace instanceof DriveSpace && ($driveSpace->spaceKey ?? null) !== null) {
                $listedSpaceKeys[(string)$driveSpace->spaceKey] = true;
            }
        }
        $driveSpaceOfferListItems = new DriveSpaceOfferListItems();
        foreach ($this->findSpaceOffers()->getElements() as $driveSpaceOffer) {
            if ($driveSpaceOffer->spaceKey !== null && isset($listedSpaceKeys[$driveSpaceOffer->spaceKey])) {
                continue;
            }
            $driveSpaceOfferListItem = new DriveSpaceOfferListItem();
            $driveSpaceOfferListItem->offerKey = $driveSpaceOffer->offerKey;
            $driveSpaceOfferListItem->displayName = $this->translateTemplate($driveSpaceOffer->labelTemplate, $driveSpaceOffer->labelPlaceholders);
            $driveSpaceOfferListItem->displayGroup = $driveSpaceOffer->displayGroup;
            $groupLabelText = $driveSpaceOffer->displayGroup !== null ? ($this->getGroupLabels()[$driveSpaceOffer->displayGroup] ?? null) : null;
            $driveSpaceOfferListItem->groupLabel = $groupLabelText !== null ? $this->translate($groupLabelText) : null;
            if ($driveSpaceOffer->parentGroupKey !== null) {
                $driveSpaceOfferListItem->parentGroupKey = $driveSpaceOffer->parentGroupKey;
                $driveSpaceOfferListItem->parentLabel = $driveSpaceOffer->parentLabel;
                $driveSpaceOfferListItem->roleKey = $driveSpaceOffer->roleKey;
                $driveSpaceOfferListItem->roleLabel = $this->translateTemplate((string)$driveSpaceOffer->roleLabelTemplate, $driveSpaceOffer->roleLabelPlaceholders);
                $driveSpaceOfferListItem->sortRank = $driveSpaceOffer->sortRank;
            }
            $driveSpaceOfferListItem->listPosition = $this->findListPositionOfOffer($driveSpaceOfferListItem, $driveSpaceListItems);
            $driveSpaceOfferListItems->add($driveSpaceOfferListItem);
        }
        return $driveSpaceOfferListItems;
    }

    /**
     * Opens an offered space: creates it the first time ({@see DriveSpaceAnchorsService::createOfferedSpace()},
     * idempotent), answers the existing one after that. Only an offer the caller has in the audience it acts as: one of
     * the list ({@see self::findSpaceOffers()}) or one the host answers by key
     * ({@see DriveSpaceAnchorsService::findSpaceOfferOfKey()}).
     *
     * @throws NotFoundException the caller is offered nothing under this key
     * @throws Exception
     */
    public function openOfferedSpace(string $offerKey): DriveSpace
    {
        $driveSpaceOffer = $this->findSpaceOffers()->findOfferOfKey($offerKey);
        if ($driveSpaceOffer === null && preg_match(DriveSpaceOffer::OFFER_KEY_PATTERN, $offerKey) === 1) {
            // an offer the list leaves out (e.g. an old record's space opened from the record's own page)
            $driveSpaceOffer = $this->getDriveSpaceAnchorsService()->findSpaceOfferOfKey($this->getCurrentAudience(), $offerKey);
            if ($driveSpaceOffer !== null && ($driveSpaceOffer->offerKey !== $offerKey || trim($driveSpaceOffer->labelTemplate) === '')) {
                $driveSpaceOffer = null;
            }
        }
        if ($driveSpaceOffer === null) {
            throw new NotFoundException('No drive space is offered under this key.');
        }
        $driveSpace = $this->getDriveSpaceAnchorsService()->createOfferedSpace($driveSpaceOffer);
        // the offers of this request named no space yet: the next list names the new one
        $this->spaceOffersByAudience = [];
        return $driveSpace;
    }

    /** The number of listed spaces the offered entry follows in the list's order */
    protected function findListPositionOfOffer(DriveSpaceOfferListItem $driveSpaceOfferListItem, DriveSpaceListItems $driveSpaceListItems): int
    {
        $comparableListItem = new DriveSpaceListItem();
        $comparableListItem->displayName = $driveSpaceOfferListItem->displayName;
        $comparableListItem->displayGroup = $driveSpaceOfferListItem->displayGroup;
        $comparableListItem->offerKey = $driveSpaceOfferListItem->offerKey;
        $comparableListItem->parentGroupKey = $driveSpaceOfferListItem->parentGroupKey;
        $comparableListItem->parentLabel = $driveSpaceOfferListItem->parentLabel;
        $comparableListItem->sortRank = $driveSpaceOfferListItem->sortRank;
        $listPosition = 0;
        foreach ($driveSpaceListItems->getElements() as $driveSpaceListItem) {
            if ($this->compareSpaceListItems($driveSpaceListItem, $comparableListItem) < 0) {
                $listPosition++;
            }
        }
        return $listPosition;
    }

    protected function getDriveSpaceAnchorsService(): DriveSpaceAnchorsService
    {
        /** @var DriveSpaceAnchorsService $driveSpaceAnchorsService */
        $driveSpaceAnchorsService = DDDService::instance()->getService(DriveSpaceAnchorsService::class);
        return $driveSpaceAnchorsService;
    }

    /**
     * The order of a space list (`spaces/list`): by {@see getSpaceDisplayGroupRank()} of the group code, then the group
     * code, then a space an offer names on its own first ({@see DriveSpaceListItem::$offerKey} without nesting: the
     * caller's own space), then the
     * entry the space is nested under (its label, then its key; spaces on their own first by name), its rank there, then
     * the display name (case-insensitive), then the id. Override the rank for the application's group order, or this
     * comparison for a different order altogether.
     */
    public function compareSpaceListItems(DriveSpaceListItem $driveSpaceListItem, DriveSpaceListItem $otherDriveSpaceListItem): int
    {
        return [
                $this->getSpaceDisplayGroupRank($driveSpaceListItem->displayGroup),
                (string)$driveSpaceListItem->displayGroup,
                $driveSpaceListItem->offerKey !== null && $driveSpaceListItem->parentGroupKey === null ? 0 : 1,
                mb_strtolower((string)($driveSpaceListItem->parentLabel ?? $driveSpaceListItem->displayName)),
                (string)($driveSpaceListItem->parentGroupKey ?? ''),
                $driveSpaceListItem->sortRank,
                mb_strtolower($driveSpaceListItem->displayName),
                $driveSpaceListItem->id,
            ] <=> [
                $this->getSpaceDisplayGroupRank($otherDriveSpaceListItem->displayGroup),
                (string)$otherDriveSpaceListItem->displayGroup,
                $otherDriveSpaceListItem->offerKey !== null && $otherDriveSpaceListItem->parentGroupKey === null ? 0 : 1,
                mb_strtolower((string)($otherDriveSpaceListItem->parentLabel ?? $otherDriveSpaceListItem->displayName)),
                (string)($otherDriveSpaceListItem->parentGroupKey ?? ''),
                $otherDriveSpaceListItem->sortRank,
                mb_strtolower($otherDriveSpaceListItem->displayName),
                $otherDriveSpaceListItem->id,
            ];
    }

    /**
     * The rank of a group code in a space list (lower first). Default: the order of the space kinds the drive service
     * names (L2; a code is the kind in upper case, `LIBRARY` included), unknown codes after them, then `UNASSIGNED` and
     * `TESTS`, no group last. A host with its own group codes overrides it.
     */
    public function getSpaceDisplayGroupRank(?string $displayGroup): int
    {
        if ($displayGroup === null || $displayGroup === '') {
            return PHP_INT_MAX;
        }
        if ($displayGroup === static::GROUP_UNASSIGNED || $displayGroup === static::GROUP_TESTS) {
            return PHP_INT_MAX - ($displayGroup === static::GROUP_UNASSIGNED ? 3 : 2);
        }
        $rank = 0;
        foreach ($this->getDriveServiceSettingsService()->getSettings()->spaceKinds->getElements() as $driveSpaceKindSettings) {
            if (strtoupper($driveSpaceKindSettings->kind) === $displayGroup) {
                return $rank;
            }
            $rank++;
        }
        return PHP_INT_MAX - 4;
    }

    /**
     * The space of a B2/K1/K2/B3/K3/K4 answer
     *
     * @throws NotFoundException when the answer carries none
     */
    public function requireSpaceOfAnswer(DriveServiceResponse $driveServiceResponse): DriveSpace
    {
        $driveSpace = $driveServiceResponse->hydrate('driveSpace', DriveSpace::class);
        if (!$driveSpace instanceof DriveSpace) {
            throw new NotFoundException('The drive service answered no space.');
        }
        return $driveSpace;
    }

    /**
     * B2: the space and its item (rights of the caller), both null when the caller cannot read it
     *
     */
    protected function findSpaceAndItem(int $driveSpaceId): DriveSpaceAnswer
    {
        $driveSpaceAnswer = new DriveSpaceAnswer();
        if ($driveSpaceId <= 0) {
            return $driveSpaceAnswer;
        }
        try {
            $driveServiceResponse = $this->readFromService('GET', '/spaces/' . $driveSpaceId);
        } catch (DriveServiceNotFoundException) {
            return $driveSpaceAnswer;
        }
        $driveSpace = $driveServiceResponse->hydrate('driveSpace', DriveSpace::class);
        $driveSpaceListItem = $driveServiceResponse->hydrate('item', DriveSpaceListItem::class);
        $driveSpaceAnswer->driveSpace = $driveSpace instanceof DriveSpace ? $driveSpace : null;
        $driveSpaceAnswer->driveSpaceListItem = $driveSpaceListItem instanceof DriveSpaceListItem ? $driveSpaceListItem : null;
        return $driveSpaceAnswer;
    }

    /** Whether the item (the service's answer for the current caller) carries `$right`; a SYSTEM call holds every right */
    protected function isRightInItem(DriveSpace $driveSpace, ?DriveSpaceListItem $driveSpaceListItem, string $right): bool
    {
        if ($right === DriveScopeGrant::RIGHT_READ) {
            return true;
        }
        if ($this->isSystemCallContext()) {
            return $this->isRightAllowedForAudience($driveSpace, $right, $this->getCurrentAudience());
        }
        return match ($right) {
            DriveScopeGrant::RIGHT_WRITE => (bool)($driveSpaceListItem?->canWrite ?? false),
            DriveScopeGrant::RIGHT_MANAGE => (bool)($driveSpaceListItem?->canManage ?? false),
            DriveScopeGrant::RIGHT_EMPTY_TRASH => (bool)($driveSpaceListItem?->canEmptyTrash() ?? false),
            default => false,
        };
    }

    /**
     * B1
     *
     * @throws Exception
     */
    protected function listSpaces(): DriveSpacesAnswer
    {
        return $this->readSpacesAnswer($this->readFromService('GET', '/spaces/list'));
    }

    /**
     * B4 (K5 in a SYSTEM call)
     *
     * @param array<string, mixed> $body
     * @throws Exception
     */
    protected function querySpaces(array $body): DriveSpacesAnswer
    {
        $path = $this->isSystemCallContext() ? '/system/spaces/query' : '/spaces/query';
        return $this->readSpacesAnswer($this->readFromService('POST', $path, [], $body));
    }

    protected function readSpacesAnswer(DriveServiceResponse $driveServiceResponse): DriveSpacesAnswer
    {
        $driveSpacesAnswer = new DriveSpacesAnswer();
        $driveSpaces = $driveServiceResponse->hydrate('driveSpaces', DriveSpaces::class);
        $driveSpaceListItems = $driveServiceResponse->hydrate('items', DriveSpaceListItems::class);
        if ($driveSpaces instanceof DriveSpaces) {
            $driveSpacesAnswer->driveSpaces = $driveSpaces;
        }
        if ($driveSpaceListItems instanceof DriveSpaceListItems) {
            $driveSpacesAnswer->driveSpaceListItems = $driveSpaceListItems;
        }
        return $driveSpacesAnswer;
    }

    /** The service's items with the host's display name, group label and group code, sorted ({@see compareSpaceListItems()}) */
    protected function applyHostLabels(DriveSpaces $driveSpaces, DriveSpaceListItems $driveSpaceListItems): DriveSpaceListItems
    {
        $driveSpacesById = [];
        foreach ($driveSpaces->getElements() as $driveSpace) {
            $driveSpacesById[(int)$driveSpace->id] = $driveSpace;
        }
        foreach ($driveSpaceListItems->getElements() as $driveSpaceListItem) {
            if (isset($driveSpacesById[$driveSpaceListItem->id])) {
                $this->applyHostLabelsToItem($driveSpacesById[$driveSpaceListItem->id], $driveSpaceListItem);
            }
        }
        $driveSpaceListItems->sort([$this, 'compareSpaceListItems']);
        return $driveSpaceListItems;
    }

    protected function applyHostLabelsToItem(DriveSpace $driveSpace, DriveSpaceListItem $driveSpaceListItem): void
    {
        $driveSpaceListItem->displayName = $this->buildSpaceDisplayName($driveSpace);
        $driveSpaceListItem->groupLabel = $this->buildSpaceGroupLabel($driveSpace);
        $driveSpaceListItem->displayGroup = $this->buildSpaceDisplayGroup($driveSpace);
        $this->applySpaceNestingToItem($driveSpace, $driveSpaceListItem);
    }

    public function getDriveServiceSettingsService(): DriveServiceSettingsService
    {
        /** @var DriveServiceSettingsService $driveServiceSettingsService */
        $driveServiceSettingsService = DDDService::instance()->getService(DriveServiceSettingsService::class);
        return $driveServiceSettingsService;
    }

    /** The labels and space offers of the previous scope: forgotten on a scope switch, the caller is the staff again */
    public function resetStateForScopeChange(): void
    {
        $this->reset();
    }
}
