<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Core;

use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\Uploads\DriveUploadPartRanges;
use DDD\Domain\CloudDrive\Entities\Uploads\DriveUploadRequest;
use DDD\Domain\CloudDrive\Entities\Uploads\DriveUploadReservation;
use DDD\Domain\CloudDrive\Services\DriveBlobsService;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Services\DDDService;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The host side of uploads: F1 vs K9 by space kind, the F2 → K17 fallback, the split of bytes into parts and the
 * upload token sent as `X-Drive-Token`, never in a URL.
 */
class BlobsServiceTest extends DriveClientServicesTestCase
{
    protected function tearDown(): void
    {
        static::getDriveBlobsService()->reset();
        parent::tearDown();
    }

    public function testPartRangesCoverTheContentOnce(): void
    {
        $this->assertSame(['1:0+4', '2:4+4', '3:8+2'], $this->describePartRanges(DriveBlobsService::buildPartRanges(10, 4)));
        $this->assertSame(['1:0+0'], $this->describePartRanges(DriveBlobsService::buildPartRanges(0, 4)));
        $this->assertSame(['1:0+8'], $this->describePartRanges(DriveBlobsService::buildPartRanges(8, 8)));
    }

    public function testReserveUploadUsesF1ForADriveSpaceAndK9ForAnExternalOne(): void
    {
        $reservationJson = '{"reservation":{"driveBlobId":5,"sizeBytes":3,"uploadUrl":"/drive-content/uploads/content","uploadToken":"tok-5"}}';
        $this->queueJson($reservationJson, $reservationJson);
        $driveUploadRequest = new DriveUploadRequest();
        $driveUploadRequest->sizeBytes = 3;
        $driveUploadRequest->fileName = 'a.txt';
        $this->asSystem(fn() => static::getDriveBlobsService()->reserveUpload(static::buildSpace(4, DriveSpace::DEFAULT_SPACE_KIND), $driveUploadRequest));
        $driveUploadReservation = $this->asSystem(fn() => static::getDriveBlobsService()->reserveUpload(static::buildSpace(9, DriveSpace::EXTERNAL_SPACE_KIND), $driveUploadRequest));
        $this->assertSame('/api/drive/spaces/4/uploads', $this->findRequestPath(0));
        $this->assertSame(['sizeBytes' => 3, 'fileName' => 'a.txt'], $this->findRequestBody(0));
        $this->assertNotEmpty($this->requests[0]['headers']['x-drive-operation-key'] ?? null);
        $this->assertSame('/api/drive/system/spaces/9/blobs', $this->findRequestPath(1));
        $this->assertSame('tok-5', $driveUploadReservation->uploadToken);
    }

    public function testFindUploadPartsFallsBackToK17ForAnExternalBlob(): void
    {
        $this->responseQueue[] = new MockResponse('{"error":"system route","reasonCode":"EXTERNAL_SPACE_BLOB"}', ['http_code' => 400, 'response_headers' => ['Content-Type' => 'application/json']]);
        $this->queueJson('{"reservation":{"driveBlobId":7,"sizeBytes":3,"uploadToken":"tok-7"}}');
        $driveUploadReservation = $this->asSystem(fn() => static::getDriveBlobsService()->findUploadParts(7, [2]));
        $this->assertSame('/api/drive/uploads/7/parts', $this->findRequestPath(0));
        $this->assertSame('/api/drive/system/blobs/7/parts', $this->findRequestPath(1));
        $this->assertSame(['partNumbers' => [2]], $this->findRequestBody(1));
        $this->assertSame('tok-7', $driveUploadReservation->uploadToken);
    }

