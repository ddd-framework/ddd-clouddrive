<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Presentation;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItems;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchRequest;
use DDD\Domain\CloudDrive\Services\Search\DriveSearchQueryTranslationService;
use DDD\Presentation\Api\Admin\CloudDrive\CloudDriveControllerTrait;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveCrossSpaceSearchGetRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveCrossSpaceSearchGetResponseDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveNodesGetResponseDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveSearchGetRequestDto;
use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\Dtos\RestResponseDto;
use DDD\Tests\CloudDrive\Unit\Core\QueryTranslation\RecordingDriveSearchQueryTranslationService;
use PHPUnit\Framework\TestCase;

/**
 * The screen's searches ask the model only for a query the typing rested on: the first request of a new query starts
 * no model call (pending, with the rest time), only a request with `translateQuery=true` does; a known translation
 * applies without the flag; a query below `minQueryLetters` is never translated; the agent's path translates at once.
 */
class DriveSearchQueryTranslationRestedTypingUnitTest extends TestCase
{
    protected RecordingDriveSearchQueryTranslationService $driveSearchQueryTranslationService;

    protected function setUp(): void
    {
        $this->driveSearchQueryTranslationService = new RecordingDriveSearchQueryTranslationService();
        $this->driveSearchQueryTranslationService->settings = ['model' => 'cheap-text-model', 'restMilliseconds' => 900];
        $this->driveSearchQueryTranslationService->modelTerms = ['eye', 'eyes'];
    }

    public function testTheFirstRequestOfANewQueryStartsNoModelCallAndAnswersPendingWithTheRestTime(): void
    {
        $controller = $this->buildRecordingController();
        $responseDto = $controller->searchDriveNodesAcrossSpaces($this->buildCrossSpaceRequestDto('auge', null));
        $this->assertTrue($responseDto->queryTranslationPending, 'the screen must ask again');
        $this->assertSame(900, $responseDto->queryTranslationRestMilliseconds);
        $this->assertSame([], $this->driveSearchQueryTranslationService->callbacksAfterResponse, 'nothing deferred');
        $this->driveSearchQueryTranslationService->terminate();
        $this->assertSame(0, $this->driveSearchQueryTranslationService->modelCallCount);
        $cacheKey = $this->driveSearchQueryTranslationService->findCacheKeyOfQuery('auge');
        $this->assertArrayNotHasKey($cacheKey . DriveSearchQueryTranslationService::IN_FLIGHT_KEY_SUFFIX, $this->driveSearchQueryTranslationService->cachedValuesByKey, 'not marked in flight');
        $this->assertArrayNotHasKey($cacheKey, $this->driveSearchQueryTranslationService->cachedValuesByKey, 'nothing cached');
    }

    public function testTheFlaggedRequestStartsTheModelCallAfterTheResponseAndIsNeverSentToTheService(): void
    {
        $controller = $this->buildRecordingController();
        $requestDto = new DriveSearchGetRequestDto();
        $requestDto->driveSpaceId = 3;
        $requestDto->query = 'auge';
        $requestDto->inContent = true;
        $requestDto->translateQuery = true;
        $responseDto = $controller->searchDriveNodes($requestDto);
        $this->assertTrue($responseDto->queryTranslationPending, 'still owed: the translated hits come with the next search');
        $this->assertNull($responseDto->queryTranslationRestMilliseconds);
        $this->assertArrayNotHasKey('translateQuery', $controller->forwardedQuery, 'read by the host only');
        $this->assertCount(1, $this->driveSearchQueryTranslationService->callbacksAfterResponse);
        $this->assertSame(0, $this->driveSearchQueryTranslationService->modelCallCount, 'the search never waits for the model');
        $this->driveSearchQueryTranslationService->terminate();
        $this->assertSame(1, $this->driveSearchQueryTranslationService->modelCallCount);
        $this->assertSame('auge', $this->driveSearchQueryTranslationService->lastModelQuery);
    }

