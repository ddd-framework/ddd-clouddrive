<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\AI;

use DDD\Domain\AI\Entities\AgentSpaces\AgentSpace;
use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Drives\AgentDriveMount;
use DDD\Domain\AI\Services\Drives\AgentDriveStoresService;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveStoreService;
use DDD\Infrastructure\Exceptions\ForbiddenException;
use DDD\Presentation\Mcp\Client\CloudDrive\CloudDriveManagementMCPPackage;
use DDD\Presentation\Mcp\Client\CloudDrive\Dtos\DriveFilesTrashRequestDto;
use DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support\FolderTargetAgentDriveStoreService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support\OrganizedNodesDriveNodesService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support\OwnMaterialManagementMCPPackage;
use DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support\RecordingOwnerConsentsService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * `trashDriveFiles` in an agent's evaluation run (a call whose workspace has a scratch drive `evalScratch:<key>`)
 * trashes files of that scratch drive only, never of another drive, also not of one the case keeps writable. A normal
 * run and a call of the eval harness keep the mount's rules.
 */
class EvalScratchTrashTest extends TestCase
{
    public const int MOUNTED_SPACE_ID = 77;
    public const int OTHER_SPACE_ID = 78;
    public const int FIRST_NODE_ID = 901;
    public const int SECOND_NODE_ID = 902;
    public const string FIRST_PATH = 'drivespaces/record-77/Notes/draft.md';
    public const string SECOND_PATH = 'drivespaces/record-77/Notes/draft-2.md';

    protected OrganizedNodesDriveNodesService $organizedNodesDriveNodesService;

    protected RecordingOwnerConsentsService $recordingOwnerConsentsService;

