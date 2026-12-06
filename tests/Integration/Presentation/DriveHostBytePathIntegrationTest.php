<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Integration\Presentation;

use DDD\Domain\CloudDrive\Entities\Content\DriveContentGrant;
use DDD\Domain\CloudDrive\Entities\Content\DriveContentToken;
use DDD\Domain\CloudDrive\Entities\Contexts\DriveCallContext;
use DDD\Domain\CloudDrive\Entities\Contexts\DriveScopeGrant;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceBadRequestException;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceForbiddenException;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceNotFoundException;
use DDD\Domain\CloudDrive\Services\Content\DriveHostUrlsService;
use DDD\Domain\CloudDrive\Services\DriveContentStreamsService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveContentGetRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveFileCardsRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveNodeGetRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveRenditionGetRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveUploadCompleteRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveUploadContentPutRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveUploadPartPutRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveUploadPartsRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveUploadReserveRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveVersionRestoreRequestDto;
use DDD\Tests\CloudDrive\Integration\Presentation\Support\PresentationDriveTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bytes pass the host: an upload reserved through the host (no upload token, no service byte route
 * in the answer), its body streamed by the host to F3 / F4, completed; the host's content URL served in mode `stream`
 * (Range → 206, If-None-Match → 304) and `x-accel` (only the header; a context without READ gets none).
 */
class DriveHostBytePathIntegrationTest extends PresentationDriveTestCase
{
    public const string CONTENT = 'Hello drive, these are the bytes of a small text file.';

    /** The context a fetch builds for the token's account (here the test's grants: there is no account table) */
    public ?DriveCallContext $fetchContext = null;

    protected DriveContentStreamsService $driveContentStreamsService;

    protected function setUp(): void
    {
        parent::setUp();
        $testCase = $this;
        $this->driveContentStreamsService = new class ($testCase) extends DriveContentStreamsService {
            public function __construct(protected DriveHostBytePathIntegrationTest $testCase)
            {
            }

            protected function buildCallContextOfToken(DriveContentToken $driveContentToken): DriveCallContext
            {
                $driveCallContext = clone $this->testCase->fetchContext;
                $driveCallContext->audience = $driveContentToken->audience !== '' ? $driveContentToken->audience : DriveCallContext::AUDIENCE_INTERNAL;
                return $driveCallContext;
            }
        };
    }

    public function testASingleUploadPassesTheHostAndItsContentIsStreamedWithRangesAndValidators(): void
    {
        [$driveSpaceId, $scopeKey] = $this->createSpace();
        $this->fetchContext = $this->buildContext($scopeKey, [DriveScopeGrant::RIGHT_READ]);
        $this->asOwner($scopeKey, function () use ($driveSpaceId): void {
            $driveNodeId = $this->uploadFile($driveSpaceId, 'notes.txt', self::CONTENT);
            $contentRequestDto = new DriveContentGetRequestDto();
            $contentRequestDto->driveNodeId = $driveNodeId;
            $contentRequestDto->purpose = DriveContentGrant::PURPOSE_DOWNLOAD;
            $grant = $this->controller->getDriveNodeContent($contentRequestDto)->grant;
            $this->assertStringStartsWith('/api/public/drive/content/', $grant->url);
            $contentToken = substr($grant->url, strrpos($grant->url, '/') + 1);

            $this->driveContentStreamsService->setContentSettings(['deliveryMode' => DriveContentStreamsService::DELIVERY_MODE_STREAM]);
            [$response, $body] = $this->fetch($contentToken);
            $this->assertSame(200, $response->getStatusCode());
            $this->assertSame(self::CONTENT, $body);
            $this->assertSame('no-referrer', $response->headers->get('Referrer-Policy'));
            $this->assertStringContainsString('private', (string)$response->headers->get('Cache-Control'));
            $this->assertStringContainsString('attachment', (string)$response->headers->get('Content-Disposition'));
            $etag = (string)$response->headers->get('ETag');
            $this->assertNotSame('', $etag);

            [$rangeResponse, $rangeBody] = $this->fetch($contentToken, ['Range' => 'bytes=0-4']);
            $this->assertSame(206, $rangeResponse->getStatusCode());
            $this->assertSame('Hello', $rangeBody);
            $this->assertSame('bytes 0-4/' . strlen(self::CONTENT), $rangeResponse->headers->get('Content-Range'));

            [$notModifiedResponse, $notModifiedBody] = $this->fetch($contentToken, ['If-None-Match' => $etag]);
            $this->assertSame(304, $notModifiedResponse->getStatusCode());
            $this->assertSame('', $notModifiedBody);

            // thumbnails and cards carry host URLs only
            $cardsRequestDto = new DriveFileCardsRequestDto();
            $cardsRequestDto->references = ['drive/' . $driveNodeId];
            $card = $this->controller->findDriveFileCards($cardsRequestDto)->cards->first();
            $this->assertStringStartsWith('/api/public/drive/content/', (string)$card->downloadUrl);
            $this->assertStringStartsWith('/api/public/drive/content/', (string)$card->inlineUrl);

            // a text file has no PDF rendition: the service's 400 comes back
            $renditionRequestDto = new DriveRenditionGetRequestDto();
            $renditionRequestDto->driveNodeId = $driveNodeId;
            $this->expectException(DriveServiceBadRequestException::class);
            $this->controller->getDriveNodeRendition($renditionRequestDto);
        });
    }

