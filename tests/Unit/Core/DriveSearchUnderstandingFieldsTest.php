<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Core;

use DDD\Domain\Base\Entities\StaticRegistry;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItem;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchFacets;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchFacetValue;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchPassage;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchPlaceCount;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchRecognizedFilter;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchRequest;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchScope;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchUnreadableFiles;
use DDD\Domain\CloudDrive\Services\DriveActorNamesService;
use DDD\Domain\CloudDrive\Services\DriveNodesService;
use DDD\Domain\CloudDrive\Services\DriveSearchService;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveCrossSpaceSearchGetRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveSearchGetRequestDto;

/**
 * The search fields of release 2 of the file search: place counts, facets with fixed periods, recognised filters with
 * their decline keys, spelling (`didYouMean`, `correctedQuery`), the hit's folder names, further matches and meaning
 * range, the unreadable files split; the request parameters are parsed and forwarded.
 */
class DriveSearchUnderstandingFieldsTest extends DriveClientServicesTestCase
{
    /** @var string[] */
    public const array PACKAGE_SERVICES = [DriveActorNamesService::class, DriveNodesService::class, DriveSearchService::class];

    protected const string ANSWER = '{"items":{"elements":['
        . '{"id":1,"driveSpaceId":2,"name":"Rechnung.pdf","rankClass":"ALL_WORDS","matchedBy":"WORDS","passage":"Die Rechnung ist bezahlt.","folderNames":["Team","Belege"],'
        . '"furtherMatches":{"elements":[{"passage":"Rechnung Nummer 7","page":3,"pageKind":"PAGE","highlights":{"elements":[{"start":0,"length":8}]}}]}},'
        . '{"id":2,"driveSpaceId":2,"name":"notes.md","rankClass":"MEANING","matchedBy":"MEANING","passage":"Erstens. Die Wärmepumpe läuft.","meaningMatchText":"Die Wärmepumpe läuft.","meaningMatchRange":{"start":9,"length":21}}'
        . ']},"isContentSearchAvailable":true,"didYouMean":"rechnung","correctedQuery":"rechnung","originalQueryHadNoHits":true,'
        . '"recognizedFilters":{"elements":[{"filterName":"kinds","value":"PDF","queryText":"pdf","recognizedAs":"TYPE_WORD"},{"filterName":"changed","value":"2026-11-30..2026-12-06","queryText":"letzte Woche","recognizedAs":"TIME_WORD"}]},'
        . '"facets":{"families":{"elements":[{"value":"PDF","count":4}]},"recentPeriods":{"elements":[{"value":"TODAY","count":1},{"value":"THIS_YEAR","count":4}]}},'
        . '"placeCounts":{"elements":[{"kind":"FOLDER","driveSpaceId":2,"folderNodeId":9,"count":3},{"kind":"SPACE","driveSpaceId":2,"count":5},{"kind":"ALL_SPACES","count":200,"isAtLeast":true}]},'
        . '"unreadableFileCount":5,"unreadableFiles":{"totalCount":5,"scannedPdfCount":2,"pictureWithoutDescriptionCount":3}}';

    protected function setUp(): void
    {
        parent::setUp();
        foreach (static::PACKAGE_SERVICES as $serviceClass) {
            StaticRegistry::$frameworkToAppClassNames[$serviceClass] = $serviceClass;
        }
    }

    protected function tearDown(): void
    {
        foreach (static::PACKAGE_SERVICES as $serviceClass) {
            unset(StaticRegistry::$frameworkToAppClassNames[$serviceClass]);
        }
        parent::tearDown();
    }

    public function testTheAnswerFieldsAreRead(): void
    {
        $this->queueJson(static::ANSWER);
        $driveSearchRequest = new DriveSearchRequest();
        $driveSearchRequest->query = 'rechnug pdf letzte woche';
        $driveSearchRequest->inContent = true;
        $driveSearchRequest->recognizeFilters = true;
        $driveSearchRequest->declinedRecognizedFilters = ['kinds:IMAGE'];
        $driveSearchRequest->autoCorrect = true;
        $driveSearchRequest->placeCounts = true;
        $driveSearchRequest->facets = true;
        $driveSearchRequest->timeZone = 'Europe/Berlin';
        $driveSearchResult = (new DriveSearchService())->searchReadableSpaces($driveSearchRequest);

        $this->assertSame('rechnung', $driveSearchResult->correctedQuery);
        $this->assertSame('rechnung', $driveSearchResult->didYouMean);
        $this->assertTrue($driveSearchResult->originalQueryHadNoHits);
        $recognizedFilters = array_values($driveSearchResult->recognizedFilters?->getElements() ?? []);
        $this->assertSame(['kinds:PDF', 'changed:2026-11-30..2026-12-06'], array_map(static fn (DriveSearchRecognizedFilter $filter): string => $filter->buildDeclineKey(), $recognizedFilters));
        $this->assertSame(DriveSearchRecognizedFilter::RECOGNIZED_AS_TIME_WORD, $recognizedFilters[1]->recognizedAs);
        $this->assertSame([['PDF', 4]], array_map(static fn (DriveSearchFacetValue $value): array => [$value->value, $value->count], array_values($driveSearchResult->facets?->families?->getElements() ?? [])));
        $this->assertSame(1, $driveSearchResult->facets?->recentPeriods?->getElements()[0]->count ?? null);
        $this->assertSame(3, $driveSearchResult->placeCounts?->findPlaceCountOfKind(DriveSearchScope::KIND_FOLDER)?->count);
        $this->assertTrue($driveSearchResult->placeCounts?->findPlaceCountOfKind(DriveSearchScope::KIND_ALL_SPACES)?->isAtLeast);
        $this->assertSame([5, 2, 3], [$driveSearchResult->unreadableFiles?->totalCount, $driveSearchResult->unreadableFiles?->scannedPdfCount, $driveSearchResult->unreadableFiles?->pictureWithoutDescriptionCount]);
        $items = array_values($driveSearchResult->items->getElements());
        $this->assertSame(['Team', 'Belege'], $items[0]->folderNames);
        $furtherMatches = array_values($items[0]->furtherMatches?->getElements() ?? []);
        $this->assertInstanceOf(DriveSearchPassage::class, $furtherMatches[0] ?? null);
        $this->assertSame(3, $furtherMatches[0]->page);
        $this->assertSame([9, 21], [$items[1]->meaningMatchRange?->start, $items[1]->meaningMatchRange?->length]);
        $this->assertSame([], (new DriveNodeListItem())->folderNames, 'empty outside a search');

        parse_str((string)parse_url($this->requests[0]['url'], PHP_URL_QUERY), $query);
        $this->assertSame(['true', 'kinds:IMAGE', 'true', 'true', 'Europe/Berlin', 'true'], [$query['recognizeFilters'] ?? null, $query['declinedRecognizedFilters'] ?? null, $query['autoCorrect'] ?? null, $query['placeCounts'] ?? null, $query['timeZone'] ?? null, $query['facets'] ?? null]);
        $this->assertArrayNotHasKey('literalQuery', $query, 'not sent unless asked');
    }

