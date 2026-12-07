<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Presentation;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItems;
use DDD\Presentation\Api\Admin\CloudDrive\CloudDriveControllerTrait;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveChildrenGetRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveCrossSpaceSearchGetRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveCrossSpaceSearchGetResponseDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveFoldersGetRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveFoldersGetResponseDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveNodesGetResponseDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveSearchGetRequestDto;
use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\Dtos\RestResponseDto;
use PHPUnit\Framework\TestCase;

/**
 * The search routes and the list routes (`children`, `familyCounts`, `folders`) always send `includeSystem` to the
 * service: the service shows system nodes (`work/`, `.agent/`) to a MANAGE caller when the parameter is absent, so a
 * missing flag must never reach it. Not given = false.
 */
class DriveSearchRoutesIncludeSystemUnitTest extends TestCase
{
    public function testTheCrossSpaceSearchSendsIncludeSystemFalseWhenNotGiven(): void
    {
        $controller = $this->buildRecordingController();
        $requestDto = new DriveCrossSpaceSearchGetRequestDto();
        $requestDto->query = 'work';
        $controller->searchDriveNodesAcrossSpaces($requestDto);
        $this->assertSame('/search', $controller->forwardedPath);
        $this->assertFalse($controller->forwardedQuery['includeSystem'] ?? null);
        $this->assertSame('work', $controller->forwardedQuery['query'] ?? null);
    }

    public function testTheCrossSpaceSearchSendsTheFlagTheCallerGave(): void
    {
        $controller = $this->buildRecordingController();
        $requestDto = new DriveCrossSpaceSearchGetRequestDto();
        $requestDto->query = 'work';
        $requestDto->includeSystem = true;
        $controller->searchDriveNodesAcrossSpaces($requestDto);
        $this->assertTrue($controller->forwardedQuery['includeSystem'] ?? null);
        $requestDto->includeSystem = false;
        $controller->searchDriveNodesAcrossSpaces($requestDto);
        $this->assertFalse($controller->forwardedQuery['includeSystem'] ?? null);
    }

    public function testThePerSpaceSearchSendsIncludeSystemFalseWhenNotGiven(): void
    {
        $controller = $this->buildRecordingController();
        $requestDto = new DriveSearchGetRequestDto();
        $requestDto->driveSpaceId = 3;
        $requestDto->query = 'work';
        $controller->searchDriveNodes($requestDto);
        $this->assertSame('/spaces/3/search', $controller->forwardedPath);
        $this->assertFalse($controller->forwardedQuery['includeSystem'] ?? null);
    }

    public function testTheChildrenListSendsIncludeSystemFalseWhenNotGivenAndTheFlagWhenGiven(): void
    {
        $controller = $this->buildRecordingController();
        $requestDto = new DriveChildrenGetRequestDto();
        $requestDto->driveSpaceId = 3;
        $controller->listDriveChildren($requestDto);
        $this->assertSame('/spaces/3/children', $controller->forwardedPath);
        $this->assertFalse($controller->forwardedQuery['includeSystem'] ?? null);
        $requestDto->includeSystem = true;
        $controller->listDriveChildren($requestDto);
        $this->assertTrue($controller->forwardedQuery['includeSystem'] ?? null);
    }

    public function testTheFamilyCountsSendIncludeSystemFalseWhenNotGivenAndTheFlagWhenGiven(): void
    {
        $controller = $this->buildRecordingController();
        $requestDto = new DriveChildrenGetRequestDto();
        $requestDto->driveSpaceId = 3;
        $controller->getDriveFamilyCounts($requestDto);
        $this->assertSame('/spaces/3/familyCounts', $controller->forwardedPath);
        $this->assertFalse($controller->forwardedQuery['includeSystem'] ?? null);
        $requestDto->includeSystem = true;
        $controller->getDriveFamilyCounts($requestDto);
        $this->assertTrue($controller->forwardedQuery['includeSystem'] ?? null);
    }

    public function testTheFolderTreeSendsIncludeSystemFalseWhenNotGivenAndTheFlagWhenGiven(): void
    {
        $controller = $this->buildRecordingController();
        $requestDto = new DriveFoldersGetRequestDto();
        $requestDto->driveSpaceId = 3;
        $controller->listDriveFolders($requestDto);
        $this->assertSame('/spaces/3/folders', $controller->forwardedPath);
        $this->assertFalse($controller->forwardedQuery['includeSystem'] ?? null);
        $requestDto->includeSystem = true;
        $controller->listDriveFolders($requestDto);
        $this->assertTrue($controller->forwardedQuery['includeSystem'] ?? null);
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
                if ($responseDto instanceof DriveCrossSpaceSearchGetResponseDto) {
                    $responseDto->items = new DriveNodeListItems();
                } elseif ($responseDto instanceof DriveNodesGetResponseDto || $responseDto instanceof DriveFoldersGetResponseDto) {
                    $responseDto->items = new DriveNodeListItems();
                }
                return $responseDto;
            }
        };
    }
}