    public function testModeXAccelAnswersOnlyTheInternalRedirectAndARefusedContextGetsNone(): void
    {
        [$driveSpaceId, $scopeKey] = $this->createSpace();
        $this->asOwner($scopeKey, function () use ($driveSpaceId, $scopeKey): void {
            $driveNodeId = $this->uploadFile($driveSpaceId, 'accel.txt', self::CONTENT);
            /** @var DriveHostUrlsService $driveHostUrlsService */
            $driveHostUrlsService = DDDService::instance()->getService(DriveHostUrlsService::class);
            $contentUrl = $driveHostUrlsService->mintContentUrl($driveNodeId, null, DriveContentGrant::PURPOSE_INLINE);
            $contentToken = substr($contentUrl, strrpos($contentUrl, '/') + 1);
            $this->driveContentStreamsService->setContentSettings(['deliveryMode' => DriveContentStreamsService::DELIVERY_MODE_X_ACCEL, 'accelInternalPrefix' => '/internal/drive/']);

            $this->fetchContext = $this->buildContext($scopeKey, [DriveScopeGrant::RIGHT_READ]);
            [$response, $body] = $this->fetch($contentToken, ['Range' => 'bytes=0-4']);
            $this->assertSame(200, $response->getStatusCode());
            $this->assertSame('', $body);
            $this->assertStringStartsWith('/internal/drive/deliveries?token=', (string)$response->headers->get('X-Accel-Redirect'));
            // Cache-Control, Referrer-Policy and nosniff are the service's, the host sets none of them
            $this->assertFalse($response->headers->has('Cache-Control'));
            $this->assertFalse($response->headers->has('Referrer-Policy'));
            $this->assertFalse($response->headers->has('X-Content-Type-Options'));

            // the right is gone: the next fetch is refused before any redirect
            $this->fetchContext = $this->buildContext('scope:someone-else', [DriveScopeGrant::RIGHT_READ]);
            try {
                $this->fetch($contentToken);
                $this->fail('A context without READ must get no X-Accel-Redirect.');
            } catch (DriveServiceNotFoundException $driveServiceNotFoundException) {
                $this->assertSame(404, $driveServiceNotFoundException->serviceStatus);
            }
        });
    }

