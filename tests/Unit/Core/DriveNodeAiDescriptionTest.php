<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Core;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeAiDescription;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceResponse;
use DDD\Presentation\Api\Admin\CloudDrive\CloudDriveControllerTrait;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveNodeGetResponseDto;
use stdClass;

/**
 * The node answer (C7) carries the picture's AI description of drive service 3.17.0 (`aiDescription`): the admin route
 * forwards it as it came, the details read it; an answer without it (a file without caption, an older service) has none.
 */
class DriveNodeAiDescriptionTest extends DriveClientServicesTestCase
{
    protected const string NODE_ANSWER = '{"driveNode":{"id":7,"driveSpaceId":2,"name":"IMG_0042.png","nodeType":"FILE"},"path":"/IMG_0042.png",'
        . '"aiDescription":{"text":"A red bicycle leans against a garden fence.","generatedAt":"2026-12-14 09:30:00","model":"TEST.VISION_MODEL","isAiGenerated":true,"languageCode":"en"}}';

    public function testTheNodeAnswerCarriesTheAiDescription(): void
    {
        $responseDto = $this->hydrateNodeAnswer(static::NODE_ANSWER);
        $this->assertInstanceOf(DriveNodeAiDescription::class, $responseDto->aiDescription);
        $this->assertSame('A red bicycle leans against a garden fence.', $responseDto->aiDescription->text);
        $this->assertSame('TEST.VISION_MODEL', $responseDto->aiDescription->model);
        $this->assertSame('en', $responseDto->aiDescription->languageCode);
        $this->assertTrue($responseDto->aiDescription->isAiGenerated);
        $this->assertSame('2026-12-14 09:30:00', $responseDto->aiDescription->generatedAt?->format('Y-m-d H:i:s'));

        $driveServiceResponse = new DriveServiceResponse(200, [], static::decode(static::NODE_ANSWER));
        $driveNodeAiDescription = $driveServiceResponse->hydrate('aiDescription', DriveNodeAiDescription::class);
        $this->assertInstanceOf(DriveNodeAiDescription::class, $driveNodeAiDescription);
        $this->assertSame('A red bicycle leans against a garden fence.', $driveNodeAiDescription->text);
    }

    public function testAnAnswerWithoutItHasNone(): void
    {
        $withoutDescription = '{"driveNode":{"id":8,"driveSpaceId":2,"name":"notes.txt","nodeType":"FILE"},"path":"/notes.txt"}';
        $this->assertNull($this->hydrateNodeAnswer($withoutDescription)->aiDescription);
        $withNull = '{"driveNode":{"id":8,"driveSpaceId":2,"name":"notes.txt","nodeType":"FILE"},"path":"/notes.txt","aiDescription":null}';
        $this->assertNull($this->hydrateNodeAnswer($withNull)->aiDescription);
        $this->assertNull((new DriveServiceResponse(200, [], static::decode($withoutDescription)))->hydrate('aiDescription', DriveNodeAiDescription::class));
    }

    protected function hydrateNodeAnswer(string $answer): DriveNodeGetResponseDto
    {
        $controllerClass = get_class(new class () {
            use CloudDriveControllerTrait;
        });
        /** @var DriveNodeGetResponseDto $responseDto */
        $responseDto = $controllerClass::hydrateDriveResponseDto(new DriveServiceResponse(200, [], static::decode($answer)), DriveNodeGetResponseDto::class);
        return $responseDto;
    }

    protected static function decode(string $answer): stdClass
    {
        $data = json_decode($answer, false);
        return $data instanceof stdClass ? $data : new stdClass();
    }
}
