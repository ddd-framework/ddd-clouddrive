<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\External\Fakes;

use DDD\Domain\AI\Entities\Connections\AgentConnection;
use DDD\Domain\AI\Entities\Connections\AgentConnectionPermissions;
use DDD\Domain\AI\Entities\Connections\AgentConnectionReleases;
use DDD\Domain\AI\Entities\Connections\AgentConnections;
use DDD\Domain\AI\Services\Connections\Adapters\OAuthAgentConnectionAdapter;
use DDD\Domain\AI\Services\Connections\AgentConnectionPermissionsSchemaService;
use DDD\Domain\AI\Services\Connections\AgentConnectionReach;
use DDD\Domain\AI\Services\Connections\AgentConnectionsService;

/**
 * The connections service on in-memory connections, releases (per connection), permissions and memberships: the
 * access of an account is the real rule of {@see AgentConnectionsService::getAccessOfAccount()}, only the rows come
 * from the test.
 */
class ExternalTestAgentConnectionsService extends AgentConnectionsService
{
    /** @var AgentConnection[] by id */
    public array $connectionsById = [];

    /** @var array<int, AgentConnectionReleases> the active releases by connection id */
    public array $releasesByConnectionId = [];

    public AgentConnectionPermissions $permissions;

    /** @var array<int, int[]> account id => the agent spaces it is a member of */
    public array $memberAgentSpaceIdsByAccountId = [];

    public int $connectionUpdates = 0;

    public function __construct()
    {
        $this->permissions = new AgentConnectionPermissions();
    }

    /** No database: the permissions management's columns count as missing, connections behave as before its DDL */
    protected function getPermissionsSchemaService(): AgentConnectionPermissionsSchemaService
    {
        return new ExternalTestPermissionsSchemaService();
    }

    public function findUsableConnectionsOfAccount(int $accountId, AgentConnectionReach $agentConnectionReach): AgentConnections
    {
        return $this->findConnectionsInStatuses(static::USABLE_LIST_STATUSES);
    }

    public function findListedConnectionsOfAccount(int $accountId, AgentConnectionReach $agentConnectionReach): AgentConnections
    {
        return $this->findConnectionsInStatuses([...static::USABLE_LIST_STATUSES, AgentConnection::STATUS_ERROR]);
    }

    /** The in-memory connections in `$statuses`, as the real finders select them (the access is checked afterwards) */
    protected function findConnectionsInStatuses(array $statuses): AgentConnections
    {
        $agentConnections = AgentConnections::newInstance();
        foreach ($this->connectionsById as $agentConnection) {
            if (in_array((string)$agentConnection->status, $statuses, true)) {
                $agentConnections->add($agentConnection);
            }
        }
        return $agentConnections;
    }

    public function findIgnoringRights(int $agentConnectionId): ?AgentConnection
    {
        return $this->connectionsById[$agentConnectionId] ?? null;
    }

    public function findActiveReleasesOfConnection(AgentConnection $agentConnection): AgentConnectionReleases
    {
        return $this->releasesByConnectionId[(int)$agentConnection->id] ?? new AgentConnectionReleases();
    }

    public function findPermissionsOfConnection(AgentConnection $agentConnection): AgentConnectionPermissions
    {
        return $this->permissions;
    }

    public function isConversationReadByOthers(int $aIConversationId, AgentConnection $agentConnection): bool
    {
        return false;
    }

    public function isSharedChatThread(int $aIConversationId): bool
    {
        return false;
    }

    public function isAccountMemberOfAgentSpace(int $accountId, int $agentSpaceId): bool
    {
        return in_array($agentSpaceId, $this->memberAgentSpaceIdsByAccountId[$accountId] ?? [], true);
    }

    protected function findOAuthAdapterOfConnection(AgentConnection $agentConnection): ?OAuthAgentConnectionAdapter
    {
        return null;
    }

    protected function invalidateReadCache(AgentConnection $agentConnection): void
    {
    }

    protected function executeConnectionUpdate(string $setAndWhereClause, array $parameters): int
    {
        $this->connectionUpdates++;
        return 0;
    }
}
