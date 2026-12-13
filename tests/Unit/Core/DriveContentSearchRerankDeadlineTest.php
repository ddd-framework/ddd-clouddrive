<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Core;

use DDD\Domain\AI\Repo\Argus\Texts\Rerank\ArgusPassageRerank;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItem;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItems;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchRequest;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchResult;
use DDD\Domain\CloudDrive\Services\DriveSearchService;
use DDD\Domain\CloudDrive\Services\Search\Rerank\DriveSearchPassageRerankService;
use DDD\Infrastructure\Libs\Config;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveCrossSpaceSearchGetResponseDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveNodesGetResponseDto;
use PHPUnit\Framework\TestCase;

/**
 * The rerank of a content search within its deadline: past the deadline (or on a failed model call) the hits keep the
 * fused order and carry no score; a verdict scores every judged hit (kept 1.0, left out 0.0) and leaves the hits beyond
 * the rerank's candidates unjudged. The service's `meaningSkipped` is read.
 */
class DriveContentSearchRerankDeadlineTest extends DriveClientServicesTestCase
{
    protected function tearDown(): void
    {
        Config::resetSettingOverridesForTest();
        parent::tearDown();
    }

    public function testAVerdictScoresTheJudgedHitsOnly(): void
    {
        $fakeRerankService = new class () {
            public const int MAX_RERANK_CANDIDATES = 3;

            /** @param string[] $passageTexts */
            public function rerankPassageIndices(string $query, array $passageTexts): array
            {
                return [2];
            }
        };
        $driveNodeListItems = $this->buildSearchService($fakeRerankService)->rerankContentHitsWhenDue('plan', true, true, static::buildItems(4));

        self::assertSame([3, 1, 2, 4], static::findItemIds($driveNodeListItems), 'the kept hit first, the rest in fused order');
        self::assertSame([1 => 0.0, 2 => 0.0, 3 => 1.0, 4 => null], static::findScoresById($driveNodeListItems), 'the 4th was beyond the candidates');
    }

    public function testPastTheDeadlineTheFusedOrderStaysAndNothingIsScored(): void
    {
        Config::overrideSettingForTest(DriveSearchService::SETTING_RERANK_DEADLINE_MILLISECONDS, 20);
        $slowRerankService = new class () {
            /** @param string[] $passageTexts */
            public function rerankPassageIndices(string $query, array $passageTexts): array
            {
                usleep(60_000);
                return [2, 1, 0];
            }
        };
        $driveNodeListItems = $this->buildSearchService($slowRerankService)->rerankContentHitsWhenDue('plan', true, true, static::buildItems(3));

        self::assertSame([1, 2, 3], static::findItemIds($driveNodeListItems));
        self::assertSame([1 => null, 2 => null, 3 => null], static::findScoresById($driveNodeListItems));
    }

    public function testTheDeadlineReachesTheRerankThatTakesItAndAFailedCallKeepsTheOrder(): void
    {
        Config::overrideSettingForTest(DriveSearchService::SETTING_RERANK_DEADLINE_MILLISECONDS, 1500);
        $deadlineRerankService = new class () {
            public ?int $deadlineMilliseconds = null;

            /** @param string[] $passageTexts */
            public function rerankPassageIndices(string $query, array $passageTexts): array
            {
                return [2, 1, 0];
            }

            /** @param string[] $passageTexts */
            public function rerankPassageIndicesWithinDeadline(string $query, array $passageTexts, int $deadlineMilliseconds): ?array
            {
                $this->deadlineMilliseconds = $deadlineMilliseconds;
                return null;
            }
        };
        $driveNodeListItems = $this->buildSearchService($deadlineRerankService)->rerankContentHitsWhenDue('plan', true, true, static::buildItems(3));

        self::assertSame(1500, $deadlineRerankService->deadlineMilliseconds);
        self::assertSame([1, 2, 3], static::findItemIds($driveNodeListItems));
    }

