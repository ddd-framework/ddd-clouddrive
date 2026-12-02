<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Integration\Agents\Support;

use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Conversations\Widgets\ConversationWidget;
use DDD\Domain\AI\Entities\Conversations\Widgets\ConversationWidgetDelivery;
use DDD\Domain\AI\Services\Conversations\AIConversationMessagesService;

/** Widgets are recorded instead of written into a conversation */
class TestConversationMessagesService extends AIConversationMessagesService
{
    /** @var ConversationWidget[] */
    public array $appendedWidgets = [];

    public function appendWidget(AgentToolCallProvenance $agentToolCallProvenance, ConversationWidget $conversationWidget): ConversationWidgetDelivery
    {
        $this->appendedWidgets[] = $conversationWidget;
        return ConversationWidgetDelivery::noChat();
    }
}
