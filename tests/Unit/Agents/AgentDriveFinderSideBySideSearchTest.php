<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents;

use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Drives\AgentDriveFile;
use DDD\Domain\AI\Entities\Drives\AgentDriveFiles;
use DDD\Domain\AI\Entities\Drives\AgentDriveFindRequest;
use DDD\Domain\AI\Entities\Drives\AgentDriveMount;
use DDD\Domain\AI\Entities\Drives\AgentDriveMounts;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItem;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItems;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListPage;
use DDD\Domain\CloudDrive\Entities\Remote\DriveServiceCalls;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\AI\AgentDriveServiceCallsService;
use DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveFileFinderService;
use DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveStoreService;
use DDD\Domain\CloudDrive\Services\DriveSearchService;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceResponse;
use PHPUnit\Framework\TestCase;

/**
 * One `findFiles` over several spaces of ours: the first mount sends the searches of every space side by side and the
 * hits of all spaces are reranked once; each later mount takes its page without a call of its own, cut to the limit it
 * asks for with the continuation after its kept hits. A search with `in` or a place named in the words stays per mount.
 */
class AgentDriveFinderSideBySideSearchTest extends TestCase
{
    public function testTheSpacesAreSearchedSideBySideAndRerankedOnce(): void
    {
        $finder = static::buildFinder();
        $callProvenance = static::buildCallProvenance('budget');

        $ownDriveResult = $finder->findFiles($callProvenance, static::buildMount('11', true), static::buildRequest('budget', 3));
        $teamResult = $finder->findFiles($callProvenance, static::buildMount('12', false), static::buildRequest('budget', 1));

        self::assertSame(1, $finder->callsService->sideBySideBatchCount);
        self::assertSame(['/spaces/11/search', '/spaces/12/search'], $finder->callsService->sentPaths);
        self::assertSame(0, $finder->callsService->singleSearchCount, 'no mount searched on its own');
        self::assertCount(1, $finder->searchService->rerankedPassageCounts, 'one rerank for both spaces');
        self::assertSame(4, $finder->searchService->rerankedPassageCounts[0]);
        self::assertSame(['b-11.pdf', 'a-11.pdf'], static::findNames($ownDriveResult->agentDriveFiles), 'the joint verdict orders the page');
        self::assertSame(['a-12.pdf'], static::findNames($teamResult->agentDriveFiles), 'cut to the limit of the later mount');
        self::assertSame('1', $teamResult->continuation, 'the next page starts after the kept hit');
    }

    public function testASearchNamingAPlaceStaysPerMount(): void
    {
        foreach ([['query' => 'budget', 'in' => 'drivespaces/team'], ['query' => 'budget team']] as $toolArguments) {
            $finder = static::buildFinder();
            $callProvenance = static::buildCallProvenance('budget');
            $callProvenance->toolArguments = $toolArguments;
            $finder->findFiles($callProvenance, static::buildMount('11', true), static::buildRequest('budget', 3));
            self::assertSame(0, $finder->callsService->sideBySideBatchCount);
            self::assertGreaterThanOrEqual(1, $finder->callsService->singleSearchCount, "the mount searches on its own");
        }
    }