    public function testTheClientsRerankGivesTheModelCallTheDeadlineAndNamesAFailedCall(): void
    {
        foreach ([true => [1, 0], false => null] as $isReranked => $expectedIndices) {
            $rerankService = new class () extends DriveSearchPassageRerankService {
                public bool $answers = true;

                public ?ArgusPassageRerank $modelCall = null;

                public function __construct()
                {
                }

                protected function createPassageRerank(): ArgusPassageRerank
                {
                    $answers = $this->answers;
                    $this->modelCall = new class ($answers) extends ArgusPassageRerank {
                        public function __construct(public bool $answers)
                        {
                        }

                        public function argusLoad(bool $useArgusEntityCache = true, bool $useApiACallCache = true, bool $displayCall = false, bool $displayResponse = false, bool $autoloadCurrentObject = true, ?int $apiCallCacheLifetime = null): void
                        {
                            $this->reranked = $this->answers;
                            $this->rankedIndices = [1, 0];
                        }
                    };
                    return $this->prepareModelCall($this->modelCall);
                }

                protected function findCachedRerankVerdict(string $query, array $sentPassageTexts): ?array
                {
                    return null;
                }

                protected function storeRerankVerdict(string $query, array $sentPassageTexts, array $verdict): void
                {
                }
            };
            $rerankService->answers = (bool)$isReranked;

            self::assertSame($expectedIndices, $rerankService->rerankPassageIndicesWithinDeadline('plan', ['a', 'b'], 2500));
            self::assertSame(2.5, $rerankService->modelCall->getArgusSettings()->timeout);
        }
    }

    public function testTheServicesMeaningSkippedIsRead(): void
    {
        $this->queueJson('{"items":{"elements":[{"id":1,"driveSpaceId":2,"name":"Plan.pdf","passage":"plan","matchedBy":"WORDS"}]},"isContentSearchAvailable":true,"meaningSkipped":true}');
        $this->queueJson('{"items":{"elements":[]},"isContentSearchAvailable":true}');
        $driveSearchService = $this->buildSearchService(null);
        $driveSearchRequest = new DriveSearchRequest();
        $driveSearchRequest->query = 'plan';
        $driveSearchRequest->inContent = true;

        self::assertTrue($driveSearchService->searchReadableSpaces($driveSearchRequest)->isMeaningSkipped);
        self::assertFalse($driveSearchService->searchReadableSpaces($driveSearchRequest)->isMeaningSkipped, 'a service without the flag');
    }

    public function testTheServicesMeaningSkippedReasonAndMatchedPartAreReadAndAnswered(): void
    {
        $this->queueJson('{"items":{"elements":[{"id":1,"driveSpaceId":2,"name":"Plan.pdf","passage":"plan","matchedBy":"WORDS","matchedPart":"DESCRIPTION"}]},"isContentSearchAvailable":true,"meaningSkipped":true,"meaningSkippedReason":"DEADLINE"}');
        $this->queueJson('{"items":{"elements":[{"id":1,"driveSpaceId":2,"name":"Plan.pdf","passage":"plan","matchedBy":"WORDS"}]},"isContentSearchAvailable":true}');
        $driveSearchService = $this->buildSearchService(null);
        $driveSearchRequest = new DriveSearchRequest();
        $driveSearchRequest->query = 'plan';
        $driveSearchRequest->inContent = true;

        $driveSearchResult = $driveSearchService->searchReadableSpaces($driveSearchRequest);
        self::assertSame(DriveSearchResult::MEANING_SKIPPED_REASON_DEADLINE, $driveSearchResult->meaningSkippedReason);
        self::assertSame(DriveNodeListItem::MATCHED_PART_DESCRIPTION, $driveSearchResult->items->first()->matchedPart);
        $olderServiceResult = $driveSearchService->searchReadableSpaces($driveSearchRequest);
        self::assertNull($olderServiceResult->meaningSkippedReason, 'an older service sends no reason');
        self::assertNull($olderServiceResult->items->first()->matchedPart, 'an older service sends no matched part');

        // the answers of a drive service declare the fields, optional with the defaults of an older service
        foreach ([new DriveNodesGetResponseDto(), new DriveCrossSpaceSearchGetResponseDto()] as $responseDto) {
            self::assertFalse($responseDto->meaningSkipped);
            self::assertNull($responseDto->meaningSkippedReason);
            $responseDto->meaningSkipped = true;
            $responseDto->meaningSkippedReason = DriveSearchResult::MEANING_SKIPPED_REASON_EMBEDDER_UNAVAILABLE;
            $serialized = $responseDto->toObject();
            self::assertTrue($serialized["meaningSkipped"]);
            self::assertSame('EMBEDDER_UNAVAILABLE', $serialized["meaningSkippedReason"]);
        }
    }

