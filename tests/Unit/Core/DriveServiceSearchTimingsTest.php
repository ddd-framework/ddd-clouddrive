<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Core;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListPage;
use DDD\Domain\CloudDrive\Services\AI\AgentDriveServiceCallsService;
use DDD\Domain\CloudDrive\Services\AI\MountSearches\Grouped\CloudDriveAgentDriveGroupedMountSearchLoaderService;
use DDD\Domain\CloudDrive\Services\DriveSearchService;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceResponse;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveCrossSpaceSearchGetResponseDto;
use PHPUnit\Framework\TestCase;

/**
 * The drive service's own stages of a search (its `searchTimings` field, else its `Server-Timing` header) reach the
 * client's timings prefixed `service-`: the pages of a single-space and of a grouped cross-space search
 * (`DriveNodeListPage::$searchTimings`, the stores' timings of `findFiles`) and the screen's answer. A service that
 * answers no stages changes nothing.
 */
class DriveServiceSearchTimingsTest extends TestCase
{
    protected const string SERVICE_STAGES = 'understand;dur=3, run;dur=900, total;dur=1650, content-passages;dur=410, content-further;dur=220, content-sentences;dur=0';

    protected const string PREFIXED_SERVICE_STAGES = 'service-understand;dur=3, service-run;dur=900, service-total;dur=1650, service-content-passages;dur=410, service-content-further;dur=220, service-content-sentences;dur=0';

    public function testTheAnswersFieldWinsOverTheHeader(): void
    {
        $driveServiceResponse = new DriveServiceResponse(200, ['server-timing' => ['run;dur=1']], json_decode('{"searchTimings": "' . static::SERVICE_STAGES . '"}'));

        self::assertSame(static::SERVICE_STAGES, DriveSearchService::findServiceSearchTimingsOfAnswer($driveServiceResponse));
    }

    public function testTheHeaderServesAnAnswerWithoutTheField(): void
    {
        $driveServiceResponse = new DriveServiceResponse(200, ['server-timing' => [static::SERVICE_STAGES]], json_decode('{"items": {"elements": []}}'));

        self::assertSame(static::SERVICE_STAGES, DriveSearchService::findServiceSearchTimingsOfAnswer($driveServiceResponse));
    }

    public function testASingleSpaceSearchPageCarriesTheServiceStages(): void
    {
        $driveNodeListPage = AgentDriveServiceCallsService::readSearchPage(new DriveServiceResponse(200, ['server-timing' => [static::SERVICE_STAGES]], json_decode('{"items": {"elements": []}, "driveNodes": {"elements": []}}')));
        $driveNodeListPage->addSearchTiming('search', 1800);

        self::assertSame(static::PREFIXED_SERVICE_STAGES . ', search;dur=1800', $driveNodeListPage->searchTimings);
    }

    public function testAGroupedSearchNamesTheServiceStagesOnceWithTheFirstPlace(): void
    {
        if (!interface_exists('DDD\\Domain\\AI\\Services\\Drives\\AgentDriveGroupedMountSearchLoader')) {
            self::markTestSkipped('ddd-agents without the grouped mount search port (before 2.25.2)');
        }
        $answer = json_decode('{"items": {"elements": [{"id": 1, "driveSpaceId": 12, "name": "agb.pdf", "kind": "FILE"}]}, "searchTimings": "' . static::SERVICE_STAGES . '"}');

        $pagesBySpaceId = CloudDriveAgentDriveGroupedMountSearchLoaderService::splitCrossSpaceAnswerIntoPages(new DriveServiceResponse(200, [], $answer), [11, 12]);

        self::assertSame(static::PREFIXED_SERVICE_STAGES, $pagesBySpaceId[11]->searchTimings);
        self::assertNull($pagesBySpaceId[12]->searchTimings, 'one joint search: its stages are named once');
    }

    public function testTheScreensAnswerTakesTheHeaderWhenTheBodyLacksTheField(): void
    {
        /** @var DriveCrossSpaceSearchGetResponseDto $responseDto */
        $responseDto = DriveSearchControllerForTimings::hydrateDriveResponseDto(new DriveServiceResponse(200, ['server-timing' => [static::SERVICE_STAGES]], json_decode('{"items": {"elements": []}}')), DriveCrossSpaceSearchGetResponseDto::class);

        self::assertSame(static::SERVICE_STAGES, $responseDto->searchTimings);
        self::assertSame('service;dur=640, total;dur=640, service-run;dur=900', DriveSearchControllerForTimings::buildSearchTimings(['service' => 640], 'run;dur=900'));
    }

    public function testAnOlderServiceWithoutStagesChangesNothing(): void
    {
        $olderAnswer = json_decode('{"items": {"elements": [{"id": 1, "driveSpaceId": 11, "name": "agb.pdf", "kind": "FILE"}]}, "driveNodes": {"elements": []}}');

        self::assertNull(DriveSearchService::findServiceSearchTimingsOfAnswer(new DriveServiceResponse(200, [], $olderAnswer)));
        self::assertNull(AgentDriveServiceCallsService::readSearchPage(new DriveServiceResponse(200, [], $olderAnswer))->searchTimings);
        /** @var DriveCrossSpaceSearchGetResponseDto $responseDto */
        $responseDto = DriveSearchControllerForTimings::hydrateDriveResponseDto(new DriveServiceResponse(200, [], $olderAnswer), DriveCrossSpaceSearchGetResponseDto::class);
        self::assertNull($responseDto->searchTimings);
        $driveNodeListPage = new DriveNodeListPage();
        $driveNodeListPage->addServiceSearchTimings(null);
        $driveNodeListPage->addServiceSearchTimings(' ');
        self::assertNull($driveNodeListPage->searchTimings);
    }
}
