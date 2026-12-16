<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents;

use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Drives\AgentDriveFindRequest;
use DDD\Domain\AI\Entities\Drives\AgentDriveMount;
use DDD\Domain\AI\Entities\Drives\AgentDriveMounts;
use DDD\Domain\AI\Entities\Drives\AgentDriveMountSearch;
use DDD\Domain\AI\Entities\Drives\AgentDriveMountSearches;
use DDD\Domain\CloudDrive\Entities\AI\Search\DriveCrossSpaceContinuation;
use DDD\Domain\CloudDrive\Services\AI\MountSearches\Grouped\CloudDriveAgentDriveGroupedMountSearchLoaderService;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceResponse;
use DDD\Tests\CloudDrive\Unit\Agents\Support\FinderInjectedGroupedMountSearchLoaderService;
use DDD\Tests\CloudDrive\Unit\Agents\Support\ReceivedPagesCloudDriveAgentDriveFileFinderService;
use DDD\Tests\CloudDrive\Unit\Core\DriveClientServicesTestCase;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The next page of our drive over many spaces: every space of a grouped page gets the same continuation, so the next
 * page is ONE search across the spaces again (not one request per space, which a drive service with few slots refuses);
 * its hits are reranked once; a page only a person reads is never reranked and never searched again per space; a
 * grouped request refused before any work is sent once more.
 */
class AgentDriveContinuedGroupSearchTest extends DriveClientServicesTestCase
{
    protected function setUp(): void
    {
        if (!interface_exists('DDD\\Domain\\AI\\Services\\Drives\\AgentDriveGroupedMountSearchLoader')) {
            self::markTestSkipped('ddd-agents without the grouped mount search port (before 2.25.2)');
        }
        parent::setUp();
    }

    public function testTheContinuationOfAGroupedPageNamesTheJointPageAndEachSpacesOffset(): void
    {
        $driveCrossSpaceContinuation = DriveCrossSpaceContinuation::create('20', [12 => 5, 11 => 0, 15 => 3]);

        self::assertSame('x20:12-5,15-3', $driveCrossSpaceContinuation->toContinuation(), 'spaces that showed nothing are left out');
        $readBack = DriveCrossSpaceContinuation::fromContinuation('x20:12-5,15-3');
        self::assertSame('20', $readBack?->jointContinuation);
        self::assertSame(5, $readBack->findOffsetOfSpace(12));
        self::assertSame(0, $readBack->findOffsetOfSpace(11));
        self::assertSame('40', DriveCrossSpaceContinuation::fromContinuation('x40')?->jointContinuation);
        foreach (['5', '', 'x', 'xa', 'x20:12', 'x20:12-5,'] as $otherContinuation) {
            self::assertNull(DriveCrossSpaceContinuation::fromContinuation($otherContinuation), $otherContinuation);
        }
    }

    public function testEverySpaceOfAGroupedPageGetsTheSameContinuation(): void
    {
        $finder = new ReceivedPagesCloudDriveAgentDriveFileFinderService();
        $callProvenance = new AgentToolCallProvenance();
        $plans = [
            $finder->buildSearchPlan($callProvenance, static::buildMount('11'), static::buildRequest('x20:12-5')),
            $finder->buildSearchPlan($callProvenance, static::buildMount('12'), static::buildRequest('x20:12-5')),
            $finder->buildSearchPlan($callProvenance, static::buildMount('13'), static::buildRequest('x20:12-5')),
        ];
        self::assertSame(['0', '5', '0'], array_map(static fn ($plan): string => (string)$plan->searchParameters['continuation'], $plans), 'a space searched alone goes on from its own offset');

        $pagesBySpaceId = CloudDriveAgentDriveGroupedMountSearchLoaderService::splitCrossSpaceAnswerIntoContinuedPages(static::buildCrossSpaceAnswer([12, 11, 12], '23'), $plans);

        self::assertSame([11, 12, 13], array_keys($pagesBySpaceId));
        $continuations = array_unique(array_map(static fn ($page): ?string => $page->nextContinuation, $pagesBySpaceId));
        self::assertSame(['x23:11-1,12-7'], array_values($continuations), 'one continuation for the whole group: the joint page and the hits each space showed');

        $lastPages = CloudDriveAgentDriveGroupedMountSearchLoaderService::splitCrossSpaceAnswerIntoContinuedPages(static::buildCrossSpaceAnswer([11], null), $plans);
        self::assertNull($lastPages[11]->nextContinuation, 'no more in the joint search: no space goes on');
    }

