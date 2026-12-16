<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents;

use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Drives\AgentDriveFile;
use DDD\Domain\AI\Entities\Drives\AgentDriveFindRequest;
use DDD\Domain\AI\Entities\Drives\AgentDriveMount;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItem;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItems;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListPage;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodes;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\AI\AgentDriveServiceCallsService;
use DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveFileFinderService;
use DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveStoreService;
use DDD\Domain\CloudDrive\Services\DriveNodesService;
use DDD\Domain\CloudDrive\Services\DriveSearchService;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceResponse;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * findFiles in a space of ours searches the content, too: words send `inContent`, a hit of the content search carries
 * how it matched, its passage and page into the model's line, the stem stage of the name search stays a name search
 * and is skipped when the service searched the content.
 */
class AgentDriveFinderContentSearchTest extends TestCase
{
    public function testWordsSendInContentAndAHitCarriesItsPassage(): void
    {
        $finder = $this->buildFinder(true);
        $agentDriveFindResult = $finder->findFiles(new AgentToolCallProvenance(), static::buildMount(), static::buildRequest('Kündigungsfrist'));

        self::assertTrue($finder->recordingCallsService->sentParameters[0]['inContent']);
        self::assertCount(1, $finder->recordingCallsService->sentParameters, 'no stem stage after a content search');
        self::assertSame(1, $finder->rerankCount);
        $agentDriveFiles = array_values($agentDriveFindResult->agentDriveFiles->getElements());
        self::assertSame(AgentDriveFile::MATCHED_BY_MEANING, $agentDriveFiles[0]->matchedBy);
        self::assertSame(3, $agentDriveFiles[0]->matchedPage);
        self::assertSame('matched by meaning, p. 3: "notice period of three months"', $agentDriveFiles[0]->buildMatchLine());
        self::assertSame(AgentDriveFile::MATCHED_BY_NAME, $agentDriveFiles[1]->matchedBy);
        self::assertNull($agentDriveFiles[1]->buildMatchLine(), 'a name hit keeps its plain line');
    }

    public function testThePathsOfTheKeptHitsAreReadTogetherBeforeTheirFilesAreBuilt(): void
    {
        $finder = $this->buildFinder(true);
        $agentDriveFindResult = $finder->findFiles(new AgentToolCallProvenance(), static::buildMount(), static::buildRequest('Kündigungsfrist'));

        self::assertSame([[1, 2]], $finder->prefetchedNodeIdLists, 'one side-by-side read of the hits\' paths, not one read per hit');
        if (property_exists($agentDriveFindResult, 'searchTimings')) {
            self::assertMatchesRegularExpression('/^plan;dur=\d+, search;dur=\d+, rerank;dur=\d+, nodeReads;dur=\d+, files;dur=\d+$/', (string)$agentDriveFindResult->searchTimings);
        }
    }

    public function testTheBreadcrumbsOfTheAnswerGiveThePathsWithoutAReadOfTheNodes(): void
    {
        $finder = $this->buildFinder(true, true);
        $agentDriveFindResult = $finder->findFiles(new AgentToolCallProvenance(), static::buildMount(), static::buildRequest('Kündigungsfrist'));

        self::assertSame([[0, 0]], $finder->prefetchedNodeIdLists, 'no node read: both paths are known from the answer');
        $paths = array_map(static fn(AgentDriveFile $agentDriveFile): string => $agentDriveFile->path, array_values($agentDriveFindResult->agentDriveFiles->getElements()));
        self::assertSame(['Contracts/2027/lease.pdf', 'lease-notes.txt'], $paths, 'an empty breadcrumb is the root once the answer carries breadcrumbs');
    }

    public function testAnAnswerWithoutBreadcrumbsStillReadsThePaths(): void
    {
        $driveNodeListItem = new DriveNodeListItem();
        $driveNodeListItem->name = 'lease.pdf';
        self::assertNull($driveNodeListItem->findPathInSpaceOfSearchHit(false), 'an older service: an empty list is no root');
        self::assertSame('lease.pdf', $driveNodeListItem->findPathInSpaceOfSearchHit(true));
        $driveNodeListItem->folderNames = ['Contracts', '2027'];
        self::assertSame('Contracts/2027/lease.pdf', $driveNodeListItem->findPathInSpaceOfSearchHit(true));
        $driveNodeListItem->folderNames = ['a/b'];
        self::assertNull($driveNodeListItem->findPathInSpaceOfSearchHit(true), 'no path segment');
        $driveNodeListItem->folderNames = array_fill(0, DriveNodeListItem::MAX_TRUSTED_FOLDER_NAMES, 'deep');
        self::assertNull($driveNodeListItem->findPathInSpaceOfSearchHit(true), 'as deep as the service reads: maybe cut, read instead');
    }

