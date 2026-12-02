<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\External\Fakes;

use DDD\Domain\AI\Entities\Connections\AgentConnection;
use DDD\Domain\AI\Entities\Connections\AgentConnectionDriveRoot;
use DDD\Domain\AI\Entities\Connections\AgentConnectionDriveRoots;
use DDD\Domain\AI\Services\Connections\AgentConnectionDriveReleasesService;

/** The released roots of a connection from the test (display rows only: no access is ever read from them) */
class ExternalTestAgentConnectionDriveReleasesService extends AgentConnectionDriveReleasesService
{
    /** @var AgentConnectionDriveRoot[] by provider item id */
    public array $rootsByItemId = [];

    public function addTestRoot(int $driveRootId, string $itemId, string $itemName, string $status = AgentConnectionDriveRoot::STATUS_ACTIVE): AgentConnectionDriveRoot
    {
        $agentConnectionDriveRoot = AgentConnectionDriveRoot::newInstance();
        $agentConnectionDriveRoot->id = $driveRootId;
        $agentConnectionDriveRoot->itemId = $itemId;
        $agentConnectionDriveRoot->itemName = $itemName;
        $agentConnectionDriveRoot->status = $status;
        return $this->rootsByItemId[$itemId] = $agentConnectionDriveRoot;
    }

    public function findRoot(AgentConnection $agentConnection, string $itemId): ?AgentConnectionDriveRoot
    {
        return $this->rootsByItemId[$itemId] ?? null;
    }

    public function findRootsOfConnection(AgentConnection $agentConnection, bool $withRevoked = false): AgentConnectionDriveRoots
    {
        $agentConnectionDriveRoots = AgentConnectionDriveRoots::newInstance();
        foreach ($this->rootsByItemId as $agentConnectionDriveRoot) {
            $agentConnectionDriveRoots->add($agentConnectionDriveRoot);
        }
        return $agentConnectionDriveRoots;
    }
}
