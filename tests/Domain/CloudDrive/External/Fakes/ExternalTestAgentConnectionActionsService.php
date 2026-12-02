<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\External\Fakes;

use DDD\Domain\AI\Entities\Connections\AgentConnectionAction;
use DDD\Domain\AI\Services\Connections\AgentConnectionActionsService;
use DDD\Infrastructure\Base\DateTime\DateTime;

/** The audit of the connection gate without a database: every row the real record() builds is kept in memory */
class ExternalTestAgentConnectionActionsService extends AgentConnectionActionsService
{
    /** @var AgentConnectionAction[] oldest first */
    public array $recordedActions = [];

    /** @return string[] the tool names of the recorded rows, oldest first */
    public function findRecordedToolNames(): array
    {
        return array_map(static fn (AgentConnectionAction $agentConnectionAction): string => (string)$agentConnectionAction->toolName, $this->recordedActions);
    }

    public function countOutwardDoneSince(int $agentConnectionId, DateTime $since): int
    {
        return 0;
    }

    public function countDoneToTargetSince(int $agentConnectionId, DateTime $since, string $target): int
    {
        return 0;
    }

    protected function persist(AgentConnectionAction $agentConnectionAction): AgentConnectionAction
    {
        $this->recordedActions[] = $agentConnectionAction;
        return $agentConnectionAction;
    }
}
