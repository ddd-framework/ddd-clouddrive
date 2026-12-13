<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents\Support;

use DDD\Domain\AI\Entities\Conversations\AIConversation;
use DDD\Domain\AI\Entities\Conversations\FileChanges\AgentConversationFileReferences;
use DDD\Domain\AI\Entities\Conversations\FileChanges\AgentConversationFileStates;
use DDD\Domain\CloudDrive\Services\AI\ConversationFiles\CloudDriveAgentConversationFileStatesProviderService;

/** The file states of a conversation read under the current call context, without a signed-in reader (call counts) */
class OpenCloudDriveAgentConversationFileStatesProviderService extends CloudDriveAgentConversationFileStatesProviderService
{
    public function collectFileStatesUnderCurrentContext(AIConversation $conversation, AgentConversationFileReferences $agentConversationFileReferences): AgentConversationFileStates
    {
        $agentConversationFileStates = new AgentConversationFileStates();
        $this->collectFileStates($conversation, $agentConversationFileReferences, $agentConversationFileStates);
        return $agentConversationFileStates;
    }
}
