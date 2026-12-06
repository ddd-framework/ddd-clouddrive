<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Contexts;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * Rights on every space that carries one of the scope keys (claim `scopeGrants`). A key ending in `:*` matches
 * by prefix. A right implies the lower ones (MANAGE ⊃ WRITE ⊃ READ); {@see self::withImpliedRights()} spells them out.
 * `canEmptyTrash` adds {@see self::RIGHT_EMPTY_TRASH} beside WRITE: empty the trash and purge trashed entries,
 * whoever trashed them, without anything else of MANAGE (settings, limits, version purges of live files).
 */
class DriveScopeGrant extends ValueObject
{
    public const string RIGHT_READ = 'READ';
    public const string RIGHT_WRITE = 'WRITE';
    public const string RIGHT_MANAGE = 'MANAGE';

    /**
     * @var string Empty a space's trash and purge its trashed entries: implied by MANAGE, or given beside WRITE by
     *     `canEmptyTrash`. Not a rank of {@see self::RIGHTS_IN_ORDER}: a claim never names it in `rights` (a service
     *     before 0.13 refuses an unknown right; it ignores the unknown key `canEmptyTrash` and keeps requiring MANAGE)
     */
    public const string RIGHT_EMPTY_TRASH = 'EMPTY_TRASH';

    /** @var string[] Lowest first */
    public const array RIGHTS_IN_ORDER = [self::RIGHT_READ, self::RIGHT_WRITE, self::RIGHT_MANAGE];

    /** @var string[] Scope keys, e.g. `worldFiles:12`, `agentDrive:account:7`, `worldFiles:*` */
    public array $scopeKeys = [];

    /** @var string[] READ, WRITE, MANAGE */
    public array $rights = [];

    /** @var bool With WRITE: also {@see self::RIGHT_EMPTY_TRASH} (claim key `canEmptyTrash`); ignored without WRITE */
    public bool $canEmptyTrash = false;

    /**
     * `$rights` may name {@see self::RIGHT_EMPTY_TRASH}: it sets `canEmptyTrash` and implies WRITE (as `$canEmptyTrash`
     * does)
     *
     * @param string[] $scopeKeys
     * @param string[] $rights
     */
    public static function create(array $scopeKeys, array $rights, bool $canEmptyTrash = false): static
    {
        $driveScopeGrant = new static();
        $driveScopeGrant->scopeKeys = array_values(array_unique($scopeKeys));
        $driveScopeGrant->canEmptyTrash = $canEmptyTrash || in_array(self::RIGHT_EMPTY_TRASH, $rights, true);
        if ($driveScopeGrant->canEmptyTrash) {
            $rights[] = self::RIGHT_WRITE;
        }
        $driveScopeGrant->rights = static::withImpliedRights($rights);
        return $driveScopeGrant;
    }

    /** Whether the grant gives EMPTY_TRASH: MANAGE, or WRITE with `canEmptyTrash` */
    public function grantsEmptyTrash(): bool
    {
        $impliedRights = static::withImpliedRights($this->rights);
        return in_array(self::RIGHT_MANAGE, $impliedRights, true)
            || ($this->canEmptyTrash && in_array(self::RIGHT_WRITE, $impliedRights, true));
    }

    /**
     * The rights given plus every lower right, in the order of {@see self::RIGHTS_IN_ORDER}; unknown names are dropped
     *
     * @param string[] $rights
     * @return string[]
     */
    public static function withImpliedRights(array $rights): array
    {
        $highestIndex = -1;
        foreach ($rights as $right) {
            $index = array_search($right, self::RIGHTS_IN_ORDER, true);
            if ($index !== false && $index > $highestIndex) {
                $highestIndex = $index;
            }
        }
        return array_slice(self::RIGHTS_IN_ORDER, 0, $highestIndex + 1);
    }

    /** Whether the grant gives `$right` (READ, WRITE, MANAGE, EMPTY_TRASH) on a space with the scope key `$scopeKey` */
    public function grants(string $scopeKey, string $right): bool
    {
        $isRightGiven = $right === self::RIGHT_EMPTY_TRASH
            ? $this->grantsEmptyTrash()
            : in_array($right, static::withImpliedRights($this->rights), true);
        if (!$isRightGiven) {
            return false;
        }
        foreach ($this->scopeKeys as $grantedScopeKey) {
            if ($grantedScopeKey === $scopeKey) {
                return true;
            }
            if (str_ends_with($grantedScopeKey, ':*') && str_starts_with($scopeKey, substr($grantedScopeKey, 0, -1))) {
                return true;
            }
        }
        return false;
    }

    /** @return array{scopeKeys: string[], rights: string[], canEmptyTrash?: true} the claim form (`canEmptyTrash` only when it adds to WRITE) */
    public function toClaim(): array
    {
        $claim = ['scopeKeys' => array_values($this->scopeKeys), 'rights' => static::withImpliedRights($this->rights)];
        if ($this->canEmptyTrash && in_array(self::RIGHT_WRITE, $claim['rights'], true) && !in_array(self::RIGHT_MANAGE, $claim['rights'], true)) {
            $claim['canEmptyTrash'] = true;
        }
        return $claim;
    }
}