    public function testAnOlderServiceLeavesTheFieldsEmpty(): void
    {
        $this->queueJson('{"items":{"elements":[{"id":1,"driveSpaceId":2,"name":"a.pdf"}]}}');
        $driveSearchRequest = new DriveSearchRequest();
        $driveSearchRequest->query = 'a';
        $driveSearchResult = (new DriveSearchService())->searchReadableSpaces($driveSearchRequest);
        $this->assertNull($driveSearchResult->placeCounts);
        $this->assertNull($driveSearchResult->unreadableFiles);
        $this->assertNull($driveSearchResult->correctedQuery);
        $this->assertFalse($driveSearchResult->originalQueryHadNoHits);
        $this->assertSame([], array_values($driveSearchResult->items->getElements())[0]->folderNames);
    }

    public function testTheRequestDtosParseTheNewParameters(): void
    {
        $driveSearchGetRequestDto = new DriveSearchGetRequestDto();
        $driveSearchGetRequestDto->query = 'pdf gestern';
        $driveSearchGetRequestDto->recognizeFilters = true;
        $driveSearchGetRequestDto->declinedRecognizedFilters = 'kinds:PDF, nonsense ,changed:2026-12-12..2026-12-12,kinds:PDF';
        $driveSearchGetRequestDto->literalQuery = true;
        $driveSearchGetRequestDto->unreadable = 'scanned_pdf';
        $driveSearchRequest = $driveSearchGetRequestDto->buildSearchRequest();
        $this->assertTrue($driveSearchRequest->recognizeFilters);
        $this->assertSame(['kinds:PDF', 'changed:2026-12-12..2026-12-12'], $driveSearchRequest->declinedRecognizedFilters);
        $this->assertTrue($driveSearchRequest->literalQuery);
        $this->assertFalse($driveSearchRequest->autoCorrect);
        $this->assertSame([DriveSearchUnreadableFiles::KIND_SCANNED_PDF], $driveSearchRequest->unreadable);
        $this->assertTrue($driveSearchRequest->hasFilters(), 'the unreadable list is a filter: words are optional');

        $driveCrossSpaceSearchGetRequestDto = new DriveCrossSpaceSearchGetRequestDto();
        $driveCrossSpaceSearchGetRequestDto->query = 'a';
        $driveCrossSpaceSearchGetRequestDto->timeZone = 'Mars/Olympus';
        $this->expectException(BadRequestException::class);
        $driveCrossSpaceSearchGetRequestDto->buildSearchRequest();
    }

    public function testTheValueObjectsKeepTheirRules(): void
    {
        $this->assertSame(['TODAY', 'LAST_7_DAYS', 'LAST_30_DAYS', 'THIS_YEAR'], DriveSearchFacets::RECENT_PERIODS);
        $placeCount = DriveSearchPlaceCount::create(DriveSearchScope::KIND_SPACE, 2, 9, -3, true);
        $this->assertSame([0, null], [$placeCount->count, $placeCount->folderNodeId]);
        $this->assertFalse(DriveSearchPlaceCount::create(DriveSearchScope::KIND_CONNECTED_DRIVE, 4, null, null, true)->isAtLeast, 'an unknown count is never "at least"');
        $this->assertSame(5, DriveSearchUnreadableFiles::create(2, 3)->totalCount);
        $this->assertSame([DriveSearchUnreadableFiles::KIND_PICTURE_WITHOUT_DESCRIPTION, DriveSearchUnreadableFiles::KIND_SCANNED_PDF], DriveSearchUnreadableFiles::parseKinds('picture_without_description,SCANNED_PDF,'));
        $this->expectException(BadRequestException::class);
        DriveSearchUnreadableFiles::parseKinds('BLURRY');
    }
}
