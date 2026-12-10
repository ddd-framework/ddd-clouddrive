<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\AI;

use DDD\Domain\AI\Entities\AgentSpaces\AgentSpace;
use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Conversations\AIConversation;
use DDD\Domain\AI\Entities\Conversations\FileChanges\AIConversationFileChange;
use DDD\Domain\AI\Entities\Conversations\FileChanges\AIConversationFileChanges;
use DDD\Domain\AI\Entities\Drives\AgentDriveMount;
use DDD\Domain\AI\Exceptions\Conversations\OwnerConsentMissingException;
use DDD\Domain\AI\Services\Drives\AgentDriveStoresService;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\AI\FileChanges\CloudDriveAgentFileChangesService;
use DDD\Infrastructure\Exceptions\ForbiddenException;
use DDD\Presentation\Mcp\Client\CloudDrive\Dtos\DriveFilesTrashRequestDto;
use DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support\FolderTargetAgentDriveStoreService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support\OrganizedNodesDriveNodesService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support\OwnMaterialManagementMCPPackage;
use DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support\RecordedFileChangesAgentFileChangesService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support\RecordingOwnerConsentsService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * The agent removes its own intermediate material without asking. A file this conversation
 * added or downloaded (the record of its file changes) is trashed in a space that asks first without a consent card;
 * a file of others, and a folder, still ask the owner.
 */
class OwnMaterialTrashTest extends TestCase
{
    public const int SHARED_SPACE_ID = 77;
    public const int OWN_NODE_ID = 901;
    public const int FOREIGN_NODE_ID = 902;
    public const string OWN_PATH = 'drivespaces/record-77/Brand/logo-candidates.png';
    public const string FOREIGN_PATH = 'drivespaces/record-77/Brand/Logo.svg';

    protected OrganizedNodesDriveNodesService $organizedNodesDriveNodesService;

