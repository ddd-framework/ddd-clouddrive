<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Contexts;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * Rights on every space that carries one of the scope keys (claim `scopeGrants`). A key ending in `:*` matches
 * by prefix. A right implies the lower ones (MANAGE ⊃ WRITE ⊃ READ); {@see self::withImpliedRights()} spells them out.
 */
class DriveScopeGrant extends ValueObject
{
    public const string RIGHT_READ = 'READ';
    public const string RIGHT_WRITE = 'WRITE';
    public const string RIGHT_MANAGE = 'MANAGE';

    /** @var string[] Lowest first */
    public const array RIGHTS_IN_ORDER = [self::RIGHT_READ, self::RIGHT_WRITE, self::RIGHT_MANAGE];

    /** @var string[] Scope keys, e.g. `worldFiles:12`, `agentDrive:account:7`, `worldFiles:*` */
    public array $scopeKeys = [];

    /** @var string[] READ, WRITE, MANAGE */
    public array $rights = [];

    /**
     * @param string[] $scopeKeys
     * @param string[] $rights
     */
    public static function create(array $scopeKeys, array $rights): static
    {
        $driveScopeGrant = new static();
        $driveScopeGrant->scopeKeys = array_values(array_unique($scopeKeys));
        $driveScopeGrant->rights = static::withImpliedRights($rights);
        return $driveScopeGrant;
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

    /** Whether the grant gives `$right` on a space with the scope key `$scopeKey` */
    public function grants(string $scopeKey, string $right): bool
    {
        if (!in_array($right, static::withImpliedRights($this->rights), true)) {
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

    /** @return array{scopeKeys: string[], rights: string[]} the claim form */
    public function toClaim(): array
    {
        return ['scopeKeys' => array_values($this->scopeKeys), 'rights' => static::withImpliedRights($this->rights)];
    }
}