    public function testTheMeaningSimilaritiesAreReadAndAnswered(): void
    {
        $this->queueJson('{"items":{"elements":[{"id":4,"name":"helmet.png","rankClass":"MEANING","searchScore":0.016,"meaningSimilarity":0.412}]},"isContentSearchAvailable":true,"bestMeaningSimilarity":0.412,"meaningSimilarityAtRank5":0.371}');
        $this->queueJson('{"items":{"elements":[{"id":4,"name":"helmet.png"}]},"isContentSearchAvailable":true}');
        $driveSearchService = $this->buildSearchService(null);
        $driveSearchRequest = new DriveSearchRequest();
        $driveSearchRequest->query = 'e-bike leasing';
        $driveSearchRequest->inContent = true;

        $driveSearchResult = $driveSearchService->searchReadableSpaces($driveSearchRequest);
        self::assertSame(0.412, $driveSearchResult->bestMeaningSimilarity);
        self::assertSame(0.371, $driveSearchResult->meaningSimilarityAtRank5);
        self::assertSame(0.412, $driveSearchResult->items->first()->meaningSimilarity);
        $olderServiceResult = $driveSearchService->searchReadableSpaces($driveSearchRequest);
        self::assertNull($olderServiceResult->bestMeaningSimilarity);
        self::assertNull($olderServiceResult->meaningSimilarityAtRank5);
        self::assertNull($olderServiceResult->items->first()->meaningSimilarity);
        foreach ([new DriveNodesGetResponseDto(), new DriveCrossSpaceSearchGetResponseDto()] as $responseDto) {
            $responseDto->bestMeaningSimilarity = 0.5;
            $responseDto->meaningSimilarityAtRank5 = 0.4;
            $serialized = $responseDto->toObject();
            self::assertSame(0.5, $serialized['bestMeaningSimilarity']);
            self::assertSame(0.4, $serialized['meaningSimilarityAtRank5']);
        }
    }

    public function testTheServicesSkippedStagesAndTimingsAreReadAndAnswered(): void
    {
        $this->queueJson('{"items":{"elements":[]},"isContentSearchAvailable":true,"meaningSkipped":true,"skippedStages":["MEANING","FACETS"],"searchTimings":"run;dur=900, content-embed;dur=0"}');
        $this->queueJson('{"items":{"elements":[]},"isContentSearchAvailable":true}');
        $driveSearchService = $this->buildSearchService(null);
        $driveSearchRequest = new DriveSearchRequest();
        $driveSearchRequest->query = 'auge';
        $driveSearchRequest->inContent = true;

        $driveSearchResult = $driveSearchService->searchReadableSpaces($driveSearchRequest);
        self::assertSame([DriveSearchResult::SKIPPED_STAGE_MEANING, DriveSearchResult::SKIPPED_STAGE_FACETS], $driveSearchResult->skippedStages);
        self::assertSame('run;dur=900, content-embed;dur=0', $driveSearchResult->searchTimings);
        $olderServiceResult = $driveSearchService->searchReadableSpaces($driveSearchRequest);
        self::assertSame([], $olderServiceResult->skippedStages);
        self::assertNull($olderServiceResult->searchTimings);

        // the host's stages first, then the service's prefixed
        $searchTimings = DriveSearchControllerForTimings::buildSearchTimings(['translate' => 2, 'service' => 640], $driveSearchResult->searchTimings);
        self::assertSame('translate;dur=2, service;dur=640, total;dur=642, service-run;dur=900, service-content-embed;dur=0', $searchTimings);
        self::assertSame('translate;dur=2, total;dur=2', DriveSearchControllerForTimings::buildSearchTimings(['translate' => 2], null));
        foreach ([new DriveNodesGetResponseDto(), new DriveCrossSpaceSearchGetResponseDto()] as $responseDto) {
            self::assertSame([], $responseDto->skippedStages);
            self::assertNull($responseDto->searchTimings);
        }
    }

    protected function buildSearchService(?object $fakeRerankService): DriveSearchService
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

    protected static function buildItems(int $count): DriveNodeListItems
    {
        $driveNodeListItems = new DriveNodeListItems();
        foreach (range(1, $count) as $itemId) {
            $driveNodeListItem = new DriveNodeListItem();
            $driveNodeListItem->id = $itemId;
            $driveNodeListItem->name = 'file-' . $itemId . '.pdf';
            $driveNodeListItem->passage = 'passage ' . $itemId;
            $driveNodeListItems->add($driveNodeListItem);
        }
        return $driveNodeListItems;
    }

    /** @return int[] */
    protected static function findItemIds(DriveNodeListItems $driveNodeListItems): array
    {
        return array_map(static fn(DriveNodeListItem $driveNodeListItem): int => $driveNodeListItem->id, array_values($driveNodeListItems->getElements()));
    }

    /** @return array<int, float|null> */
    protected static function findScoresById(DriveNodeListItems $driveNodeListItems): array
    {
        $scoresById = [];
        foreach ($driveNodeListItems->getElements() as $driveNodeListItem) {
            $scoresById[$driveNodeListItem->id] = $driveNodeListItem->rerankScore;
        }
        ksort($scoresById);
        return $scoresById;
    }
}
