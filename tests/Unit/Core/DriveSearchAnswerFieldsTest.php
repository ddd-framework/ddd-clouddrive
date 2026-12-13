<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Core;

use DDD\Domain\Base\Entities\StaticRegistry;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItem;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItems;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchRequest;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchScope;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveTextRange;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveTextRanges;
use DDD\Domain\CloudDrive\Services\DriveActorNamesService;
use DDD\Domain\CloudDrive\Services\DriveNodesService;
use DDD\Domain\CloudDrive\Services\DriveSearchService;
use DDD\Infrastructure\Libs\Config;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveCrossSpaceSearchGetRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveSearchGetRequestDto;

/**
 * The answer fields of a content search a screen builds on: per hit the rank class and score, highlights in UTF-16 code
 * units, page kind and line, the cut marker; per answer the quality cut, the count below it and the scope. The screen
 * keeps the service's order (no rerank unless `search.rerankScreenContentHits`); `includeBelowCut` is forwarded.
 */
class DriveSearchAnswerFieldsTest extends DriveClientServicesTestCase
{
    /** @var string[] */
    public const array PACKAGE_SERVICES = [DriveActorNamesService::class, DriveNodesService::class, DriveSearchService::class];

    protected const string RANKED_ANSWER = '{"items":{"elements":['
        . '{"id":1,"driveSpaceId":2,"name":"Lernkarten.pdf","rankClass":"NAME_PREFIX","searchScore":0.03,"matchedBy":"NAME",'
        . '"nameHighlights":{"elements":[{"start":0,"length":10}]},"isBelowCut":false},'
        . '{"id":2,"driveSpaceId":2,"name":"Deck.pptx","rankClass":"ALL_WORDS","searchScore":0.02,"matchedBy":"WORDS","passage":"Lernkarten im Kurs",'
        . '"page":4,"pageKind":"SLIDE","isReadByOcr":true,"passageHighlights":{"elements":[{"start":0,"length":10}]}},'
        . '{"id":3,"driveSpaceId":2,"name":"IMG_7.jpg","rankClass":"MEANING","matchedBy":"MEANING","passage":"Karteikarten auf einem Tisch.","meaningMatchText":"Karteikarten auf einem Tisch.","line":12,"isBelowCut":true}'
        . ']},"isContentSearchAvailable":true,"isMeaningSearchAvailable":true,"isQualityCutApplied":true,"belowCutCount":7,"unreadableFileCount":4,"meaningPendingFileCount":1,"contentIndexPendingFileCount":3,"contentWordsPendingFileCount":2,'
        . '"scope":{"kind":"ALL_SPACES","spaceCount":3,"includesSubfolders":false}}';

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

    public function testTheRankFieldsOfHitsAndAnswerAreRead(): void
    {
        $this->queueJson(static::RANKED_ANSWER);
        $driveSearchRequest = new DriveSearchRequest();
        $driveSearchRequest->query = 'Lernkarten';
        $driveSearchRequest->inContent = true;
        $driveSearchRequest->includeBelowCut = true;
        $driveSearchResult = $this->getSearchService()->searchReadableSpaces($driveSearchRequest);

        $this->assertTrue($driveSearchResult->isQualityCutApplied);
        $this->assertSame(7, $driveSearchResult->belowCutCount);
        $this->assertSame(DriveSearchScope::KIND_ALL_SPACES, $driveSearchResult->scope?->kind);
        $this->assertSame(3, $driveSearchResult->scope?->spaceCount);
        $this->assertNull($driveSearchResult->facets, 'reserved');
        $items = array_values($driveSearchResult->items->getElements());
        $this->assertSame([DriveNodeListItem::RANK_CLASS_NAME_PREFIX, DriveNodeListItem::RANK_CLASS_ALL_WORDS, DriveNodeListItem::RANK_CLASS_MEANING], array_map(static fn (DriveNodeListItem $item): ?string => $item->rankClass, $items));
        $this->assertSame([0, 10], $this->findFirstRange($items[0]->nameHighlights));
        $this->assertSame([0, 10], $this->findFirstRange($items[1]->passageHighlights));
        $this->assertSame([4, DriveNodeListItem::PAGE_KIND_SLIDE], [$items[1]->page, $items[1]->pageKind]);
        $this->assertSame(12, $items[2]->line);
        $this->assertTrue($items[2]->isBelowCut);
        $this->assertSame('Karteikarten auf einem Tisch.', $items[2]->meaningMatchText, 'the matched part of a picture\'s caption');
        $this->assertTrue($items[1]->isReadByOcr);
        $this->assertNull($items[0]->isReadByOcr, 'not answered: not known');
        $this->assertSame(4, $driveSearchResult->unreadableFileCount);
        $this->assertSame([1, 3, 2], [$driveSearchResult->meaningPendingFileCount, $driveSearchResult->contentIndexPendingFileCount, $driveSearchResult->contentWordsPendingFileCount], 'owed meaning of the page, owed index work of the places');
        parse_str((string)parse_url($this->requests[0]['url'], PHP_URL_QUERY), $query);
        $this->assertSame('true', $query['includeBelowCut'] ?? null);
    }

