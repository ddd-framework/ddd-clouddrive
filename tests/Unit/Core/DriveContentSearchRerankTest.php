<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Core;

use DDD\Domain\Base\Entities\StaticRegistry;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItem;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItems;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodes;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchRequest;
use DDD\Domain\CloudDrive\Services\DriveActorNamesService;
use DDD\Domain\CloudDrive\Services\DriveNodesService;
use DDD\Domain\CloudDrive\Services\DriveSearchService;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceResponse;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Services\DDDService;
use DDD\Presentation\Api\Admin\CloudDrive\CloudDriveControllerTrait;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveCrossSpaceSearchGetResponseDto;
use RuntimeException;
use stdClass;

/**
 * The content search of the drive service (content index): the client reads `passage`, `page`, `matchedBy` of each hit
 * and `isContentSearchAvailable` / `isMeaningSearchAvailable` of the answer, and reranks a content page with ddd-ai's
 * passage rerank when it is installed, the setting is on and the request asked for `inContent`.
 */
class DriveContentSearchRerankTest extends DriveClientServicesTestCase
{
    /** @var string[] The services a host overrides at the same path: the package's own are tested here */
    public const array PACKAGE_SERVICES = [DriveActorNamesService::class, DriveNodesService::class, DriveSearchService::class];

    protected const string CONTENT_ANSWER = '{"items":{"elements":['
        . '{"id":1,"driveSpaceId":2,"name":"Plan.pdf","passage":"the budget plan for spring","page":3,"matchedBy":"MEANING"},'
        . '{"id":2,"driveSpaceId":2,"name":"Notes.txt","passage":"notes on the budget","page":null,"matchedBy":"WORDS"},'
        . '{"id":3,"driveSpaceId":2,"name":"Budget.xlsx","matchedBy":"NAME"}'
        . ']},"isContentSearchAvailable":true,"isMeaningSearchAvailable":false}';

    protected function setUp(): void
    {
        parent::setUp();
        foreach (static::PACKAGE_SERVICES as $serviceClass) {
            StaticRegistry::$frameworkToAppClassNames[$serviceClass] = $serviceClass;
        }
    }

    protected function tearDown(): void
    {
        Config::resetSettingOverridesForTest();
        foreach (static::PACKAGE_SERVICES as $serviceClass) {
            unset(StaticRegistry::$frameworkToAppClassNames[$serviceClass]);
        }
        parent::tearDown();
    }

    public function testTheContentFieldsOfHitsAndAnswerAreRead(): void
    {
        $this->queueJson(static::CONTENT_ANSWER);
        $driveSearchService = $this->buildSearchServiceWithRerank($this->buildFakeRerankService([0, 1, 2]));

        $driveSearchResult = $driveSearchService->searchReadableSpaces($this->buildContentSearchRequest());

        $this->assertTrue($driveSearchResult->isContentSearchAvailable);
        $this->assertFalse($driveSearchResult->isMeaningSearchAvailable);
        $items = array_values($driveSearchResult->items->getElements());
        $this->assertSame('the budget plan for spring', $items[0]->passage);
        $this->assertSame(3, $items[0]->page);
        $this->assertSame(DriveNodeListItem::MATCHED_BY_MEANING, $items[0]->matchedBy);
        $this->assertNull($items[1]->page);
        $this->assertSame(DriveNodeListItem::MATCHED_BY_WORDS, $items[1]->matchedBy);
        $this->assertNull($items[2]->passage);
        $this->assertSame(DriveNodeListItem::MATCHED_BY_NAME, $items[2]->matchedBy);
        parse_str((string)parse_url($this->requests[0]['url'], PHP_URL_QUERY), $query);
        $this->assertSame('true', $query['inContent'] ?? null);
    }

    public function testAnOlderServiceLeavesTheFieldsAtTheirDefaults(): void
    {
        $this->queueJson('{"items":{"elements":[{"id":1,"driveSpaceId":2,"name":"Plan.pdf"}]},"unsupportedFilters":["inContent"]}');
        $driveSearchResult = $this->buildSearchServiceWithRerank($this->buildFakeRerankService([0]))->searchReadableSpaces($this->buildContentSearchRequest());

        $this->assertFalse($driveSearchResult->isContentSearchAvailable);
        $this->assertFalse($driveSearchResult->isMeaningSearchAvailable);
        $this->assertNull($driveSearchResult->items->first()->passage);
        $this->assertNull($driveSearchResult->items->first()->matchedBy);
    }