    public function testTheSearchPageSaysWhetherTheServiceSentBreadcrumbs(): void
    {
        $withBreadcrumbs = new DriveServiceResponse(200, [], json_decode('{"items":{"elements":[{"id":1,"name":"a.pdf","folderNames":[]}]}}'));
        $withoutBreadcrumbs = new DriveServiceResponse(200, [], json_decode('{"items":{"elements":[{"id":1,"name":"a.pdf"}]}}'));

        self::assertTrue(AgentDriveServiceCallsService::readSearchPage($withBreadcrumbs)->hasFolderNames, 'an empty list is the root');
        self::assertFalse(AgentDriveServiceCallsService::readSearchPage($withoutBreadcrumbs)->hasFolderNames, 'an older service');
        self::assertFalse(DriveSearchService::isFolderNamesInAnswer(new DriveServiceResponse(200, [], json_decode('{"items":{"elements":[]}}'))));
    }

    public function testASearchOfAWholeSpaceReadsNoSpaceBeforeTheSearch(): void
    {
        $finder = $this->buildFinder(true);
        $finder->findFiles(new AgentToolCallProvenance(), static::buildMount(), static::buildRequest('Kündigungsfrist'));

        self::assertSame([], $finder->requiredSpaceIds, 'the service applies the rights; the space is read only for a folder of `in`');
    }

    public function testAPageOnlyAPersonsScreenShowsIsNotReranked(): void
    {
        $finder = $this->buildFinder(true);
        $personOnlyRequest = new class extends AgentDriveFindRequest {
            public bool $isReadByPersonOnly = true;
        };
        $personOnlyRequest->query = 'Kündigungsfrist';
        $personOnlyRequest->limit = 50;

        $agentDriveFindResult = $finder->findFiles(new AgentToolCallProvenance(), static::buildMount(), $personOnlyRequest);
        self::assertSame(0, $finder->rerankCount, 'the file search widget\'s page keeps the service\'s order, no model call');
        self::assertCount(2, $agentDriveFindResult->agentDriveFiles);

        $finder->findFiles(new AgentToolCallProvenance(), static::buildMount(), static::buildRequest('Kündigungsfrist'));
        self::assertSame(1, $finder->rerankCount, 'the agent\'s page is reranked');
    }

    public function testNoWordsSendNoInContentAndAServiceWithoutIndexKeepsTheNameSearch(): void
    {
        $finder = $this->buildFinder(false);
        $finder->findFiles(new AgentToolCallProvenance(), static::buildMount(), static::buildRequest(''));
        $agentDriveFindResult = $finder->findFiles(new AgentToolCallProvenance(), static::buildMount(), static::buildRequest('lease'));

        self::assertNull($finder->recordingCallsService->sentParameters[0]['inContent']);
        self::assertTrue($finder->recordingCallsService->sentParameters[1]['inContent']);
        self::assertNull($finder->recordingCallsService->sentParameters[2]['inContent'] ?? null, 'the stem stage is a name search');
        foreach ($agentDriveFindResult->agentDriveFiles->getElements() as $agentDriveFile) {
            self::assertNull($agentDriveFile->matchedBy);
        }
    }

    public function testAnAnswerWithItemsOnlyGetsItsNodesFromTheItems(): void
    {
        $driveNodeListPage = new DriveNodeListPage();
        $driveNodeListPage->driveNodes = new DriveNodes();
        $driveNodeListPage->items = new DriveNodeListItems();
        $driveNodeListItem = new DriveNodeListItem();
        $driveNodeListItem->id = 9;
        $driveNodeListItem->name = 'lease.pdf';
        $driveNodeListItem->sizeBytes = 2048;
        $driveNodeListItem->versionNumber = 2;
        $driveNodeListItem->contentType = 'application/pdf';
        $driveNodeListPage->items->add($driveNodeListItem);

        CloudDriveAgentDriveFileFinderService::fillNodesOfItems($driveNodeListPage);

        $driveNode = $driveNodeListPage->driveNodes->first();
        self::assertSame(9, (int)$driveNode->id);
        self::assertSame(2048, $driveNode->sizeBytes);
        self::assertSame(2, $driveNode->versionNumber);
        self::assertSame('application/pdf', $driveNode->contentType);
    }

