<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\External\Fakes;

/** The host's names hook of the drive (`findAccountDisplayNames`) with the names of the test */
class TestAccountNamesService
{
    /** @var array<int, string> display names by account id */
    public array $accountDisplayNames = [];

    /**
     * @param int[] $accountIds
     * @return array<int, string>
     */
    public function findAccountDisplayNames(array $accountIds): array
    {
        return array_intersect_key($this->accountDisplayNames, array_flip($accountIds));
    }
}
