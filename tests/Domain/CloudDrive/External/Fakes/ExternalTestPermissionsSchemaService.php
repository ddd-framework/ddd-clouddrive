<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\External\Fakes;

use DDD\Domain\AI\Services\Connections\AgentConnectionPermissionsSchemaService;

/**
 * The schema check of the connection permissions without a database: the columns of the permissions management are
 * missing (the state before its DDL), so every connection behaves as before and no table is probed.
 */
class ExternalTestPermissionsSchemaService extends AgentConnectionPermissionsSchemaService
{
    public function hasConnectionPermissionColumns(): bool
    {
        return false;
    }

    public function hasPermissionChangesTable(): bool
    {
        return false;
    }

    public function hasActionAccessKindColumn(): bool
    {
        return false;
    }

    protected function probeTable(string $tableName, array $columnNames): ?string
    {
        return "table $tableName is missing (no database in the tests)";
    }

    protected function readCompleteVerdictFromCache(string $cacheKey): bool
    {
        return false;
    }

    protected function writeCompleteVerdictToCache(string $cacheKey): void
    {
    }
}