    protected function buildFinder(bool $isContentSearchAvailable, bool $sendsFolderNames = false): CloudDriveAgentDriveFileFinderService
    {
        $driveServiceCallsService = new class extends AgentDriveServiceCallsService {
            /** @var array<int, array<string, mixed>> */
            public array $sentParameters = [];

            public bool $isContentSearchAvailable = false;

            public bool $sendsFolderNames = false;

            public function searchSpace(int $driveSpaceId, array $searchParameters): DriveNodeListPage
            {
                $this->sentParameters[] = $searchParameters;
                $driveNodeListPage = new DriveNodeListPage();
                $driveNodeListPage->driveNodes = new DriveNodes();
                $driveNodeListPage->items = new DriveNodeListItems();
                $driveNodeListPage->isContentSearchAvailable = $this->isContentSearchAvailable && ($searchParameters['inContent'] ?? null) === true;
                $driveNodeListPage->hasFolderNames = $this->sendsFolderNames;
                foreach ([[1, 'lease.pdf', DriveNodeListItem::MATCHED_BY_MEANING, "notice period of\nthree months", 3], [2, 'lease-notes.txt', DriveNodeListItem::MATCHED_BY_NAME, null, null]] as [$nodeId, $name, $matchedBy, $passage, $page]) {
                    $driveNode = (new ReflectionClass(DriveNode::class))->newInstanceWithoutConstructor();
                    $driveNode->id = $nodeId;
                    $driveNode->name = $name;
                    $driveNode->nodeType = DriveNode::NODE_TYPE_FILE;
                    $driveNode->parentNodeId = 9;
                    $driveNodeListPage->driveNodes->add($driveNode);
                    if ($driveNodeListPage->isContentSearchAvailable) {
                        $driveNodeListItem = new DriveNodeListItem();
                        $driveNodeListItem->id = $nodeId;
                        $driveNodeListItem->name = $name;
                        $driveNodeListItem->matchedBy = $matchedBy;
                        $driveNodeListItem->passage = $passage;
                        $driveNodeListItem->page = $page;
                        $driveNodeListItem->folderNames = $this->sendsFolderNames && $nodeId === 1 ? ['Contracts', '2027'] : [];
                        $driveNodeListPage->items->add($driveNodeListItem);
                    }
                }
                return $driveNodeListPage;
            }
        };
        $driveServiceCallsService->isContentSearchAvailable = $isContentSearchAvailable;
        $driveServiceCallsService->sendsFolderNames = $sendsFolderNames;
        return new class ($driveServiceCallsService) extends CloudDriveAgentDriveFileFinderService {
            public int $rerankCount = 0;

            /** @var int[][] */
            public array $prefetchedNodeIdLists = [];

            /** @var int[] */
            public array $requiredSpaceIds = [];

            public function __construct(public AgentDriveServiceCallsService $recordingCallsService)
            {
            }

            protected function getDriveNodesService(): DriveNodesService
            {
                $finder = $this;
                return new class ($finder) extends DriveNodesService {
                    public function __construct(public object $finder)
                    {
                    }

                    public function prefetchNodeDetails(array $driveNodeIds): void
                    {
                        $this->finder->prefetchedNodeIdLists[] = $driveNodeIds;
                    }
                };
            }

            protected function requireSpace(int $driveSpaceId): DriveSpace
            {
                $this->requiredSpaceIds[] = $driveSpaceId;
                $driveSpace = new DriveSpace();
                $driveSpace->id = $driveSpaceId;
                return $driveSpace;
            }

            protected function rerankContentHits(string $query, DriveNodeListPage $driveNodeListPage): void
            {
                if ($driveNodeListPage->isContentSearchAvailable) {
                    $this->rerankCount++;
                }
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
                        $agentDriveFile = new AgentDriveFile();
                        $agentDriveFile->name = (string)$driveNode->name;
                        $agentDriveFile->path = (string)$driveNode->name;
                        $agentDriveFile->reference = 'drive/' . $driveNode->id;
                        return $agentDriveFile;
                    }

                    public function buildAgentDriveFileAtPathInSpace(AgentDriveMount $agentDriveMount, DriveNode $driveNode, string $pathInSpace): AgentDriveFile
                    {
                        $agentDriveFile = $this->buildAgentDriveFile($agentDriveMount, $driveNode);
                        $agentDriveFile->path = $agentDriveMount->getPathPrefix() . $pathInSpace;
                        return $agentDriveFile;
                    }
                };
            }
        };
    }

    protected static function buildMount(): AgentDriveMount
    {
        $agentDriveMount = new AgentDriveMount();
        $agentDriveMount->spaceKey = '8193';
        $agentDriveMount->isOwnDrive = true;
        $agentDriveMount->title = 'Team';
        return $agentDriveMount;
    }

    protected static function buildRequest(string $query): AgentDriveFindRequest
    {
        $agentDriveFindRequest = new AgentDriveFindRequest();
        $agentDriveFindRequest->query = $query;
        $agentDriveFindRequest->limit = 50;
        return $agentDriveFindRequest;
    }
}
