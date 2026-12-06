<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Integration\Core;

use DDD\Domain\CloudDrive\Services\DriveContentTokensService;
use DDD\Domain\CloudDrive\Services\DriveVersionsService;
use DDD\Domain\CloudDrive\Services\Files\CloudDriveFileSourceService;
use DDD\Domain\Common\Entities\Files\Sources\FileReference;
use DDD\Domain\Common\Entities\MediaItems\AIImageIptcTag;
use DDD\Domain\Common\Entities\MediaItems\AIImageKind;
use DDD\Domain\Common\Services\Files\FileSourcesService;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Services\DDDService;

/**
 * The picture facts end to end: the service measures a picture at its ingest, the node answer carries them, the file
 * source `drive` hands them to Core (width, height, AI mark), and Core's pixel cap refuses a picture with too many
 * pixels before its bytes are read.
 */
class PictureFactsIntegrationTest extends DriveCoreIntegrationTestCase
{
    /** @var string The host's content URL secret of this test (a picture's facts carry a thumbnail URL) */
    public const string CONTENT_TOKEN_SECRET = 'picture-facts-test-host-secret-0123456789';

    protected function setUp(): void
    {
        parent::setUp();
        static::getDriveContentTokensService()->setSecret(self::CONTENT_TOKEN_SECRET);
    }

    protected function tearDown(): void
    {
        static::getDriveContentTokensService()->setSecret(null);
        parent::tearDown();
    }

    public function testTheDriveSourceAnswersThePictureFactsTheServiceMeasured(): void
    {
        $driveSpace = $this->createSpace('pictures');
        $pngBytes = static::buildPng(40, 25, AIImageKind::GENERATED);
        $driveFileWriteResult = $this->asWriterOf($driveSpace, fn() => static::getDriveVersionsService()->writeFileContent($driveSpace, 'art/cover.png', $pngBytes, 'image/png'));
        $driveNode = $driveFileWriteResult->driveNode;
        $this->assertNotNull($driveNode);
        $this->assertSame([40, 25, AIImageKind::GENERATED], [$driveNode->imageWidth, $driveNode->imageHeight, $driveNode->aiImageKind], 'the node answer carries the facts');

        $fileSourcesService = new FileSourcesService();
        $fileSourcesService->setFileSources([new CloudDriveFileSourceService()]);
        $fileReference = new FileReference(CloudDriveFileSourceService::SOURCE_NAME, (string)$driveNode->id);
        $this->asWriterOf($driveSpace, function () use ($fileSourcesService, $fileReference, $pngBytes): void {
            $fileFacts = $fileSourcesService->requireFileFacts($fileReference);
            $this->assertSame([40, 25, AIImageKind::GENERATED], [$fileFacts->width, $fileFacts->height, $fileFacts->aiImageKind]);
            $this->assertSame($pngBytes, $fileSourcesService->readFileContent($fileReference, 1048576, 1000)->getContent(), '1000 pixels fit');
            try {
                $fileSourcesService->readFileContent($fileReference, 1048576, 999);
                $this->fail('A picture with more pixels than the cap is refused.');
            } catch (BadRequestException $badRequestException) {
                $this->assertStringContainsString('too many pixels', $badRequestException->getMessage());
            }
        });

        // a text file has no picture facts
        $textResult = $this->asWriterOf($driveSpace, fn() => static::getDriveVersionsService()->writeFileContent($driveSpace, 'art/notes.txt', static::uniqueContent('notes'), 'text/plain'));
        $this->assertSame([null, null, null], [$textResult->driveNode?->imageWidth, $textResult->driveNode?->imageHeight, $textResult->driveNode?->aiImageKind]);
    }

    public static function buildPng(int $width, int $height, ?string $aiImageKind): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, (int)imagecolorallocate($image, 200, 80, 40));
        ob_start();
        imagepng($image);
        $pngBytes = (string)ob_get_clean();
        return $aiImageKind === null ? $pngBytes : AIImageIptcTag::buildImageBytesWithTagIfCarryingNeitherC2paNorXmp($pngBytes, $aiImageKind);
    }

    public static function getDriveContentTokensService(): DriveContentTokensService
    {
        /** @var DriveContentTokensService $driveContentTokensService */
        $driveContentTokensService = DDDService::instance()->getService(DriveContentTokensService::class);
        return $driveContentTokensService;
    }

    public static function getDriveVersionsService(): DriveVersionsService
    {
        /** @var DriveVersionsService $driveVersionsService */
        $driveVersionsService = DDDService::instance()->getService(DriveVersionsService::class);
        return $driveVersionsService;
    }
}