    public function testAnExpiredHostTokenIs403TokenExpiredAndAForgedOne403TokenInvalid(): void
    {
        /** @var DriveHostUrlsService $driveHostUrlsService */
        $driveHostUrlsService = DDDService::instance()->getService(DriveHostUrlsService::class);
        $expiredUrl = $driveHostUrlsService->mintContentUrl(1, null, DriveContentGrant::PURPOSE_DOWNLOAD, time() - 5);
        try {
            $this->fetch(substr($expiredUrl, strrpos($expiredUrl, '/') + 1));
            $this->fail('An expired link must answer 403.');
        } catch (DriveServiceForbiddenException $driveServiceForbiddenException) {
            $this->assertSame('TOKEN_EXPIRED', $driveServiceForbiddenException->reasonCode);
        }
        try {
            $this->fetch('eyJuIjoxfQ.forged');
            $this->fail('A forged link must answer 403.');
        } catch (DriveServiceForbiddenException $driveServiceForbiddenException) {
            $this->assertSame('TOKEN_INVALID', $driveServiceForbiddenException->reasonCode);
        }
    }

    public function testAMultipartUploadSendsItsPartsThroughTheHostAndAVersionIsRestored(): void
    {
        [$driveSpaceId, $scopeKey] = $this->createSpace();
        $this->asOwner($scopeKey, function () use ($driveSpaceId): void {
            $firstVersionNodeId = $this->uploadFile($driveSpaceId, 'big.bin', 'first version');
            $bytes = str_repeat('0123456789abcdef', (16 * 1024 * 1024) / 16) . 'tail';
            $reserveRequestDto = new DriveUploadReserveRequestDto();
            $reserveRequestDto->driveSpaceId = $driveSpaceId;
            $reserveRequestDto->sizeBytes = strlen($bytes);
            $reserveRequestDto->contentType = 'application/octet-stream';
            $reserveRequestDto->fileName = 'big.bin';
            $reservationResponseDto = $this->controller->reserveDriveUpload($reserveRequestDto);
            $reservation = $reservationResponseDto->reservation;
            $this->assertTrue($reservation->isMultipart);
            $this->assertSame(2, $reservation->partCount);
            $this->assertReservationHoldsNoHostSecret($reservationResponseDto->getContent());
            $partSizeBytes = $reservation->partSizeBytes;
            for ($partNumber = 1; $partNumber <= $reservation->partCount; $partNumber++) {
                $partRequestDto = new DriveUploadPartPutRequestDto();
                $partRequestDto->driveBlobId = $reservation->driveBlobId;
                $partRequestDto->partNumber = $partNumber;
                $partBytes = substr($bytes, ($partNumber - 1) * $partSizeBytes, $partSizeBytes);
                $bytesResponseDto = $this->controller->putDriveUploadPart($partRequestDto, static::buildBytesRequest($partBytes, ['Content-MD5' => base64_encode(md5($partBytes, true))]));
                $this->assertSame($partNumber, $bytesResponseDto->partNumber);
                $this->assertSame(strlen($partBytes), $bytesResponseDto->sizeBytes);
                $this->assertNotNull($bytesResponseDto->etag);
            }
            $partsRequestDto = new DriveUploadPartsRequestDto();
            $partsRequestDto->driveBlobId = $reservation->driveBlobId;
            $resumeResponseDto = $this->controller->createDriveUploadParts($partsRequestDto);
            $this->assertSame([1, 2], $resumeResponseDto->reservation->uploadedPartNumbers);
            $this->assertReservationHoldsNoHostSecret($resumeResponseDto->getContent());
            $completeRequestDto = new DriveUploadCompleteRequestDto();
            $completeRequestDto->driveBlobId = $reservation->driveBlobId;
            $completeRequestDto->name = 'big.bin';
            $completeRequestDto->replaceExisting = true;
            $completeRequestDto->scanWaitSeconds = 5;
            $nodeResponseDto = $this->controller->completeDriveUpload($completeRequestDto);
            $this->assertSame($firstVersionNodeId, (int)$nodeResponseDto->driveNode->id);
            $this->assertSame(strlen($bytes), (int)$nodeResponseDto->driveNode->sizeBytes);

            $versionsRequestDto = new DriveNodeGetRequestDto();
            $versionsRequestDto->driveNodeId = $firstVersionNodeId;
            $versionItems = $this->controller->listDriveFileVersions($versionsRequestDto)->items->getElements();
            $this->assertCount(2, $versionItems);
            $this->assertSame('Account 7', $versionItems[0]->authorName);
            $restoreRequestDto = new DriveVersionRestoreRequestDto();
            $restoreRequestDto->driveNodeId = $firstVersionNodeId;
            $restoreRequestDto->driveFileVersionId = $versionItems[1]->id;
            $this->assertSame(strlen('first version'), (int)$this->controller->restoreDriveFileVersion($restoreRequestDto)->driveNode->sizeBytes);
        });
    }

