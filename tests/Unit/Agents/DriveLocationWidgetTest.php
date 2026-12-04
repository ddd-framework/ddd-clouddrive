<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents;

use DDD\Domain\AI\Entities\Conversations\Messages\AIConversationMessage;
use DDD\Domain\AI\Entities\Conversations\Widgets\ConversationWidgetOrigin;
use DDD\Domain\AI\Entities\Discovery\AgentSourceRoot;
use DDD\Domain\AI\Entities\Discovery\AgentSourceRoots;
use DDD\Domain\AI\Services\Conversations\AIConversationMessagesService;
use DDD\Domain\AI\Services\Conversations\Discovery\AgentSourceRootsService;
use DDD\Domain\CloudDrive\Entities\AI\Conversations\Widgets\DriveLocationConversationWidget;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Infrastructure\Services\DDDService;
use DDD\Modules\Agents\AgentsModule;
use DDD\Modules\CloudDrive\CloudDriveModule;
use DDD\Testing\Agents\ComposedView\ComposedNodeSchemaTestCase;
use DDD\Tests\CloudDrive\Unit\Agents\Support\AdminLinkCloudDriveManagementMCPPackage;
use DDD\Tests\CloudDrive\Unit\Agents\Support\TemplatedDriveHostUrlsService;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * `DriveLocation` is written by `showDriveLocation` only: a block of it in the model's own text is removed before the
 * row is stored, the tool's widget row keeps it. The tool's link of a folder opens the folder, never a file.
 */
class DriveLocationWidgetTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // the suite boots no kernel that registers the package as a module: the widget registry reads its directories
        $agentSourceRoots = AgentSourceRoots::newInstance();
        $agentSourceRoots->addSourceRootOnce(AgentSourceRoot::forDirectory(DDDService::FRAMEWORK_ROOT_NAMESPACE, CloudDriveModule::getSourcePath(), false));
        $agentSourceRoots->addSourceRootOnce(AgentSourceRoot::forDirectory(DDDService::FRAMEWORK_ROOT_NAMESPACE, AgentsModule::getSourcePath(), false));
        $this->getAgentSourceRootsService()->replaceSourceRoots($agentSourceRoots);
        static::resetRegistries();
    }

    protected function tearDown(): void
    {
        $this->getAgentSourceRootsService()->replaceSourceRoots(null);
        static::resetRegistries();
        AdminLinkCloudDriveManagementMCPPackage::$driveHostUrlsService = null;
        parent::tearDown();
    }

    public function testABlockTheModelWroteIsRemovedAndOtherBlocksStay(): void
    {
        $forgedBlock = static::buildFolderWidget()->buildWidgetBlock();
        $otherBlock = "```widget\n{\"type\":\"QuickReplies\",\"options\":[\"Ja\",\"Nein\"]}\n```";
        $message = static::buildMessage(AIConversationMessage::AUTHOR_AGENT, AIConversationMessage::MESSAGE_TEXT, "Hier ist der Ordner:\n\n" . $forgedBlock . "\n\n" . $otherBlock);

        (new AIConversationMessagesService())->removeToolOnlyWidgetBlocksFromModelText($message);

        self::assertStringNotContainsString('DriveLocation', (string)$message->message);
        self::assertStringContainsString('QuickReplies', (string)$message->message);
        self::assertStringContainsString('Hier ist der Ordner:', (string)$message->message);
    }

    public function testTheWidgetRowOfShowDriveLocationKeepsItsWidget(): void
    {
        $toolRowText = static::buildFolderWidget()->buildWidgetRowEmittedBy(ConversationWidgetOrigin::tool('showDriveLocation'));
        self::assertStringContainsString('DriveLocation', $toolRowText);
        // the row `appendWidget()` writes (a tool message of the tool), and a text row of the tool
        foreach ([AIConversationMessage::MESSAGE_TOOL_MESSAGE, AIConversationMessage::MESSAGE_TEXT] as $messageType) {
            $message = static::buildMessage(AIConversationMessage::AUTHOR_TOOL, $messageType, $toolRowText);

            (new AIConversationMessagesService())->removeToolOnlyWidgetBlocksFromModelText($message);

            self::assertSame($toolRowText, $message->message, $messageType);
        }
    }

    public function testTheLinkOfAFolderOpensTheFolderAndTheLinkOfAFileOpensTheFile(): void
    {
        AdminLinkCloudDriveManagementMCPPackage::$driveHostUrlsService = new TemplatedDriveHostUrlsService('/app/drive?space={spaceId}&path={path}&folder={folderNodeId}&file={nodeId}');
        $folderNode = static::buildNode(40, DriveNode::NODE_TYPE_FOLDER, 3);
        $fileNode = static::buildNode(812, DriveNode::NODE_TYPE_FILE, 40);

        self::assertSame('/app/drive?space=7&path=%2Freports&folder=40&file=', AdminLinkCloudDriveManagementMCPPackage::buildAdminLinkOfNodeForTest($folderNode, 'reports'));
        self::assertSame('/app/drive?space=7&path=%2Freports%2FQ3.pdf&folder=40&file=812', AdminLinkCloudDriveManagementMCPPackage::buildAdminLinkOfNodeForTest($fileNode, 'reports/Q3.pdf'));
    }

    protected static function buildFolderWidget(): DriveLocationConversationWidget
    {
        $driveLocationWidget = new DriveLocationConversationWidget();
        $driveLocationWidget->driveSpaceId = 7;
        $driveLocationWidget->driveNodeId = 40;
        $driveLocationWidget->path = 'reports';
        $driveLocationWidget->adminLink = '/app/drive?space=7&path=%2Freports';
        return $driveLocationWidget;
    }

    protected static function buildNode(int $driveNodeId, string $nodeType, ?int $parentNodeId): DriveNode
    {
        $driveNode = new DriveNode();
        $driveNode->id = $driveNodeId;
        $driveNode->driveSpaceId = 7;
        $driveNode->nodeType = $nodeType;
        $driveNode->parentNodeId = $parentNodeId;
        return $driveNode;
    }

    protected static function buildMessage(string $authorType, string $messageType, string $text): AIConversationMessage
    {
        $message = new AIConversationMessage();
        $message->role = AIConversationMessage::ROLE_ASSISTANT;
        $message->authorType = $authorType;
        $message->messageType = $messageType;
        $message->message = $text;
        return $message;
    }

    protected static function resetRegistries(): void
    {
        foreach (ComposedNodeSchemaTestCase::REGISTRY_CACHE_PROPERTIES as $registryClass => $cachePropertyNames) {
            foreach ($cachePropertyNames as $cachePropertyName) {
                (new ReflectionProperty($registryClass, $cachePropertyName))->setValue(null, null);
            }
        }
    }

    protected function getAgentSourceRootsService(): AgentSourceRootsService
    {
        /** @var AgentSourceRootsService $agentSourceRootsService */
        $agentSourceRootsService = DDDService::instance()->getService(AgentSourceRootsService::class);
        return $agentSourceRootsService;
    }
}