    public function testAKnownTranslationAppliesWithoutTheFlag(): void
    {
        $this->driveSearchQueryTranslationService->cachedValuesByKey[$this->driveSearchQueryTranslationService->findCacheKeyOfQuery('auge')] = ['eye', 'eyes'];
        $controller = $this->buildRecordingController();
        $responseDto = $controller->searchDriveNodesAcrossSpaces($this->buildCrossSpaceRequestDto('auge', null));
        $this->assertFalse($responseDto->queryTranslationPending);
        $this->assertNull($responseDto->queryTranslationRestMilliseconds);
        $this->assertSame('eye|eyes', $controller->forwardedQuery['translatedTerms'] ?? null);
        $this->assertSame(0, $this->driveSearchQueryTranslationService->modelCallCount);
    }

    public function testAQueryBelowTheMinimumLettersIsNeverTranslatedNotEvenWithTheFlag(): void
    {
        $controller = $this->buildRecordingController();
        foreach (['au', 'a-b', 'x 1'] as $shortQuery) {
            $responseDto = $controller->searchDriveNodesAcrossSpaces($this->buildCrossSpaceRequestDto($shortQuery, true));
            $this->assertFalse($responseDto->queryTranslationPending, $shortQuery);
            $this->assertNull($responseDto->queryTranslationRestMilliseconds, $shortQuery);
        }
        $this->driveSearchQueryTranslationService->terminate();
        $this->assertSame(0, $this->driveSearchQueryTranslationService->modelCallCount);
        $this->assertSame(2, DriveSearchQueryTranslationService::countLetters('a-b 12'), 'digits and signs are not letters');

        $this->driveSearchQueryTranslationService->settings['minQueryLetters'] = 2;
        $this->assertTrue($this->driveSearchQueryTranslationService->translateTypedQuery('au', false)->isPending, 'the minimum is a setting');
    }

    public function testTheAgentPathTranslatesAtOnceWithoutAFlag(): void
    {
        $driveSearchRequest = new DriveSearchRequest();
        $driveSearchRequest->query = 'auge';
        $driveSearchRequest->inContent = true;
        $this->assertNull($this->driveSearchQueryTranslationService->applyToRequest($driveSearchRequest));
        $this->assertSame(['eye', 'eyes'], $driveSearchRequest->translatedTerms);
        $this->assertSame(1, $this->driveSearchQueryTranslationService->modelCallCount);
        $this->assertFalse($this->driveSearchQueryTranslationService->translateQuery('zahn')->isAwaitingRestedQuery, 'translateQuery() keeps starting the call');
    }

    protected function buildCrossSpaceRequestDto(string $query, ?bool $translateQuery): DriveCrossSpaceSearchGetRequestDto
    {
        $requestDto = new DriveCrossSpaceSearchGetRequestDto();
        $requestDto->query = $query;
        $requestDto->inContent = true;
        $requestDto->translateQuery = $translateQuery;
        return $requestDto;
    }

    protected function buildRecordingController(): object
    {
        $driveSearchQueryTranslationService = $this->driveSearchQueryTranslationService;
        return new class ($driveSearchQueryTranslationService) {
            use CloudDriveControllerTrait;

            /** @var array<string, mixed> the query the service would receive */
            public array $forwardedQuery = [];

            public function __construct(protected DriveSearchQueryTranslationService $recordingDriveSearchQueryTranslationService)
            {
            }

            protected function getDriveSearchQueryTranslationService(): DriveSearchQueryTranslationService
            {
                return $this->recordingDriveSearchQueryTranslationService;
            }

            protected function prepareCloudDriveAction(): void
            {
            }

            protected function applyHostStepsToListItems(?iterable $driveNodeListItems): void
            {
            }

            protected function forwardToDriveService(
                string $method,
                string $path,
                ?RequestDto $requestDto,
                string $responseDtoClass,
                bool $isMutating = false,
                array $excludedParameterNames = [],
                array $extraQuery = []
            ): RestResponseDto {
                $driveServiceRequestParts = $requestDto !== null ? static::buildDriveServiceRequestParts($requestDto, $excludedParameterNames) : null;
                $this->forwardedQuery = $extraQuery + ($driveServiceRequestParts?->query ?? []);
                $responseDto = new $responseDtoClass();
                if ($responseDto instanceof DriveCrossSpaceSearchGetResponseDto || $responseDto instanceof DriveNodesGetResponseDto) {
                    $responseDto->items = new DriveNodeListItems();
                }
                return $responseDto;
            }
        };
    }
}