    /** Reserve, PUT through the host, complete with the scan inside the call; the node id */
    protected function uploadFile(int $driveSpaceId, string $name, string $bytes): int
    {
        $reserveRequestDto = new DriveUploadReserveRequestDto();
        $reserveRequestDto->driveSpaceId = $driveSpaceId;
        $reserveRequestDto->sizeBytes = strlen($bytes);
        $reserveRequestDto->contentType = 'text/plain';
        $reserveRequestDto->fileName = $name;
        $reservationResponseDto = $this->controller->reserveDriveUpload($reserveRequestDto);
        $this->assertFalse($reservationResponseDto->reservation->isMultipart);
        $this->assertReservationHoldsNoHostSecret($reservationResponseDto->getContent());
        $contentRequestDto = new DriveUploadContentPutRequestDto();
        $contentRequestDto->driveBlobId = $reservationResponseDto->reservation->driveBlobId;
        $bytesResponseDto = $this->controller->putDriveUploadContent($contentRequestDto, static::buildBytesRequest($bytes));
        $this->assertSame(strlen($bytes), $bytesResponseDto->sizeBytes);
        $completeRequestDto = new DriveUploadCompleteRequestDto();
        $completeRequestDto->driveBlobId = $contentRequestDto->driveBlobId;
        $completeRequestDto->name = $name;
        $completeRequestDto->replaceExisting = true;
        $completeRequestDto->scanWaitSeconds = 5;
        $completeRequestDto->fileWrite = ['origin' => 'AGENT'];
        $nodeResponseDto = $this->controller->completeDriveUpload($completeRequestDto);
        $this->assertSame('CLEAN', $nodeResponseDto->item->scanStatus);
        $this->assertSame('UPLOAD', $nodeResponseDto->item->currentVersionOrigin, 'a browser cannot label its own upload AGENT');
        return (int)$nodeResponseDto->driveNode->id;
    }

    protected function assertReservationHoldsNoHostSecret(string|false $json): void
    {
        $this->assertIsString($json);
        foreach (['"uploadToken":"', '"uploadUrl":"', '"partUploadUrlPrefix":"', '/drive-content'] as $hostOnlyValue) {
            $this->assertStringNotContainsString($hostOnlyValue, $json);
        }
    }

    /** @param string[] $rights */
    protected function buildContext(string $scopeKey, array $rights): DriveCallContext
    {
        $driveCallContext = new DriveCallContext();
        $driveCallContext->principalKey = 'account:9';
        $driveScopeGrant = DriveScopeGrant::create([$scopeKey], $rights);
        $driveCallContext->scopeGrants->add($driveScopeGrant);
        return $driveCallContext;
    }

    /**
     * One fetch of the host's content URL as a browser sends it
     *
     * @param array<string, string> $headers
     * @return array{0: Response, 1: string}
     */
    protected function fetch(string $contentToken, array $headers = []): array
    {
        $server = [];
        foreach ($headers as $headerName => $headerValue) {
            $server['HTTP_' . strtoupper(str_replace('-', '_', $headerName))] = $headerValue;
        }
        $request = Request::create('/api/public/drive/content/' . $contentToken, 'GET', [], [], [], $server);
        $response = $this->driveContentStreamsService->createContentStreamResponse($contentToken, $request);
        ob_start();
        $response->sendContent();
        return [$response, (string)ob_get_clean()];
    }
}
