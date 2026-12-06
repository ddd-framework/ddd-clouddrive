<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Spaces;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * One space as a space picker draws it: the name to show, the group it is listed under, its kind and audience, the
 * quota, and the caller's rights on it. Display name, group label and group code come from
 * {@see \DDD\Domain\CloudDrive\Services\DriveSpacesService::buildSpaceDisplayName()}, `buildSpaceGroupLabel()` and
 * `buildSpaceDisplayGroup()`; the list order from `compareSpaceListItems()`. An application overrides them with its own.
 */
class DriveSpaceListItem extends ValueObject
{
    public int $id = 0;

    public ?string $title = null;

    public string $displayName = '';

    /** @var string|null The group a picker lists the space under; null = no group */
    public ?string $groupLabel = null;

    /** @var string|null A code of the group for ordering and icons (the host's own codes; default the kind in upper case) */
    public ?string $displayGroup = null;

    /**
     * @var string|null The entry a picker nests the space under inside its group (the host's key, e.g. `world:<id>`): the
     * spaces with the same key are listed under one entry named {@see self::$parentLabel}; null = listed on its own
     */
    public ?string $parentGroupKey = null;

    /** @var string|null The name of the entry of {@see self::$parentGroupKey} (e.g. the World's name) */
    public ?string $parentLabel = null;

    /** @var string|null A code of the space's role under its entry for icons (the host's codes, e.g. INTERNAL, SHARED, CAMPAIGN) */
    public ?string $roleKey = null;

    /** @var string|null The name of the space under its entry (e.g. "Internal", "Shared with partners", a campaign's name) */
    public ?string $roleLabel = null;

    /** @var int The order of the space under its entry (lower first) */
    public int $sortRank = 0;

    public ?string $spaceKind = null;

    /** @var string INTERNAL or SHARED */
    public ?string $audience = null;

    public ?int $rootNodeId = null;

    public DriveSpaceQuota $quota;

    public bool $canWrite = false;

    public bool $canManage = false;

    /**
     * @var bool The caller may empty the space's trash and purge its trashed entries: the manage right, or the write
     *     right with the grant `canEmptyTrash`. A service before 0.4.0 does not send it: read it as `canManage` then
     *     ({@see canEmptyTrash()})
     */
    public bool $canEmptyTrash = false;

    /** Whether the caller may empty the space's trash: `canEmptyTrash`, or `canManage` (which always does) */
    public function canEmptyTrash(): bool
    {
        return $this->canEmptyTrash || $this->canManage;
    }

    /**
     * @var string|null The key of the offer that names this space for the caller (e.g. `personal`, the caller's own
     * space; {@see \DDD\Domain\CloudDrive\Entities\Spaces\Offers\DriveSpaceOffer}): the name and group are the offer's
     * and the space stands first in its group. Null for every other space.
     */
    public ?string $offerKey = null;

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic((string)$this->id);
    }
}
