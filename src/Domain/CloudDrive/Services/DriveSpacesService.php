<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services;

use DDD\Domain\Base\Entities\EntitySet;
use DDD\Domain\Base\Services\EntitiesService;
use DDD\Domain\CloudDrive\Entities\Contexts\DriveScopeGrant;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpaceAnswer;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpaceListItem;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpaceListItems;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpaceQuota;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpaces;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpacesAnswer;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpaceUsage;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceNotFoundException;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceCallsTrait;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceResponse;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\Exception;
use DDD\Infrastructure\Exceptions\ForbiddenException;
use DDD\Infrastructure\Exceptions\NotFoundException;
use DDD\Infrastructure\Services\DDDService;
use Symfony\Contracts\Service\ResetInterface;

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
class DriveSpacesService extends EntitiesService implements ResetInterface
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

    /** A Messenger job starts as the staff (a host's job reset calls this; Core's worker-state reset interface comes with a later Core) */
    public function resetWorkerStateForNewJob(): void
    {
        $this->getDriveCallContextsService()->setCurrentAudience(DriveSpace::AUDIENCE_INTERNAL);
    }

    /** A request of a long-running runtime starts as the staff (kernel.reset) */
    public function reset(): void
    {
        $this->getDriveCallContextsService()->setCurrentAudience(DriveSpace::AUDIENCE_INTERNAL);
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

    /** One space as a picker shows it, built from the space's own fields (no call; the split from `$driveSpaceUsage`) */
    public function buildSpaceListItem(DriveSpace $driveSpace, bool $canWrite, bool $canManage, ?DriveSpaceUsage $driveSpaceUsage = null): DriveSpaceListItem
    {
        $driveSpaceListItem = new DriveSpaceListItem();
        $driveSpaceListItem->id = (int)$driveSpace->id;
        $driveSpaceListItem->title = $driveSpace->title ?? null;
        $driveSpaceListItem->displayName = $this->buildSpaceDisplayName($driveSpace);
        $driveSpaceListItem->groupLabel = $this->buildSpaceGroupLabel($driveSpace);
        $driveSpaceListItem->displayGroup = $this->buildSpaceDisplayGroup($driveSpace);
        $driveSpaceListItem->spaceKind = $driveSpace->spaceKind ?? null;
        $driveSpaceListItem->audience = $driveSpace->audience ?? null;
        $driveSpaceListItem->rootNodeId = $driveSpace->rootNodeId ?? null;
        $driveSpaceListItem->quota = $this->buildSpaceQuota($driveSpace, $driveSpaceUsage);
        $driveSpaceListItem->canWrite = $canWrite;
        $driveSpaceListItem->canManage = $canManage;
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
     * The name a picker shows for the space. Override in the application (same-path subclass of this service) to show
     * the name of what the space belongs to (its anchor).
     */
    public function buildSpaceDisplayName(DriveSpace $driveSpace): string
    {
        return $driveSpace->buildDisplayTitle();
    }

    /**
     * The group a picker lists the space under: the kind's `label` of the drive service (L2 `spaceKinds`), else null
     * (no group). Override in the application for its own grouping.
     */
    public function buildSpaceGroupLabel(DriveSpace $driveSpace): ?string
    {
        $groupLabel = $driveSpace->getSpaceKindSetting('label');
        return is_string($groupLabel) && $groupLabel !== '' ? $groupLabel : null;
    }

    /**
     * A code of the space's group for ordering and icons: the kind in upper case by default (`default` → `DEFAULT`),
     * null without a kind. Override in the application with its own codes.
     */
    public function buildSpaceDisplayGroup(DriveSpace $driveSpace): ?string
    {
        $spaceKind = trim((string)($driveSpace->spaceKind ?? ''));
        return $spaceKind !== '' ? strtoupper($spaceKind) : null;
    }

    /**
     * The order of a space list (`spaces/list`): by {@see getSpaceDisplayGroupRank()} of the group code, then the group
     * code, then the display name (case-insensitive, natural), then the id. Override the rank for the application's
     * group order, or this comparison for a different order altogether.
     */
    public function compareSpaceListItems(DriveSpaceListItem $driveSpaceListItem, DriveSpaceListItem $otherDriveSpaceListItem): int
    {
        return [
                $this->getSpaceDisplayGroupRank($driveSpaceListItem->displayGroup),
                (string)$driveSpaceListItem->displayGroup,
                mb_strtolower($driveSpaceListItem->displayName),
                $driveSpaceListItem->id,
            ] <=> [
                $this->getSpaceDisplayGroupRank($otherDriveSpaceListItem->displayGroup),
                (string)$otherDriveSpaceListItem->displayGroup,
                mb_strtolower($otherDriveSpaceListItem->displayName),
                $otherDriveSpaceListItem->id,
            ];
    }

    /**
     * The rank of a group code in a space list (lower first). Default: the order of the space kinds the drive service
     * names (L2; a code is the kind in upper case), unknown codes after them, no group last.
     */
    public function getSpaceDisplayGroupRank(?string $displayGroup): int
    {
        if ($displayGroup === null || $displayGroup === '') {
            return PHP_INT_MAX;
        }
        $rank = 0;
        foreach ($this->getDriveServiceSettingsService()->getSettings()->spaceKinds->getElements() as $driveSpaceKindSettings) {
            if (strtoupper($driveSpaceKindSettings->kind) === $displayGroup) {
                return $rank;
            }
            $rank++;
        }
        return PHP_INT_MAX - 1;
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
    }

    public function getDriveServiceSettingsService(): DriveServiceSettingsService
    {
        /** @var DriveServiceSettingsService $driveServiceSettingsService */
        $driveServiceSettingsService = DDDService::instance()->getService(DriveServiceSettingsService::class);
        return $driveServiceSettingsService;
    }
}
