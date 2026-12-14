<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents\Support;

use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Drives\AgentDriveFindRequest;
use DDD\Domain\AI\Entities\Drives\AgentDriveFindResult;
use DDD\Domain\AI\Entities\Drives\AgentDriveFindResults;
use DDD\Domain\AI\Entities\Drives\AgentDriveMount;
use DDD\Domain\AI\Entities\Drives\AgentDriveMounts;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveAgentStoreService;

/** The external store of the tests: records what the grouped finder hands it, answers one result per mount */
class RecordingExternalDriveAgentStoreService extends ExternalDriveAgentStoreService
{
    /** @var string[] The calls, in order (`findFiles <space key>`, `group <space keys>`) */
    public array $recordedCalls = [];

    public function findFiles(AgentToolCallProvenance $callProvenance, AgentDriveMount $agentDriveMount, AgentDriveFindRequest $agentDriveFindRequest): AgentDriveFindResult
    {
        $this->recordedCalls[] = 'findFiles ' . $agentDriveMount->spaceKey;
        $agentDriveFindResult = new AgentDriveFindResult();
        $agentDriveFindResult->agentDriveMount = $agentDriveMount;
        return $agentDriveFindResult;
    }

    public function findFilesOfMountsInOneSearch(AgentToolCallProvenance $callProvenance, AgentDriveMounts $agentDriveMounts, AgentDriveFindRequest $agentDriveFindRequest): AgentDriveFindResults
    {
        $spaceKeys = array_map(static fn (AgentDriveMount $agentDriveMount): string => $agentDriveMount->spaceKey, array_values($agentDriveMounts->getElements()));
        $this->recordedCalls[] = 'group ' . implode(',', $spaceKeys);
        $agentDriveFindResults = new AgentDriveFindResults();
        foreach ($agentDriveMounts->getElements() as $agentDriveMount) {
            $agentDriveFindResult = new AgentDriveFindResult();
            $agentDriveFindResult->agentDriveMount = $agentDriveMount;
            $agentDriveFindResults->add($agentDriveFindResult);
        }
        return $agentDriveFindResults;
    }
}