    protected RecordingOwnerConsentsService $recordingOwnerConsentsService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->organizedNodesDriveNodesService = new OrganizedNodesDriveNodesService();
        $this->organizedNodesDriveNodesService->pathsByNodeId = [
            self::OWN_NODE_ID => 'Brand/logo-candidates.png',
            self::FOREIGN_NODE_ID => 'Brand/Logo.svg',
            500 => 'Brand',
        ];
        $this->recordingOwnerConsentsService = new RecordingOwnerConsentsService();
        $this->recordingOwnerConsentsService->isOwnerConsentGiven = false;
    }

    public function testAFileThisConversationMadeIsTrashedWithoutAConsentCard(): void
    {
        $responseText = $this->trash(self::OWN_PATH, AgentDriveMount::MODE_READ_WRITE);

        self::assertSame([], $this->recordingOwnerConsentsService->ownerConsentRequests, 'no consent card for own material');
        self::assertSame([self::OWN_NODE_ID], $this->organizedNodesDriveNodesService->trashedNodeIds);
        self::assertStringContainsString('trashed ' . self::OWN_PATH . ' (made in this conversation) · restore with drive/' . self::OWN_NODE_ID, $responseText);
    }

    public function testAFileOfOthersStillAsksTheOwner(): void
    {
        try {
            $this->trash(self::FOREIGN_PATH, AgentDriveMount::MODE_READ_WRITE);
            self::fail('trashed a file of others without the owner');
        } catch (OwnerConsentMissingException) {
        }
        self::assertCount(1, $this->recordingOwnerConsentsService->ownerConsentRequests);
        self::assertSame([], $this->organizedNodesDriveNodesService->trashedNodeIds);
    }

    public function testOwnMaterialInAReadOnlyMountIsRefused(): void
    {
        try {
            $this->trash(self::OWN_PATH, AgentDriveMount::MODE_READ_ONLY);
            self::fail('trashed in a read-only mount');
        } catch (ForbiddenException) {
        }
        self::assertSame([], $this->organizedNodesDriveNodesService->trashedNodeIds);
    }

    public function testOwnIsDecidedByTheRecordOfTheConversationsFileChanges(): void
    {
        /** @var RecordedFileChangesAgentFileChangesService $fileChangesService */
        $fileChangesService = (new ReflectionClass(RecordedFileChangesAgentFileChangesService::class))->newInstanceWithoutConstructor();
        $fileChangesService->recordedFileChanges = AIConversationFileChanges::newInstance();
        foreach ([[self::OWN_NODE_ID, CloudDriveAgentFileChangesService::CHANGE_DOWNLOADED, 'WEB'], [self::FOREIGN_NODE_ID, AIConversationFileChange::CHANGE_MODIFIED, 'CLOUDDRIVE'], [self::OWN_NODE_ID, AIConversationFileChange::CHANGE_MODIFIED, 'SANDBOX']] as [$driveNodeId, $changeType, $source]) {
            $fileChange = AIConversationFileChange::newInstance();
            $fileChange->driveNodeId = $driveNodeId;
            $fileChange->changeType = $changeType;
            $fileChange->source = $source;
            $fileChangesService->recordedFileChanges->add($fileChange);
        }
        $callProvenance = AgentToolCallProvenance::forEvalHarness(AgentSpace::newInstance(), AIConversation::newInstance());

        self::assertTrue($fileChangesService->isNodeMadeInConversationOfCall($callProvenance, $this->buildNode(self::OWN_NODE_ID, 'logo-candidates.png')));
        self::assertFalse($fileChangesService->isNodeMadeInConversationOfCall($callProvenance, $this->buildNode(self::FOREIGN_NODE_ID, 'Logo.svg')), 'changed, not made: not own');
        self::assertFalse($fileChangesService->isNodeMadeInConversationOfCall(AgentToolCallProvenance::forEvalHarness(AgentSpace::newInstance()), $this->buildNode(self::OWN_NODE_ID, 'logo-candidates.png')), 'no conversation: nothing is own');
        self::assertSame(
            [self::OWN_NODE_ID => 'WEB'],
            $fileChangesService->findOwnMaterialSourcesOfConversationOfCall($callProvenance),
            'one read: node id → the source of the change that made it (a later change keeps it)'
        );
        self::assertSame([], $fileChangesService->findOwnMaterialSourcesOfConversationOfCall(AgentToolCallProvenance::forEvalHarness(AgentSpace::newInstance())));
    }

    protected function trash(string $path, string $grantedMode): string
    {
        $trashRequestDto = new DriveFilesTrashRequestDto();
        $trashRequestDto->paths = [$path];
        return $this->buildManagementPackage()->trashDriveFiles(
            $trashRequestDto,
            $this->buildAgentDriveStoresService($grantedMode),
            $this->organizedNodesDriveNodesService,
            $this->recordingOwnerConsentsService,
            new FolderTargetAgentDriveStoreService($this->organizedNodesDriveNodesService),
            AgentToolCallProvenance::forEvalHarness(AgentSpace::newInstance())
        )->toLlmMarkdown();
    }

    protected function buildManagementPackage(): OwnMaterialManagementMCPPackage
    {
        /** @var OwnMaterialManagementMCPPackage $managementPackage */
        $managementPackage = (new ReflectionClass(OwnMaterialManagementMCPPackage::class))->newInstanceWithoutConstructor();
        $managementPackage->nodesByArgument = [
            self::OWN_PATH => $this->buildNode(self::OWN_NODE_ID, 'logo-candidates.png'),
            self::FOREIGN_PATH => $this->buildNode(self::FOREIGN_NODE_ID, 'Logo.svg'),
        ];
        $managementPackage->ownMaterialNodeIds = [self::OWN_NODE_ID];
        return $managementPackage;
    }

    protected function buildNode(int $driveNodeId, string $name): DriveNode
    {
        $driveNode = DriveNode::newInstance();
        $driveNode->id = $driveNodeId;
        $driveNode->driveSpaceId = self::SHARED_SPACE_ID;
        $driveNode->parentNodeId = 500;
        $driveNode->nodeType = DriveNode::NODE_TYPE_FILE;
        $driveNode->name = $name;
        return $driveNode;
    }

    /** A shared space: outward-visible, so writes of others' files ask the owner */
    protected function buildAgentDriveStoresService(string $grantedMode): AgentDriveStoresService
    {
        $sharedDriveSpace = DriveSpace::newInstance();
        $sharedDriveSpace->id = self::SHARED_SPACE_ID;
        $sharedDriveSpace->spaceKey = 'record:' . self::SHARED_SPACE_ID;
        $sharedDriveSpace->title = 'Record ' . self::SHARED_SPACE_ID;
        $sharedDriveSpace->audience = DriveSpace::AUDIENCE_SHARED;
        $folderTargetAgentDriveStoreService = new FolderTargetAgentDriveStoreService($this->organizedNodesDriveNodesService);
        $folderTargetAgentDriveStoreService->namedDriveSpace = $sharedDriveSpace;
        $folderTargetAgentDriveStoreService->grantedMode = $grantedMode;
        $agentDriveStoresService = new AgentDriveStoresService();
        $agentDriveStoresService->setAgentDriveStores([$folderTargetAgentDriveStoreService]);
        return $agentDriveStoresService;
    }
}
