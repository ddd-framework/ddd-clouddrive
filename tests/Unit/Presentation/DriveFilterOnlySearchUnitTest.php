<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Presentation;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItems;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchRequest;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Presentation\Api\Admin\CloudDrive\CloudDriveControllerTrait;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveCrossSpaceSearchGetRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveCrossSpaceSearchGetResponseDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveExternalSearchGetRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveNodesGetResponseDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveSearchGetRequestDto;
use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\Dtos\RestResponseDto;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * A search without words and with a filter (the screen sends no `query` then) is a valid request in every scope: one
 * space, a folder, all areas, a connected drive. Without words and without a filter it is refused with a sentence
 * for people, never a class name.
 */
class DriveFilterOnlySearchUnitTest extends TestCase
{
    public function testOneSpaceWithAFilterAndNoWords(): void
    {
        $requestDto = $this->hydrate(new DriveSearchGetRequestDto(), '/spaces/3/search?kinds=PDF', ['driveSpaceId' => 3]);
        $controller = $this->buildRecordingController();
        $controller->searchDriveNodes($requestDto);
        $this->assertSame('/spaces/3/search', $controller->forwardedPath);
        $this->assertSame('PDF', $controller->forwardedQuery['kinds'] ?? null);
    }

    public function testAFolderWithAFilterAndNoWords(): void
    {
        $requestDto = $this->hydrate(new DriveSearchGetRequestDto(), '/spaces/3/search?inFolderId=7&changedSince=2026-12-01', ['driveSpaceId' => 3]);
        $controller = $this->buildRecordingController();
        $controller->searchDriveNodes($requestDto);
        $this->assertSame(7, $controller->forwardedQuery['inFolderId'] ?? null);
        $this->assertSame('2026-12-01', $controller->forwardedQuery['changedSince'] ?? null);
    }

    public function testAllAreasWithAFilterAndNoWords(): void
    {
        $requestDto = $this->hydrate(new DriveCrossSpaceSearchGetRequestDto(), '/search?kinds=IMAGE');
        $controller = $this->buildRecordingController();
        $controller->searchDriveNodesAcrossSpaces($requestDto);
        $this->assertSame('/search', $controller->forwardedPath);
        $this->assertSame('IMAGE', $controller->forwardedQuery['kinds'] ?? null);
    }

    public function testAConnectedDriveWithAFilterAndNoWords(): void
    {
        $requestDto = $this->hydrate(new DriveExternalSearchGetRequestDto(), '/external/spaces/5/search?types=PDF', ['driveSpaceId' => 5]);
        $requestDto->requireWordsOrFilter();
        $this->assertSame('', $requestDto->buildSearchRequest()->query);
        $this->assertSame([DriveSearchRequest::KIND_PDF], $requestDto->buildSearchRequest()->kinds);
    }

    public function testNoWordsAndNoFilterIsRefusedWithASentenceInEveryScope(): void
    {
        $refusals = [];
        foreach ([
            fn () => $this->buildRecordingController()->searchDriveNodes($this->hydrate(new DriveSearchGetRequestDto(), '/spaces/3/search', ['driveSpaceId' => 3])),
            fn () => $this->hydrate(new DriveExternalSearchGetRequestDto(), '/external/spaces/5/search', ['driveSpaceId' => 5])->requireWordsOrFilter(),
        ] as $search) {
            try {
                $search();
                $this->fail('no words and no filter must be refused');
            } catch (BadRequestException $badRequestException) {
                $refusals[] = $badRequestException->getMessage();
            }
        }
        foreach ($refusals as $refusal) {
            $this->assertSame(DriveSearchRequest::WORDS_OR_FILTER_REQUIRED_MESSAGE, $refusal);
            $this->assertStringNotContainsString('Dto', $refusal);
        }
    }

    /** @param array<string, mixed> $pathParameters */
    protected function hydrate(RequestDto $requestDto, string $uri, array $pathParameters = []): RequestDto
    {
        $request = Request::create($uri);
        foreach ($pathParameters as $name => $value) {
            $request->attributes->set($name, $value);
        }
        $requestDto->setPropertiesFromRequest($request);
        return $requestDto;
    }

    protected function buildRecordingController(): object
    {
        return new class {
            use CloudDriveControllerTrait;

            public ?string $forwardedPath = null;

            /** @var array<string, mixed> the query the service would receive */
            public array $forwardedQuery = [];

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
                $this->forwardedPath = $path;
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
