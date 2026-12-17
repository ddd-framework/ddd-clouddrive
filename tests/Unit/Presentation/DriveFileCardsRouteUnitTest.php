<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Presentation;

use DDD\Domain\CloudDrive\Entities\Content\DriveFileCard;
use DDD\Domain\CloudDrive\Entities\Content\DriveFileCards;
use DDD\Domain\CloudDrive\Services\Content\DriveHostUrlsService;
use DDD\Presentation\Api\Admin\CloudDrive\CloudDriveControllerTrait;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveFileCardsRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveFileCardsResponseDto;
use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\Dtos\RestResponseDto;
use PHPUnit\Framework\TestCase;

/**
 * `POST /cards` answers both kinds of references of a `DriveFiles` card: `drive/<id>` through the drive service,
 * `external/<id>` of a connected drive through the host's own read, with the card's agent space. Before, every
 * reference went to the drive service, which knows `drive/<id>` only: a card of connected-drive files stayed empty.
 */
class DriveFileCardsRouteUnitTest extends TestCase
{
    public function testDriveAndConnectedDriveReferencesAreAnsweredInTheOrderAsked(): void
    {
        $controller = $this->buildRecordingController();
        $requestDto = new DriveFileCardsRequestDto();
        $requestDto->references = ['external/29', 'drive/812', ' external/343 ', '', 'drive/404'];
        $requestDto->agentSpaceId = 2;

        $responseDto = $controller->findDriveFileCards($requestDto);

        self::assertSame(['drive/812', 'drive/404'], $controller->forwardedBody['references'] ?? null, 'only our drive\'s references reach the drive service');
        self::assertArrayNotHasKey('agentSpaceId', $controller->forwardedBody, 'the agent space stays with the host');
        self::assertSame(['external/29', 'external/343'], $controller->externalReferencesAsked);
        self::assertSame(2, $controller->agentSpaceIdAsked, 'the card\'s agent space reaches the connected drive\'s read');
        self::assertSame(['external/29', 'drive/812', 'external/343'], array_map(static fn (DriveFileCard $driveFileCard): string => $driveFileCard->reference, array_values($responseDto->cards->getElements())), 'drive/404 was not answered: left out');
    }

    public function testACardOfConnectedFilesOnlyNeverCallsTheDriveService(): void
    {
        $controller = $this->buildRecordingController();
        $requestDto = new DriveFileCardsRequestDto();
        $requestDto->references = ['external/29'];

        $responseDto = $controller->findDriveFileCards($requestDto);

        self::assertNull($controller->forwardedBody);
        self::assertNull($controller->agentSpaceIdAsked, 'no agent space: the viewer\'s reach across its spaces');
        self::assertCount(1, $responseDto->cards->getElements());
    }

    protected function buildRecordingController(): object
    {
        return new class {
            use CloudDriveControllerTrait;

            /** @var array<string, mixed>|null the body the drive service would receive */
            public ?array $forwardedBody = null;

            /** @var string[] */
            public array $externalReferencesAsked = [];

            public ?int $agentSpaceIdAsked = null;

            protected function prepareCloudDriveAction(): void
            {
            }

            protected function getDriveHostUrlsService(): DriveHostUrlsService
            {
                return new class extends DriveHostUrlsService {
                    public function applyToFileCards(?DriveFileCards $driveFileCards): void
                    {
                    }
                };
            }

            protected function findExternalDriveFileCards(array $externalReferences, ?int $agentSpaceId): DriveFileCards
            {
                $this->externalReferencesAsked = $externalReferences;
                $this->agentSpaceIdAsked = $agentSpaceId;
                $driveFileCards = new DriveFileCards();
                foreach ($externalReferences as $externalReference) {
                    $driveFileCard = new DriveFileCard();
                    $driveFileCard->reference = $externalReference;
                    $driveFileCard->providerName = 'Google Drive';
                    $driveFileCards->add($driveFileCard);
                }
                return $driveFileCards;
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
                $this->forwardedBody = $requestDto !== null ? static::buildDriveServiceRequestParts($requestDto, $excludedParameterNames)->body : [];
                $responseDto = new DriveFileCardsResponseDto();
                $responseDto->cards = new DriveFileCards();
                $driveFileCard = new DriveFileCard();
                $driveFileCard->reference = 'drive/812';
                $responseDto->cards->add($driveFileCard);
                return $responseDto;
            }
        };
    }
}