    public function testAContinuedGroupIsOneSearchAcrossTheSpacesWithTheJointContinuation(): void
    {
        $finder = new ReceivedPagesCloudDriveAgentDriveFileFinderService();
        $groupedLoader = new FinderInjectedGroupedMountSearchLoaderService($finder);
        $agentDriveMounts = static::buildMounts(['11', '12']);

        self::assertTrue($groupedLoader->isGroupableContinuation('x20:12-5'));
        self::assertFalse($groupedLoader->isGroupableContinuation('5'), 'a space\'s own continuation goes alone');

        $agentDriveMountSearch = $groupedLoader->buildGroupedMountSearch(new AgentToolCallProvenance(), $agentDriveMounts, static::buildRequest('x20:12-5'));

        self::assertNotNull($agentDriveMountSearch);
        parse_str((string)parse_url((string)$agentDriveMountSearch->requestUrl, PHP_URL_QUERY), $query);
        self::assertStringContainsString('/search?', (string)$agentDriveMountSearch->requestUrl);
        self::assertSame('11,12', $query['spaceIds']);
        self::assertSame('20', $query['continuation'], 'the joint page, not a space\'s offset');
        self::assertNull($groupedLoader->buildGroupedMountSearch(new AgentToolCallProvenance(), $agentDriveMounts, static::buildRequest('5')), 'a space\'s own continuation is no group');
    }

    public function testAContinuedGroupIsRerankedOnceAndNoMountReranksAgain(): void
    {
        $finder = new ReceivedPagesCloudDriveAgentDriveFileFinderService();
        $groupedLoader = new FinderInjectedGroupedMountSearchLoaderService($finder);
        $callProvenance = new AgentToolCallProvenance();
        $agentDriveMounts = static::buildMounts(['11', '12', '13']);
        $groupSearch = $groupedLoader->buildGroupedMountSearch($callProvenance, $agentDriveMounts, static::buildRequest('x20'));
        static::answer($groupSearch, 200, (string)json_encode(static::buildCrossSpaceAnswerData([11, 12, 11, 13, 12], '25')));

        $groupedLoader->acceptMountSearchAnswers($callProvenance, static::buildSearches($groupSearch));

        self::assertSame(1, $finder->countingRerankDriveSearchService->rerankCount, 'one rerank of every space\'s hits');
        self::assertSame([5], $finder->countingRerankDriveSearchService->rerankedItemCounts);
        self::assertSame([11, 12, 13], $finder->findReceivedSpaceIds());
        foreach ($agentDriveMounts->getElements() as $agentDriveMount) {
            $plan = $finder->buildSearchPlan($callProvenance, $agentDriveMount, static::buildRequest('x20'));
            $finder->takeSearchPageOfPlan($callProvenance, static::buildRequest('x20'), $plan);
        }
        self::assertSame(1, $finder->countingRerankDriveSearchService->rerankCount, 'the mounts take their pages without a rerank of their own');
        self::assertSame([], $this->requests, 'no mount searches its space again');
    }

    public function testAFirstPageOnlyAPersonReadsIsNeitherRerankedNorSearchedAgainPerSpace(): void
    {
        $finder = new ReceivedPagesCloudDriveAgentDriveFileFinderService();
        $groupedLoader = new FinderInjectedGroupedMountSearchLoaderService($finder);
        $callProvenance = new AgentToolCallProvenance();
        $personRequest = static::buildRequest(null);
        if (!property_exists($personRequest, 'isReadByPersonOnly')) {
            self::markTestSkipped('ddd-agents without isReadByPersonOnly (before 2.27.1)');
        }
        $personRequest->isReadByPersonOnly = true;
        $agentDriveMounts = static::buildMounts(['11', '12']);
        $groupSearch = $groupedLoader->buildGroupedMountSearch($callProvenance, $agentDriveMounts, $personRequest);
        static::answer($groupSearch, 200, (string)json_encode(static::buildCrossSpaceAnswerData([11, 12, 12], '3')));

        $groupedLoader->acceptMountSearchAnswers($callProvenance, static::buildSearches($groupSearch));

        self::assertSame(0, $finder->countingRerankDriveSearchService->rerankCount, 'no rerank, also no joint one');
        self::assertSame([], $finder->findPrefetchedSpaceIds(), 'not the joint prefetch, which a person\'s mount does not read');
        self::assertSame([11, 12], $finder->findReceivedSpaceIds());
        foreach ($agentDriveMounts->getElements() as $agentDriveMount) {
            $page = $finder->takeSearchPageOfPlan($callProvenance, $personRequest, $finder->buildSearchPlan($callProvenance, $agentDriveMount, $personRequest));
            self::assertGreaterThan(0, $page->items->count());
        }
        self::assertSame([], $this->requests, 'no space searched again one after another');
    }