    public function testAContentPageIsRerankedAndDroppedHitsKeepTheirFusedOrderAfterTheRankedOnes(): void
    {
        $this->queueJson(static::CONTENT_ANSWER);
        $fakeRerankService = $this->buildFakeRerankService([2, 0]);
        $driveSearchResult = $this->buildSearchServiceWithRerank($fakeRerankService)->searchReadableSpaces($this->buildContentSearchRequest());

        $this->assertSame([3, 1, 2], $this->findItemIds($driveSearchResult->items));
        $this->assertCount(1, $fakeRerankService->calls);
        $this->assertSame('budget plan', $fakeRerankService->calls[0]['query']);
        $this->assertSame(
            ["Plan.pdf\nthe budget plan for spring", "Notes.txt\nnotes on the budget", 'Budget.xlsx'],
            $fakeRerankService->calls[0]['passageTexts'],
            'name, a newline and the passage; the name alone without passage'
        );
    }

    public function testNoRerankWithoutInContent(): void
    {
        $this->queueJson(static::CONTENT_ANSWER);
        $fakeRerankService = $this->buildFakeRerankService([2, 1, 0]);
        $driveSearchRequest = $this->buildContentSearchRequest();
        $driveSearchRequest->inContent = null;
        $driveSearchResult = $this->buildSearchServiceWithRerank($fakeRerankService)->searchReadableSpaces($driveSearchRequest);

        $this->assertSame([1, 2, 3], $this->findItemIds($driveSearchResult->items));
        $this->assertSame([], $fakeRerankService->calls);
    }

    public function testNoRerankWhenTheServiceDidNotSearchTheContent(): void
    {
        $this->queueJson(str_replace('"isContentSearchAvailable":true', '"isContentSearchAvailable":false', static::CONTENT_ANSWER));
        $fakeRerankService = $this->buildFakeRerankService([2, 1, 0]);
        $driveSearchResult = $this->buildSearchServiceWithRerank($fakeRerankService)->searchReadableSpaces($this->buildContentSearchRequest());

        $this->assertSame([1, 2, 3], $this->findItemIds($driveSearchResult->items));
        $this->assertSame([], $fakeRerankService->calls);
    }

    public function testNoRerankWithTheSettingOff(): void
    {
        Config::overrideSettingForTest(DriveSearchService::SETTING_RERANK_CONTENT_HITS, false);
        $this->queueJson(static::CONTENT_ANSWER);
        $fakeRerankService = $this->buildFakeRerankService([2, 1, 0]);
        $driveSearchResult = $this->buildSearchServiceWithRerank($fakeRerankService)->searchReadableSpaces($this->buildContentSearchRequest());

        $this->assertSame([1, 2, 3], $this->findItemIds($driveSearchResult->items));
        $this->assertSame([], $fakeRerankService->calls);
    }

    public function testNoRerankWhenDddAiIsNotInstalled(): void
    {
        $this->queueJson(static::CONTENT_ANSWER);
        $driveSearchService = new class () extends DriveSearchService {
            public const string PASSAGE_RERANK_SERVICE_CLASS = 'DDD\\Domain\\AI\\Services\\Texts\\Rerank\\NotInstalledPassageRerankService';
        };
        $driveSearchResult = $driveSearchService->searchReadableSpaces($this->buildContentSearchRequest());

        $this->assertSame([1, 2, 3], $this->findItemIds($driveSearchResult->items));
    }

    public function testAFailingRerankKeepsTheFusedOrderAndNeverThrows(): void
    {
        $this->queueJson(static::CONTENT_ANSWER);
        $fakeRerankService = $this->buildFakeRerankService([2, 1, 0]);
        $fakeRerankService->failure = new RuntimeException('model down');
        $driveSearchResult = $this->buildSearchServiceWithRerank($fakeRerankService)->searchReadableSpaces($this->buildContentSearchRequest());

        $this->assertSame([1, 2, 3], $this->findItemIds($driveSearchResult->items));
    }

    public function testASingleHitIsNotReranked(): void
    {
        $fakeRerankService = $this->buildFakeRerankService([0]);
        $driveNodeListItems = new DriveNodeListItems();
        $driveNodeListItem = new DriveNodeListItem();
        $driveNodeListItem->id = 9;
        $driveNodeListItems->add($driveNodeListItem);
        $this->buildSearchServiceWithRerank($fakeRerankService)->rerankContentHitsWhenDue('plan', true, true, $driveNodeListItems);
        $this->assertSame([], $fakeRerankService->calls);
    }