    public function testTheScreenKeepsTheServicesOrderUnlessItsRerankIsSwitchedOn(): void
    {
        $driveSearchService = new class () extends DriveSearchService {
            /** @var int Calls of the passage rerank */
            public int $rerankCallCount = 0;

            protected function getPassageRerankService(): ?object
            {
                $this->rerankCallCount++;
                return null;
            }
        };
        $driveNodeListItems = $this->buildItems([1, 2, 3]);
        $this->assertSame($driveNodeListItems, $driveSearchService->rankScreenContentHits('plan', true, true, $driveNodeListItems));
        $this->assertSame(0, $driveSearchService->rerankCallCount, 'default: no model call on the screen');
        Config::overrideSettingForTest(DriveSearchService::SETTING_RERANK_SCREEN_CONTENT_HITS, true);
        $driveSearchService->rankScreenContentHits('plan', true, true, $driveNodeListItems);
        $this->assertSame(1, $driveSearchService->rerankCallCount, 'switched on: the rerank of the agent');
    }

    public function testRequestsTakeIncludeBelowCut(): void
    {
        $driveSearchGetRequestDto = new DriveSearchGetRequestDto();
        $driveSearchGetRequestDto->query = 'auge';
        $driveSearchGetRequestDto->includeBelowCut = true;
        $this->assertTrue($driveSearchGetRequestDto->buildSearchRequest()->includeBelowCut);
        $driveCrossSpaceSearchGetRequestDto = new DriveCrossSpaceSearchGetRequestDto();
        $driveCrossSpaceSearchGetRequestDto->query = 'auge';
        $this->assertFalse($driveCrossSpaceSearchGetRequestDto->buildSearchRequest()->includeBelowCut, 'default: weak hits only counted');
    }

    public function testHighlightsAreWholeWordsInUtf16CodeUnits(): void
    {
        $ranges = DriveTextRanges::findWordRanges('😀 Augen-Bild über Auge.jpg', ['auge', 'uber']);
        $this->assertSame([[3, 5], [14, 4], [19, 4]], array_map(static fn (DriveTextRange $range): array => [$range->start, $range->length], array_values($ranges->getElements())));
        $this->assertSame(1, DriveTextRanges::findWordRanges('Lernkarten.pdf', ['karten'], true)->count(), 'a name matches inside words');
        $this->assertSame(0, DriveTextRanges::findWordRanges('Lernkarten.pdf', ['karten'])->count(), 'a passage matches word starts');
        $this->assertSame(0, DriveTextRanges::findWordRanges('', ['auge'])->count());
        $this->assertSame(2, DriveTextRanges::countUtf16CodeUnits('😀'));
    }

    public function testTheScopeSaysWhereTheSearchLooked(): void
    {
        $folderScope = DriveSearchScope::create(DriveSearchScope::KIND_FOLDER, 2, 40);
        $this->assertTrue($folderScope->includesSubfolders);
        $this->assertSame(40, $folderScope->folderNodeId);
        $spaceScope = DriveSearchScope::create(DriveSearchScope::KIND_SPACE, 2, 40);
        $this->assertNull($spaceScope->folderNodeId);
        $this->assertFalse($spaceScope->includesSubfolders);
    }

    /** @return int[] */
    protected function findFirstRange(?DriveTextRanges $driveTextRanges): array
    {
        $driveTextRange = array_values($driveTextRanges?->getElements() ?? [])[0] ?? null;
        return $driveTextRange !== null ? [$driveTextRange->start, $driveTextRange->length] : [];
    }

    /** @param int[] $itemIds */
    protected function buildItems(array $itemIds): DriveNodeListItems
    {
        $driveNodeListItems = new DriveNodeListItems();
        foreach ($itemIds as $itemId) {
            $driveNodeListItem = new DriveNodeListItem();
            $driveNodeListItem->id = $itemId;
            $driveNodeListItem->name = 'file-' . $itemId;
            $driveNodeListItem->passage = 'passage ' . $itemId;
            $driveNodeListItems->add($driveNodeListItem);
        }
        return $driveNodeListItems;
    }

    protected function getSearchService(): DriveSearchService
    {
        return new DriveSearchService();
    }
}