    protected static function buildFinder(): CloudDriveAgentDriveFileFinderService
    {
        $callsService = new class () extends AgentDriveServiceCallsService {
            public int $sideBySideBatchCount = 0;

            public int $singleSearchCount = 0;

            /** @var string[] */
            public array $sentPaths = [];

            public function __construct()
            {
            }

            public function searchSpace(int $driveSpaceId, array $searchParameters): DriveNodeListPage
            {
                $this->singleSearchCount++;
                return new DriveNodeListPage();
            }

            public function requestSearchCallsSideBySide(DriveServiceCalls $driveServiceCalls): void
            {
                $this->sideBySideBatchCount++;
                foreach ($driveServiceCalls->getElements() as $driveServiceCall) {
                    $this->sentPaths[] = $driveServiceCall->path;
                    $spaceId = (int)preg_replace('#\D#', '', $driveServiceCall->path);
                    $items = [];
                    foreach (['a', 'b'] as $index => $letter) {
                        $items[] = ['id' => $spaceId * 10 + $index, 'driveSpaceId' => $spaceId, 'name' => $letter . '-' . $spaceId . '.pdf', 'nodeType' => 'FILE', 'passage' => 'budget ' . $letter, 'matchedBy' => 'WORDS'];
                    }
                    $data = json_decode((string)json_encode(['items' => ['elements' => $items], 'isContentSearchAvailable' => true, 'nextContinuation' => '2']));
                    $driveServiceCall->response = new DriveServiceResponse(200, [], $data);
                }
            }
        };
        $searchService = new class () extends DriveSearchService {
            /** @var int[] */
            public array $rerankedPassageCounts = [];

            protected function findRerankedPassageIndices(string $query, array $passageTexts): ?array
            {
                $this->rerankedPassageCounts[] = count($passageTexts);
                // joined by turns: a-11, a-12, b-11, b-12; keep b-11, a-11, a-12
                return [2, 0, 1];
            }

            protected function getPassageRerankService(): ?object
            {
                return null;
            }
        };
        return new class ($callsService, $searchService) extends CloudDriveAgentDriveFileFinderService {
            public function __construct(public AgentDriveServiceCallsService $callsService, public DriveSearchService $searchService)
            {
            }

            protected function requireSpace(int $driveSpaceId): DriveSpace
            {
                $driveSpace = new DriveSpace();
                $driveSpace->id = $driveSpaceId;
                return $driveSpace;
            }

            protected function getDriveSearchService(): DriveSearchService
            {
                return $this->searchService;
            }

            protected function getAgentDriveServiceCallsService(): AgentDriveServiceCallsService
            {
                return $this->callsService;
            }

            protected function getCloudDriveAgentDriveStoreService(): CloudDriveAgentDriveStoreService
            {
                return new class extends CloudDriveAgentDriveStoreService {
                    public function findRememberedMountsOfCall(AgentToolCallProvenance $callProvenance): ?AgentDriveMounts
                    {
                        $agentDriveMounts = new AgentDriveMounts();
                        foreach (['11', '12'] as $spaceKey) {
                            $agentDriveMount = AgentDriveFinderSideBySideSearchTest::buildMount($spaceKey, $spaceKey === '11');
                            $agentDriveMounts->add($agentDriveMount);
                        }
                        return $agentDriveMounts;
                    }

                    public function buildAgentDriveFile(AgentDriveMount $agentDriveMount, DriveNode $driveNode, ?string $folderPath = null): AgentDriveFile
                    {
                        $agentDriveFile = new AgentDriveFile();
                        $agentDriveFile->name = (string)$driveNode->name;
                        $agentDriveFile->path = (string)$driveNode->name;
                        $agentDriveFile->reference = 'drive/' . $driveNode->id;
                        return $agentDriveFile;
                    }

                    public function markOwnMaterialOfCall(AgentToolCallProvenance $callProvenance, AgentDriveFiles $agentDriveFiles): void
                    {
                    }
                };
            }
        };
    }

    public static function buildMount(string $spaceKey, bool $isOwnDrive): AgentDriveMount
    {
        $agentDriveMount = new AgentDriveMount();
        $agentDriveMount->spaceKey = $spaceKey;
        $agentDriveMount->isOwnDrive = $isOwnDrive;
        $agentDriveMount->mountName = $isOwnDrive ? '' : 'team';
        $agentDriveMount->title = 'Space ' . $spaceKey;
        return $agentDriveMount;
    }

    protected static function buildCallProvenance(string $query): AgentToolCallProvenance
    {
        $callProvenance = new AgentToolCallProvenance();
        $callProvenance->toolArguments = ['query' => $query . ' #2026'];
        return $callProvenance;
    }

    protected static function buildRequest(string $query, int $limit): AgentDriveFindRequest
    {
        $agentDriveFindRequest = new AgentDriveFindRequest();
        $agentDriveFindRequest->query = $query;
        $agentDriveFindRequest->limit = $limit;
        return $agentDriveFindRequest;
    }

    /** @return string[] */
    protected static function findNames(AgentDriveFiles $agentDriveFiles): array
    {
        return array_map(static fn(AgentDriveFile $agentDriveFile): string => $agentDriveFile->name, array_values($agentDriveFiles->getElements()));
    }
}
