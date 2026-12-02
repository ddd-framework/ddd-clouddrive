<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Contexts;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * The scope grants of one call context
 *
 * @property DriveScopeGrant[] $elements
 * @method DriveScopeGrant[] getElements()
 * @method DriveScopeGrant|null first()
 */
class DriveScopeGrants extends ObjectSet
{
    /** Whether any grant gives `$right` on a space with one of `$scopeKeys` */
    public function grantsAny(array $scopeKeys, string $right): bool
    {
        foreach ($this->getElements() as $driveScopeGrant) {
            foreach ($scopeKeys as $scopeKey) {
                if ($driveScopeGrant->grants((string)$scopeKey, $right)) {
                    return true;
                }
            }
        }
        return false;
    }

    /** @return array<int, array{scopeKeys: string[], rights: string[]}> */
    public function toClaims(): array
    {
        return array_map(static fn(DriveScopeGrant $driveScopeGrant): array => $driveScopeGrant->toClaim(), array_values($this->getElements()));
    }
}