    public function testSendContentSplitsIntoTheMissingPartsWithTheTokenHeader(): void
    {
        $driveUploadReservation = new DriveUploadReservation();
        $driveUploadReservation->driveBlobId = 11;
        $driveUploadReservation->sizeBytes = 10;
        $driveUploadReservation->isMultipart = true;
        $driveUploadReservation->partSizeBytes = 4;
        $driveUploadReservation->partCount = 3;
        $driveUploadReservation->uploadedPartNumbers = [2];
        $driveUploadReservation->partUploadUrlPrefix = '/drive-content/uploads/parts';
        $driveUploadReservation->uploadToken = 'tok-11';
        $this->queueJson('{"etag":"e1"}', '{"etag":"e3"}');
        static::getDriveBlobsService()->sendContent($driveUploadReservation, 'abcdefghij');
        $this->assertCount(2, $this->requests);
        $this->assertSame('PUT', $this->requests[0]['method']);
        $this->assertSame('/drive-content/uploads/parts/1', $this->findRequestPath(0));
        $this->assertSame('abcd', $this->requests[0]['body']);
        $this->assertSame('/drive-content/uploads/parts/3', $this->findRequestPath(1));
        $this->assertSame('ij', $this->requests[1]['body']);
        $this->assertSame('tok-11', $this->requests[1]['headers']['x-drive-token'] ?? null);
        $this->assertSame(base64_encode(md5('ij', true)), $this->requests[1]['headers']['content-md5'] ?? null);
        $this->assertStringNotContainsString('tok-11', $this->requests[1]['url']);
    }

    public function testSendContentOfKnownContentSendsNothing(): void
    {
        $driveUploadReservation = new DriveUploadReservation();
        $driveUploadReservation->driveBlobId = 12;
        $driveUploadReservation->isContentKnown = true;
        static::getDriveBlobsService()->sendContent($driveUploadReservation, 'abc');
        $this->assertCount(0, $this->requests);
    }

    public function testSendingWithoutUploadTokenIsRefused(): void
    {
        $driveUploadReservation = new DriveUploadReservation();
        $driveUploadReservation->driveBlobId = 13;
        $this->expectException(BadRequestException::class);
        static::getDriveBlobsService()->sendUploadBytes($driveUploadReservation, 'abc');
    }

    public function testWriteUploadContentUsesTheReservationOfThisProcess(): void
    {
        $this->queueJson('{"reservation":{"driveBlobId":21,"sizeBytes":3,"uploadUrl":"/drive-content/uploads/content","uploadToken":"tok-21"}}', '{"etag":"e"}');
        $driveUploadRequest = new DriveUploadRequest();
        $driveUploadRequest->sizeBytes = 3;
        $this->asSystem(fn() => static::getDriveBlobsService()->reserveUpload(static::buildSpace(4, DriveSpace::DEFAULT_SPACE_KIND), $driveUploadRequest));
        static::getDriveBlobsService()->writeUploadContent(21, 'abc', 3);
        $this->assertCount(2, $this->requests);
        $this->assertSame('/drive-content/uploads/content', $this->findRequestPath(1));
        $this->assertSame('tok-21', $this->requests[1]['headers']['x-drive-token'] ?? null);
    }

    public function testDetectContentTypeOfBytesRefinesTextByExtension(): void
    {
        $this->assertSame('text/markdown', DriveBlobsService::detectContentTypeOfBytes("# Title\n", 'notes.md'));
        $this->assertSame('text/plain', DriveBlobsService::detectContentTypeOfBytes("plain\n", 'notes.bin'));
        $this->assertSame('application/octet-stream', DriveBlobsService::detectContentTypeOfBytes('', 'empty'));
        $this->assertTrue(DriveBlobsService::isContentTypeUnknown('application/octet-stream'));
        $this->assertFalse(DriveBlobsService::isContentTypeUnknown('text/markdown'));
    }

    public static function buildSpace(int $driveSpaceId, string $spaceKind): DriveSpace
    {
        $driveSpace = new DriveSpace();
        $driveSpace->id = $driveSpaceId;
        $driveSpace->spaceKind = $spaceKind;
        return $driveSpace;
    }

    public static function getDriveBlobsService(): DriveBlobsService
    {
        /** @var DriveBlobsService $driveBlobsService */
        $driveBlobsService = DDDService::instance()->getService(DriveBlobsService::class);
        return $driveBlobsService;
    }

    /** @return string[] `<partNumber>:<offset>+<length>` per part, in order */
    protected function describePartRanges(DriveUploadPartRanges $driveUploadPartRanges): array
    {
        $descriptions = [];
        foreach ($driveUploadPartRanges->getElements() as $driveUploadPartRange) {
            $descriptions[] = $driveUploadPartRange->partNumber . ':' . $driveUploadPartRange->offset . '+' . $driveUploadPartRange->length;
        }
        return $descriptions;
    }
}
