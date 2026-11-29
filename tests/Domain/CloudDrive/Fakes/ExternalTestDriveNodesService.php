<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\Fakes;

use DDD\Domain\CloudDrive\Services\DriveNodesService;

/** The names of accounts from the test (the host's names hook) */
class ExternalTestDriveNodesService extends DriveNodesService
{
    /** @var array<int, string> display names by account id */
    public array $accountDisplayNames = [];

    public function __construct()
    {
    }

    public function findAccountDisplayNames(array $accountIds): array
    {
        return array_intersect_key($this->accountDisplayNames, array_flip($accountIds));
    }
}
