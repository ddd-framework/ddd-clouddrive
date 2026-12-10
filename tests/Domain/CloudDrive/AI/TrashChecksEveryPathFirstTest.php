<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\AI;

use DDD\Domain\AI\Entities\AgentSpaces\AgentSpace;
use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Drives\AgentDriveMount;
use DDD\Domain\AI\Services\Drives\AgentDriveStoresService;
use DDD\Domain\CloudDrive\Entities\AI\Mounts\DriveMountedNode;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveStoreService;
use DDD\Infrastructure\Exceptions\ForbiddenException;
use DDD\Infrastructure\Exceptions\NotFoundException;
use DDD\Presentation\Mcp\Client\CloudDrive\Dtos\DriveFilesTrashRequestDto;
use DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support\FolderTargetAgentDriveStoreService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support\OrganizedNodesDriveNodesService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support\OwnMaterialManagementMCPPackage;
use DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support\RecordingOwnerConsentsService;
use PHPUnit\Framework\TestCase;

/**
 * `trashDriveFiles` checks every path before the first trash, also outside an evaluation: an unknown path or one in a
 * read-only mount refuses the whole call, the paths before it stay where they are.
 */
class TrashChecksEveryPathFirstTest extends TestCase
{
    public const int MOUNTED_SPACE_ID = 77;
    public const int FIRST_NODE_ID = 901;
    public const int SECOND_NODE_ID = 902;
    public const string FIRST_PATH = 'drivespaces/record-77/Notes/draft.md';
    public const string SECOND_PATH = 'drivespaces/record-77/Notes/draft-2.md';
    public const string UNKNOWN_PATH = 'drivespaces/record-77/Notes/missing.md';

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
        $mountedDriveSpace = DriveSpace::newInstance();
        $mountedDriveSpace->id = self::MOUNTED_SPACE_ID;
        $mountedDriveSpace->spaceKey = 'record:' . self::MOUNTED_SPACE_ID;
        $mountedDriveSpace->title = 'Record ' . self::MOUNTED_SPACE_ID;
        $mountedDriveSpace->audience = DriveSpace::AUDIENCE_INTERNAL;
        $this->agentDriveStoreService = new FolderTargetAgentDriveStoreService($this->organizedNodesDriveNodesService);
        $this->agentDriveStoreService->namedDriveSpace = $mountedDriveSpace;
        $this->agentDriveStoreService->grantedMode = AgentDriveMount::MODE_READ_WRITE;
    }

    public function testAnUnknownPathRefusesBeforeAnythingIsTrashed(): void
    {
        try {
            $this->trash([self::FIRST_PATH, self::UNKNOWN_PATH], $this->buildManagementPackage());
            self::fail('trashed with an unknown path in the call');
        } catch (NotFoundException $refusal) {
            self::assertStringContainsString(self::UNKNOWN_PATH, $refusal->getMessage());
        }
        self::assertSame([], $this->organizedNodesDriveNodesService->trashedNodeIds, 'the path before the unknown one stays');
    }

    public function testAReadOnlyMountRefusesBeforeAnythingIsTrashed(): void
    {
        $managementPackage = $this->buildManagementPackage();
        $managementPackage->readOnlyArguments = [self::SECOND_PATH];
        try {
            $this->trash([self::FIRST_PATH, self::SECOND_PATH], $managementPackage);
            self::fail('trashed with a path of a read-only mount in the call');
        } catch (ForbiddenException) {
        }
        self::assertSame([], $this->organizedNodesDriveNodesService->trashedNodeIds, 'the path before the read-only one stays (own material included)');
    }

    public function testWritablePathsAreAllTrashed(): void
    {
        $responseText = $this->trash([self::FIRST_PATH, self::SECOND_PATH], $this->buildManagementPackage());

        self::assertSame([self::FIRST_NODE_ID, self::SECOND_NODE_ID], $this->organizedNodesDriveNodesService->trashedNodeIds);
        self::assertStringContainsString('trashed ' . self::SECOND_PATH, $responseText);
    }

    /** @param string[] $paths */
    protected function trash(array $paths, OwnMaterialManagementMCPPackage $managementPackage): string
    {
        $trashRequestDto = new DriveFilesTrashRequestDto();
        $trashRequestDto->paths = $paths;
        $agentDriveStoresService = new AgentDriveStoresService();
        $agentDriveStoresService->setAgentDriveStores([$this->agentDriveStoreService]);
        return $managementPackage->trashDriveFiles(
            $trashRequestDto,
            $agentDriveStoresService,
            $this->organizedNodesDriveNodesService,
            $this->recordingOwnerConsentsService,
            $this->agentDriveStoreService,
            new AgentToolCallProvenance(agentSpace: AgentSpace::newInstance())
        )->toLlmMarkdown();
    }

    /** The package of the tests; a path of `readOnlyArguments` lies in a read-only mount of the same space */
    protected function buildManagementPackage(): OwnMaterialManagementMCPPackage
    {
        $managementPackage = new class () extends OwnMaterialManagementMCPPackage {
            /** @var string[] */
            public array $readOnlyArguments = [];

            public function __construct()
            {
            }

            protected function requireNodeOfArgument(
                AgentDriveStoresService $agentDriveStoresService,
                CloudDriveAgentDriveStoreService $cloudDriveAgentDriveStoreService,
                AgentToolCallProvenance $callProvenance,
                string $argument
            ): DriveMountedNode {
                $driveMountedNode = parent::requireNodeOfArgument($agentDriveStoresService, $cloudDriveAgentDriveStoreService, $callProvenance, $argument);
                if (in_array($argument, $this->readOnlyArguments, true)) {
                    $driveMountedNode->agentDriveMount = clone $driveMountedNode->agentDriveMount;
                    $driveMountedNode->agentDriveMount->mode = AgentDriveMount::MODE_READ_ONLY;
                }
                return $driveMountedNode;
            }
        };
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