    public function testThePerSpacePageAndTheAdminAnswerCarryTheFlags(): void
    {
        $data = json_decode(static::CONTENT_ANSWER, false);
        $data->driveNodes = (object)['elements' => []];
        $driveServiceResponse = new DriveServiceResponse(200, [], $data instanceof stdClass ? $data : new stdClass());

        /** @var DriveNodesService $driveNodesService */
        $driveNodesService = DDDService::instance()->getService(DriveNodesService::class);
        $driveNodeListPage = $driveNodesService->buildListPageOfAnswer($driveServiceResponse);
        $this->assertTrue($driveNodeListPage->isContentSearchAvailable);
        $this->assertFalse($driveNodeListPage->isMeaningSearchAvailable);
        $this->assertSame('the budget plan for spring', $driveNodeListPage->items->first()->passage);

        $controllerClass = get_class(new class () {
            use CloudDriveControllerTrait;
        });
        /** @var DriveCrossSpaceSearchGetResponseDto $responseDto */
        $responseDto = $controllerClass::hydrateDriveResponseDto($driveServiceResponse, DriveCrossSpaceSearchGetResponseDto::class);
        $this->assertTrue($responseDto->isContentSearchAvailable);
        $this->assertFalse($responseDto->isMeaningSearchAvailable);
        $this->assertSame(DriveNodeListItem::MATCHED_BY_MEANING, $responseDto->items->first()->matchedBy);
    }

    public function testNodesFollowTheOrderOfTheItems(): void
    {
        $driveNodeListItems = new DriveNodeListItems();
        $driveNodes = new DriveNodes();
        foreach ([3, 1] as $itemId) {
            $driveNodeListItem = new DriveNodeListItem();
            $driveNodeListItem->id = $itemId;
            $driveNodeListItems->add($driveNodeListItem);
        }
        foreach ([1, 2, 3] as $nodeId) {
            $driveNode = new DriveNode();
            $driveNode->id = $nodeId;
            $driveNodes->add($driveNode);
        }
        (new DriveSearchService())->orderNodesLikeItems($driveNodes, $driveNodeListItems);
        $this->assertSame([3, 1, 2], array_map(static fn(DriveNode $driveNode): int => (int)$driveNode->id, array_values($driveNodes->getElements())));
    }

    protected function buildContentSearchRequest(): DriveSearchRequest
    {
        $driveSearchRequest = new DriveSearchRequest();
        $driveSearchRequest->query = 'budget plan';
        $driveSearchRequest->inContent = true;
        return $driveSearchRequest;
    }

    /** @return int[] */
    protected function findItemIds(DriveNodeListItems $driveNodeListItems): array
    {
        return array_map(static fn(DriveNodeListItem $driveNodeListItem): int => $driveNodeListItem->id, array_values($driveNodeListItems->getElements()));
    }

    /**
     * A stand-in of ddd-ai's AIPassageRerankService: records each call and answers the given indices
     *
     * @param int[] $rankedPassageIndices
     */
    protected function buildFakeRerankService(array $rankedPassageIndices): object
    {
        return new class ($rankedPassageIndices) {
            /** @var array<int, array{query: string, passageTexts: string[]}> */
            public array $calls = [];

            public ?RuntimeException $failure = null;

            /** @param int[] $rankedPassageIndices */
            public function __construct(public array $rankedPassageIndices)
            {
            }

            /**
             * @param string[] $passageTexts
             * @return int[]
             */
            public function rerankPassageIndices(string $query, array $passageTexts): array
            {
                $this->calls[] = ['query' => $query, 'passageTexts' => $passageTexts];
                if ($this->failure !== null) {
                    throw $this->failure;
                }
                return $this->rankedPassageIndices;
            }
        };
    }

    protected function buildSearchServiceWithRerank(object $fakeRerankService): DriveSearchService
    {
        $driveSearchService = new class () extends DriveSearchService {
            public ?object $fakeRerankService = null;

            protected function getPassageRerankService(): ?object
            {
                return $this->fakeRerankService;
            }
        };
        $driveSearchService->fakeRerankService = $fakeRerankService;
        return $driveSearchService;
    }
}
