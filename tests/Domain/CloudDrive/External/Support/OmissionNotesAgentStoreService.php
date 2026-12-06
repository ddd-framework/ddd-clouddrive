<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\External\Support;

use DDD\Domain\AI\Entities\Connections\AgentConnection;
use DDD\Domain\AI\Entities\Connections\AgentConnections;
use DDD\Domain\AI\Entities\Drives\AgentDriveMounts;
use DDD\Domain\AI\Services\Connections\AgentConnectionReach;
use DDD\Domain\AI\Services\Connections\AgentConnectionsService;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveAgentStoreService;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveSpacesService;

/** The external store with fixed left-out connections and fixed owner-facing texts, to read its omission notes */
class OmissionNotesAgentStoreService extends ExternalDriveAgentStoreService
{
    /** @var string[] display names of the own connections the conversation leaves out */
    public array $leftOutConnectionNames = [];

    public function addOmissionNotesForTest(AgentDriveMounts $agentDriveMounts, AgentConnectionReach $agentConnectionReach): void
    {
        $this->addOmissionNotesOfOwnConnections($agentDriveMounts, 7, $agentConnectionReach, null);
    }

    protected function getSpacesService(): ExternalDriveSpacesService
    {
        $leftOutConnectionNames = $this->leftOutConnectionNames;
        return new class($leftOutConnectionNames) extends ExternalDriveSpacesService {
            /** @param string[] $leftOutConnectionNames */
            public function __construct(protected array $leftOutConnectionNames)
            {
            }

            public function findOwnConnectionsLeftOutOfConversation(int $accountId, AgentConnectionReach $agentConnectionReach, ?string $onlyProvider = null): AgentConnections
            {
                $agentConnections = AgentConnections::newInstance();
                foreach ($this->leftOutConnectionNames as $position => $leftOutConnectionName) {
                    $agentConnection = new AgentConnection();
                    $agentConnection->id = 40 + $position;
                    $agentConnection->displayName = $leftOutConnectionName;
                    $agentConnections->add($agentConnection);
                }
                return $agentConnections;
            }
        };
    }

    protected function getAgentConnectionsService(): AgentConnectionsService
    {
        return new class extends AgentConnectionsService {
            public function __construct()
            {
            }

            public function isSharedChatThread(int $aIConversationId): bool
            {
                return true;
            }

            public function getOwnerFacingText(string $textKey, string $englishText, string ...$values): string
            {
                return $englishText;
            }
        };
    }
}