    public function testAGroupedRequestRefusedBeforeAnyWorkIsSentOnceMore(): void
    {
        $finder = new ReceivedPagesCloudDriveAgentDriveFileFinderService();
        $groupedLoader = new FinderInjectedGroupedMountSearchLoaderService($finder);
        $callProvenance = new AgentToolCallProvenance();
        $groupSearch = $groupedLoader->buildGroupedMountSearch($callProvenance, static::buildMounts(['11', '12']), static::buildRequest('x20'));
        static::answer($groupSearch, 429, '{"reasonCode": "TOO_MANY_REQUESTS"}');
        $this->responseQueue[] = new MockResponse((string)json_encode(static::buildCrossSpaceAnswerData([11, 12], null)), ['http_code' => 200, 'response_headers' => ['Content-Type' => 'application/json']]);

        $groupedLoader->acceptMountSearchAnswers($callProvenance, static::buildSearches($groupSearch));

        self::assertCount(1, $this->requests, 'the one grouped request once more, not one search per space');
        self::assertStringContainsString('/search?', $this->requests[0]['url']);
        self::assertSame([11, 12], $finder->findReceivedSpaceIds());
    }

    public function testSpacesRefusedBeforeAnyWorkAreSearchedAgainSideBySide(): void
    {
        $finder = new ReceivedPagesCloudDriveAgentDriveFileFinderService();
        $groupedLoader = new FinderInjectedGroupedMountSearchLoaderService($finder);
        $callProvenance = new AgentToolCallProvenance();
        $agentDriveMountSearches = new AgentDriveMountSearches();
        foreach (['11', '12', '13'] as $spaceKey) {
            $agentDriveMount = static::buildMount($spaceKey);
            $agentDriveMountSearch = $groupedLoader->buildMountSearch($callProvenance, $agentDriveMount, static::buildRequest('4'));
            self::assertNotNull($agentDriveMountSearch);
            $agentDriveMountSearch->isAnswered = true;
            $agentDriveMountSearch->responseStatusCode = $spaceKey === '11' ? 200 : 429;
            $agentDriveMountSearch->responseHeaders = ['content-type' => 'application/json'];
            $agentDriveMountSearch->responseBody = $spaceKey === '11' ? (string)json_encode(static::buildCrossSpaceAnswerData([11], null)) : '{"reasonCode": "TOO_MANY_REQUESTS"}';
            $agentDriveMountSearches->add($agentDriveMountSearch);
        }
        $this->queueJson((string)json_encode(static::buildCrossSpaceAnswerData([12], null)), (string)json_encode(static::buildCrossSpaceAnswerData([13], null)));

        $groupedLoader->acceptMountSearchAnswers($callProvenance, $agentDriveMountSearches);

        self::assertCount(2, $this->requests, 'the two refused spaces once more, in one window');
        self::assertStringContainsString('/spaces/12/search', $this->requests[0]['url']);
        self::assertStringContainsString('/spaces/13/search', $this->requests[1]['url']);
        self::assertSame([11, 12, 13], $finder->findReceivedSpaceIds(), 'no mount searches its space on its own afterwards');
    }

