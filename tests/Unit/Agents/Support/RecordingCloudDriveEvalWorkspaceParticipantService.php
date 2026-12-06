<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents\Support;

use DDD\Domain\CloudDrive\Services\AI\AgentDriveServiceCallsService;
use DDD\Domain\CloudDrive\Services\AI\Eval\CloudDriveEvalWorkspaceParticipantService;

/** The eval participant on a recording K1 */
class RecordingCloudDriveEvalWorkspaceParticipantService extends CloudDriveEvalWorkspaceParticipantService
{
    public RecordingScopeKeysAgentDriveServiceCallsService $recordingCallsService;

    public function __construct()
    {
        $this->recordingCallsService = new RecordingScopeKeysAgentDriveServiceCallsService();
    }

    protected function getAgentDriveServiceCallsService(): AgentDriveServiceCallsService
    {
        return $this->recordingCallsService;
    }
}
