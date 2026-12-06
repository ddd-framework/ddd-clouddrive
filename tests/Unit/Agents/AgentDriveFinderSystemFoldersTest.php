<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents;

use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Drives\AgentDriveFile;
use DDD\Domain\AI\Entities\Drives\AgentDriveFindRequest;
use DDD\Domain\AI\Entities\Drives\AgentDriveMount;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListPage;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodes;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\AI\AgentDriveServiceCallsService;
use DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveFileFinderService;
use DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveStoreService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * findFiles and system folders: a search of a whole mount or of an ordinary folder never answers the scratch of
 * `work/` or the material of `.agent/` (includeSystem false, sent explicitly); `in` naming a folder inside a system
 * folder searches it (includeSystem true), the stem search included.
 */
class AgentDriveFinderSystemFoldersTest extends TestCase
{
    public function testAWholeMountAndAnOrdinaryFolderLeaveSystemNodesOut(): void
    {
        $wholeMountFinder = $this->buildFinder();
        $wholeMountFinder->findFiles(new AgentToolCallProvenance(), static::buildMount(), static::buildRequest('report', ''));
        $folderFinder = $this->buildFinder();
        $folderFinder->findFiles(new AgentToolCallProvenance(), static::buildMount(), static::buildRequest('report', 'notes'));

        self::assertSame([false, false], array_column($wholeMountFinder->getSentParameters(), 'includeSystem'), 'the whole own drive: no scratch (name and stem search)');
        self::assertSame([false, false], array_column($folderFinder->getSentParameters(), 'includeSystem'), 'an ordinary folder: none either');
        self::assertSame(11, $folderFinder->getSentParameters()[0]['inFolderId']);
    }

    public function testInsideASystemFolderTheSearchTakesSystemNodes(): void
    {
        $finder = $this->buildFinder();
        $finder->findFiles(new AgentToolCallProvenance(), static::buildMount(), static::buildRequest('berichte', 'work/conversation-1'));

        $sentParameters = $finder->getSentParameters();
        self::assertSame(12, $sentParameters[0]['inFolderId']);
        self::assertTrue($sentParameters[0]['includeSystem'], 'in = a folder inside work/: its scratch is searched');
        self::assertCount(2, $sentParameters, 'few hits: the stem search runs as well');
        self::assertTrue($sentParameters[1]['includeSystem'], 'with the same choice');
    }

    public function testTheRuleOfAFolder(): void
    {
        self::assertFalse(CloudDriveAgentDriveFileFinderService::includesSystemNodesBelow(null));
        self::assertFalse(CloudDriveAgentDriveFileFinderService::includesSystemNodesBelow(static::buildFolder(1, 'notes', false)));
        self::assertTrue(CloudDriveAgentDriveFileFinderService::includesSystemNodesBelow(static::buildFolder(2, '.agent', true)));
    }

    protected function buildFinder(): CloudDriveAgentDriveFileFinderService
    {
        $driveServiceCallsService = new class extends AgentDriveServiceCallsService {
            /** @var array<int, array<string, mixed>> */
            public array $sentParameters = [];

            public function searchSpace(int $driveSpaceId, array $searchParameters): DriveNodeListPage
            {
                $this->sentParameters[] = $searchParameters;
                $driveNodeListPage = new DriveNodeListPage();
                $driveNodeListPage->driveNodes = new DriveNodes();
                return $driveNodeListPage;
            }
        };
        return new class ($driveServiceCallsService) extends CloudDriveAgentDriveFileFinderService {
            public function __construct(public AgentDriveServiceCallsService $recordingCallsService)
            {
            }

            /** @return array<int, array<string, mixed>> the search parameters sent, call by call */
            public function getSentParameters(): array
            {
                return $this->recordingCallsService->sentParameters;
            }

            protected function requireSpace(int $driveSpaceId): DriveSpace
            {
                $driveSpace = new DriveSpace();
                $driveSpace->id = $driveSpaceId;
                return $driveSpace;
            }

            protected function requireFolder(DriveSpace $driveSpace, AgentDriveMount $agentDriveMount, string $pathInMount): DriveNode
            {
                return str_starts_with($pathInMount, 'work/')
                    ? AgentDriveFinderSystemFoldersTest::buildFolder(12, basename($pathInMount), true)
                    : AgentDriveFinderSystemFoldersTest::buildFolder(11, $pathInMount, false);
            }

            protected function getAgentDriveServiceCallsService(): AgentDriveServiceCallsService
            {
                return $this->recordingCallsService;
            }

            protected function getCloudDriveAgentDriveStoreService(): CloudDriveAgentDriveStoreService
            {
                return new class extends CloudDriveAgentDriveStoreService {
                    public function buildAgentDriveFile(AgentDriveMount $agentDriveMount, DriveNode $driveNode, ?string $folderPath = null): AgentDriveFile
                    {
                        return (new ReflectionClass(AgentDriveFile::class))->newInstanceWithoutConstructor();
                    }
                };
            }
        };
    }

    public static function buildFolder(int $nodeId, string $name, bool $isSystem): DriveNode
    {
        $driveNode = (new ReflectionClass(DriveNode::class))->newInstanceWithoutConstructor();
        $driveNode->id = $nodeId;
        $driveNode->name = $name;
        $driveNode->nodeType = DriveNode::NODE_TYPE_FOLDER;
        $driveNode->isSystem = $isSystem;
        return $driveNode;
    }

    protected static function buildMount(): AgentDriveMount
    {
        $agentDriveMount = new AgentDriveMount();
        $agentDriveMount->spaceKey = '8193';
        $agentDriveMount->isOwnDrive = true;
        $agentDriveMount->title = 'Admin-Team';
        return $agentDriveMount;
    }

    protected static function buildRequest(string $query, string $pathInMount): AgentDriveFindRequest
    {
        $agentDriveFindRequest = new AgentDriveFindRequest();
        $agentDriveFindRequest->query = $query;
        $agentDriveFindRequest->pathInMount = $pathInMount;
        $agentDriveFindRequest->limit = 50;
        return $agentDriveFindRequest;
    }
}