    public function testTheSpacesOfASearchAreReadSideBySideIntoTheMemo(): void
    {
        /** @var \DDD\Domain\CloudDrive\Services\DriveSpacesService $driveSpacesService */
        $driveSpacesService = \DDD\Infrastructure\Services\DDDService::instance()->getService(\DDD\Domain\CloudDrive\Services\DriveSpacesService::class);
        foreach ([11, 12, 13] as $driveSpaceId) {
            $this->queueJson('{"driveSpace": {"id": ' . $driveSpaceId . ', "name": "Space"}, "item": {"id": ' . $driveSpaceId . '}}');
        }
        static::getDriveServiceClient()->forgetReadMemo();

        $this->asSystem(static fn () => $driveSpacesService->prefetchSpaces([11, 12, 13]));
        $driveSpace = $this->asSystem(static fn () => $driveSpacesService->requireSpaceWithRight(12));

        self::assertSame(12, (int)$driveSpace->id);
        self::assertCount(3, $this->requests, 'three reads in one window, the check of the space answered from the memo');
    }

    protected static function answer(?AgentDriveMountSearch $agentDriveMountSearch, int $statusCode, string $answerJson): void
    {
        self::assertNotNull($agentDriveMountSearch);
        $agentDriveMountSearch->mountKey = 'group:1';
        $agentDriveMountSearch->isAnswered = true;
        $agentDriveMountSearch->responseStatusCode = $statusCode;
        $agentDriveMountSearch->responseHeaders = ['content-type' => 'application/json'];
        $agentDriveMountSearch->responseBody = $answerJson;
    }

    protected static function buildSearches(AgentDriveMountSearch $agentDriveMountSearch): AgentDriveMountSearches
    {
        $agentDriveMountSearches = new AgentDriveMountSearches();
        $agentDriveMountSearches->add($agentDriveMountSearch);
        return $agentDriveMountSearches;
    }

    /**
     * @param int[] $driveSpaceIdsOfItems the space of each hit, in the joint order
     */
    protected static function buildCrossSpaceAnswer(array $driveSpaceIdsOfItems, ?string $nextContinuation): DriveServiceResponse
    {
        return new DriveServiceResponse(200, [], json_decode((string)json_encode(static::buildCrossSpaceAnswerData($driveSpaceIdsOfItems, $nextContinuation))));
    }

    /**
     * @param int[] $driveSpaceIdsOfItems
     * @return array<string, mixed>
     */
    protected static function buildCrossSpaceAnswerData(array $driveSpaceIdsOfItems, ?string $nextContinuation): array
    {
        $items = [];
        foreach ($driveSpaceIdsOfItems as $itemIndex => $driveSpaceId) {
            $items[] = ['id' => 100 + $itemIndex, 'driveSpaceId' => $driveSpaceId, 'name' => 'report-' . $itemIndex . '.pdf', 'nodeType' => 'FILE', 'matchedBy' => 'WORDS', 'passage' => 'the report'];
        }
        return ['items' => ['elements' => $items], 'isContentSearchAvailable' => true, 'nextContinuation' => $nextContinuation];
    }

    protected static function buildRequest(?string $continuation): AgentDriveFindRequest
    {
        $agentDriveFindRequest = new AgentDriveFindRequest();
        $agentDriveFindRequest->query = 'report';
        $agentDriveFindRequest->limit = 20;
        $agentDriveFindRequest->continuation = $continuation;
        return $agentDriveFindRequest;
    }

    /**
     * @param string[] $spaceKeys
     */
    protected static function buildMounts(array $spaceKeys): AgentDriveMounts
    {
        $agentDriveMounts = new AgentDriveMounts();
        foreach ($spaceKeys as $spaceKey) {
            $agentDriveMount = static::buildMount($spaceKey);
            $agentDriveMounts->add($agentDriveMount);
        }
        return $agentDriveMounts;
    }

    protected static function buildMount(string $spaceKey): AgentDriveMount
    {
        $agentDriveMount = new AgentDriveMount();
        $agentDriveMount->storeName = 'clouddrive';
        $agentDriveMount->spaceKey = $spaceKey;
        $agentDriveMount->isOwnDrive = $spaceKey === '11';
        $agentDriveMount->mountName = $spaceKey === '11' ? '' : 'space-' . $spaceKey;
        $agentDriveMount->title = 'Space ' . $spaceKey;
        return $agentDriveMount;
    }
}
