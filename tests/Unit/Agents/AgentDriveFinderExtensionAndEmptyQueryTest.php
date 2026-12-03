<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents;

use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Drives\AgentDriveFile;
use DDD\Domain\AI\Entities\Drives\AgentDriveFindRequest;
use DDD\Domain\AI\Entities\Drives\AgentDriveMount;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNameQuery;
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
 * findFiles in a space of ours: `*.json` is an extension search (the name search narrowed
 * to `.json`, the exact ending checked here), and a search without words but with kinds (or with nothing) lists the
 * whole space under its filters instead of an empty name search.
 */
class AgentDriveFinderExtensionAndEmptyQueryTest extends TestCase
{
    public function testExtensionWordsAreSplitFromTheName(): void
    {
        $extensionQuery = DriveNameQuery::extractExtensions('*.json');
        self::assertSame('', $extensionQuery->nameQuery);
        self::assertSame(['json'], $extensionQuery->extensions);
        $extensionQuery = DriveNameQuery::extractExtensions('angebot *.PDF *.docx');
        self::assertSame('angebot', $extensionQuery->nameQuery);
        self::assertSame(['pdf', 'docx'], $extensionQuery->extensions);
        $extensionQuery = DriveNameQuery::extractExtensions('bericht.pdf');
        self::assertSame('bericht.pdf', $extensionQuery->nameQuery, 'a name with a dot stays a name');
        self::assertSame([], $extensionQuery->extensions);
        self::assertTrue(DriveNameQuery::hasOneOfExtensions('manifest.JSON', ['json']));
        self::assertFalse(DriveNameQuery::hasOneOfExtensions('data.jsonl', ['json']));
        self::assertFalse(DriveNameQuery::hasOneOfExtensions('.json', ['json']), 'a leading dot is no extension');
        self::assertTrue(DriveNameQuery::hasOneOfExtensions('anything', []));
    }

    public function testAnExtensionSearchNarrowsTheNameAndKeepsOnlyThatEnding(): void
    {
        $finder = $this->buildFinder([
            static::buildNode(1, 'manifest.json', DriveNode::NODE_TYPE_FILE),
            static::buildNode(2, 'events.jsonl', DriveNode::NODE_TYPE_FILE),
            static::buildNode(3, 'old.json', DriveNode::NODE_TYPE_FOLDER),
        ]);
        $agentDriveFindResult = $finder->findFiles(new AgentToolCallProvenance(), static::buildMount(), static::buildRequest('*.json', [AgentDriveFindRequest::KIND_FILE]));

        self::assertSame('.json', $finder->getSentParameters()[0]['query']);
        self::assertNull($finder->getSentParameters()[0]['kinds'], 'the one extension is the name search; FILE is filtered here');
        self::assertSame(['manifest.json'], static::findNames($agentDriveFindResult->agentDriveFiles->getElements()));
    }

    public function testNoWordsListsTheWholeSpaceUnderItsFilters(): void
    {
        $finder = $this->buildFinder([static::buildNode(1, 'a.txt', DriveNode::NODE_TYPE_FILE)]);
        $finder->findFiles(new AgentToolCallProvenance(), static::buildMount(), static::buildRequest('', [AgentDriveFindRequest::KIND_FILE]));
        $finder->findFiles(new AgentToolCallProvenance(), static::buildMount(), static::buildRequest('', []));
        $finder->findFiles(new AgentToolCallProvenance(), static::buildMount(), static::buildRequest('Bericht 2026', [AgentDriveFindRequest::KIND_FILE]));

        self::assertSame('', $finder->getSentParameters()[0]['query']);
        self::assertSame('FILE', $finder->getSentParameters()[0]['kinds']);
        self::assertSame('FILE,FOLDER', $finder->getSentParameters()[1]['kinds'], 'nothing asked: every file and folder');
        self::assertNull($finder->getSentParameters()[2]['kinds'], 'words without a family keep the name search of every word');
    }

    /** @param DriveNode[] $driveNodes */
    protected function buildFinder(array $driveNodes): CloudDriveAgentDriveFileFinderService
    {
        $driveServiceCallsService = new class extends AgentDriveServiceCallsService {
            /** @var array<int, array<string, mixed>> */
            public array $sentParameters = [];

            /** @var DriveNode[] */
            public array $answeredNodes = [];

            public function searchSpace(int $driveSpaceId, array $searchParameters): DriveNodeListPage
            {
                $this->sentParameters[] = $searchParameters;
                $driveNodeListPage = new DriveNodeListPage();
                $driveNodes = new DriveNodes();
                foreach ($this->answeredNodes as $driveNode) {
                    $driveNodes->add($driveNode);
                }
                $driveNodeListPage->driveNodes = $driveNodes;
                return $driveNodeListPage;
            }
        };
        $driveServiceCallsService->answeredNodes = $driveNodes;
        $finder = new class ($driveServiceCallsService) extends CloudDriveAgentDriveFileFinderService {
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

            protected function getAgentDriveServiceCallsService(): AgentDriveServiceCallsService
            {
                return $this->recordingCallsService;
            }

            protected function getCloudDriveAgentDriveStoreService(): CloudDriveAgentDriveStoreService
            {
                return new class extends CloudDriveAgentDriveStoreService {
                    public function buildAgentDriveFile(AgentDriveMount $agentDriveMount, DriveNode $driveNode, ?string $folderPath = null): AgentDriveFile
                    {
                        $agentDriveFile = (new ReflectionClass(AgentDriveFile::class))->newInstanceWithoutConstructor();
                        $agentDriveFile->name = (string)$driveNode->name;
                        return $agentDriveFile;
                    }
                };
            }
        };
        return $finder;
    }

    /** @param AgentDriveFile[] $agentDriveFiles */
    protected static function findNames(array $agentDriveFiles): array
    {
        return array_map(static fn(AgentDriveFile $agentDriveFile): string => $agentDriveFile->name, $agentDriveFiles);
    }

    protected static function buildMount(): AgentDriveMount
    {
        $agentDriveMount = new AgentDriveMount();
        $agentDriveMount->spaceKey = '8193';
        $agentDriveMount->isOwnDrive = true;
        $agentDriveMount->title = 'Admin-Team';
        return $agentDriveMount;
    }

    /** @param string[] $kinds */
    protected static function buildRequest(string $query, array $kinds): AgentDriveFindRequest
    {
        $agentDriveFindRequest = new AgentDriveFindRequest();
        $agentDriveFindRequest->query = $query;
        $agentDriveFindRequest->kinds = $kinds;
        $agentDriveFindRequest->limit = 50;
        return $agentDriveFindRequest;
    }

    protected static function buildNode(int $nodeId, string $name, string $nodeType): DriveNode
    {
        $driveNode = (new ReflectionClass(DriveNode::class))->newInstanceWithoutConstructor();
        $driveNode->id = $nodeId;
        $driveNode->name = $name;
        $driveNode->nodeType = $nodeType;
        $driveNode->contentType = 'application/octet-stream';
        return $driveNode;
    }
}