    protected FolderTargetAgentDriveStoreService $agentDriveStoreService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->organizedNodesDriveNodesService = new OrganizedNodesDriveNodesService();
        $this->organizedNodesDriveNodesService->pathsByNodeId = [
            self::FIRST_NODE_ID => 'Notes/draft.md',
            self::SECOND_NODE_ID => 'Notes/draft-2.md',
            500 => 'Notes',
        ];
        $this->recordingOwnerConsentsService = new RecordingOwnerConsentsService();
        $this->recordingOwnerConsentsService->isOwnerConsentGiven = true;
        // the mounted space is writable (as a case's `writableMounts` keeps a further mount writable)
        $mountedDriveSpace = DriveSpace::newInstance();
        $mountedDriveSpace->id = self::MOUNTED_SPACE_ID;
        $mountedDriveSpace->spaceKey = 'record:' . self::MOUNTED_SPACE_ID;
        $mountedDriveSpace->title = 'Record ' . self::MOUNTED_SPACE_ID;
        $mountedDriveSpace->audience = DriveSpace::AUDIENCE_INTERNAL;
        $this->agentDriveStoreService = new FolderTargetAgentDriveStoreService($this->organizedNodesDriveNodesService);
        $this->agentDriveStoreService->namedDriveSpace = $mountedDriveSpace;
        $this->agentDriveStoreService->grantedMode = AgentDriveMount::MODE_READ_WRITE;
    }

    public function testAnEvalRunTrashesInItsScratchDrive(): void
    {
        $this->agentDriveStoreService->scratchDriveSpace = $this->buildScratchDriveSpace(self::MOUNTED_SPACE_ID);

        $responseText = $this->trash([self::FIRST_PATH], $this->buildEvalRunProvenance());

        self::assertSame([self::FIRST_NODE_ID], $this->organizedNodesDriveNodesService->trashedNodeIds);
        self::assertStringContainsString('trashed ' . self::FIRST_PATH . ' (made in this conversation)', $responseText);
    }

    public function testAnEvalRunRefusesAnotherDriveBeforeAnythingIsTrashed(): void
    {
        $this->agentDriveStoreService->scratchDriveSpace = $this->buildScratchDriveSpace(self::OTHER_SPACE_ID);

        try {
            $this->trash([self::FIRST_PATH, self::SECOND_PATH], $this->buildEvalRunProvenance());
            self::fail('trashed a file outside the scratch drive in an evaluation');
        } catch (ForbiddenException $refusal) {
            self::assertStringContainsString('not in the scratch drive of this evaluation', $refusal->getMessage());
            self::assertStringContainsString(self::FIRST_PATH, $refusal->getMessage());
            self::assertStringContainsString('Nothing was trashed', $refusal->getMessage());
        }
        self::assertSame([], $this->organizedNodesDriveNodesService->trashedNodeIds, 'own material of the conversation, a writable mount: still refused');
    }

    public function testANormalRunIsUnchanged(): void
    {
        $responseText = $this->trash([self::FIRST_PATH, self::SECOND_PATH], new AgentToolCallProvenance(agentSpace: AgentSpace::newInstance()));

        self::assertSame([self::FIRST_NODE_ID, self::SECOND_NODE_ID], $this->organizedNodesDriveNodesService->trashedNodeIds);
        self::assertStringContainsString('trashed ' . self::SECOND_PATH, $responseText);
    }

    public function testTheEvalHarnessIsNoAgentRun(): void
    {
        $this->agentDriveStoreService->scratchDriveSpace = $this->buildScratchDriveSpace(self::OTHER_SPACE_ID);

        $this->trash([self::FIRST_PATH], AgentToolCallProvenance::forEvalHarness(AgentSpace::newInstance(), null, 'eval-case-1'));

        self::assertSame([self::FIRST_NODE_ID], $this->organizedNodesDriveNodesService->trashedNodeIds);
    }

    public function testTheRuleComparesTheMountWithTheScratchDrive(): void
    {
        $scratchMount = new AgentDriveMount();
        $scratchMount->storeName = CloudDriveAgentDriveStoreService::STORE_NAME;
        $scratchMount->spaceKey = (string)self::MOUNTED_SPACE_ID;
        $otherStoreMount = clone $scratchMount;
        $otherStoreMount->storeName = 'external';

        self::assertTrue(CloudDriveManagementMCPPackage::isTrashAllowedInEvalRun(null, $scratchMount), 'no evaluation: the mount decides');
        self::assertTrue(CloudDriveManagementMCPPackage::isTrashAllowedInEvalRun($this->buildScratchDriveSpace(self::MOUNTED_SPACE_ID), $scratchMount));
        self::assertFalse(CloudDriveManagementMCPPackage::isTrashAllowedInEvalRun($this->buildScratchDriveSpace(self::OTHER_SPACE_ID), $scratchMount));
        self::assertFalse(CloudDriveManagementMCPPackage::isTrashAllowedInEvalRun($this->buildScratchDriveSpace(self::MOUNTED_SPACE_ID), $otherStoreMount), 'a connected drive is never the scratch drive');
        self::assertFalse(CloudDriveManagementMCPPackage::isTrashAllowedInEvalRun($this->buildScratchDriveSpace(self::MOUNTED_SPACE_ID), null));
    }

    /** @param string[] $paths */
    protected function trash(array $paths, AgentToolCallProvenance $callProvenance): string
    {
        $trashRequestDto = new DriveFilesTrashRequestDto();
        $trashRequestDto->paths = $paths;
        $agentDriveStoresService = new AgentDriveStoresService();
        $agentDriveStoresService->setAgentDriveStores([$this->agentDriveStoreService]);
        return $this->buildManagementPackage()->trashDriveFiles(
            $trashRequestDto,
            $agentDriveStoresService,
            $this->organizedNodesDriveNodesService,
            $this->recordingOwnerConsentsService,
            $this->agentDriveStoreService,
            $callProvenance
        )->toLlmMarkdown();
    }

    /** A call of the agent in an evaluation case: the conversation's workspace key of the case run */
    protected function buildEvalRunProvenance(): AgentToolCallProvenance
    {
        $callProvenance = new AgentToolCallProvenance(agentSpace: AgentSpace::newInstance());
        $callProvenance->workspaceKey = 'eval-case-1';
        return $callProvenance;
    }

    protected function buildScratchDriveSpace(int $driveSpaceId): DriveSpace
    {
        $scratchDriveSpace = DriveSpace::newInstance();
        $scratchDriveSpace->id = $driveSpaceId;
        $scratchDriveSpace->spaceKey = 'evalScratch:eval-case-1';
        return $scratchDriveSpace;
    }

    protected function buildManagementPackage(): OwnMaterialManagementMCPPackage
    {
        /** @var OwnMaterialManagementMCPPackage $managementPackage */
        $managementPackage = (new ReflectionClass(OwnMaterialManagementMCPPackage::class))->newInstanceWithoutConstructor();
        $managementPackage->nodesByArgument = [
            self::FIRST_PATH => $this->buildNode(self::FIRST_NODE_ID, 'draft.md'),
            self::SECOND_PATH => $this->buildNode(self::SECOND_NODE_ID, 'draft-2.md'),
        ];
        $managementPackage->ownMaterialNodeIds = [self::FIRST_NODE_ID, self::SECOND_NODE_ID];
        return $managementPackage;
    }

    protected function buildNode(int $driveNodeId, string $name): DriveNode
    {
        $driveNode = DriveNode::newInstance();
        $driveNode->id = $driveNodeId;
        $driveNode->driveSpaceId = self::MOUNTED_SPACE_ID;
        $driveNode->parentNodeId = 500;
        $driveNode->nodeType = DriveNode::NODE_TYPE_FILE;
        $driveNode->name = $name;
        return $driveNode;
    }
}
