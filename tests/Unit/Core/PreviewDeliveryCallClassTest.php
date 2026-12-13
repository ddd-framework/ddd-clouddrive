<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Core;

use DDD\Domain\CloudDrive\Entities\Content\DriveContentGrant;
use DDD\Domain\CloudDrive\Entities\Content\DriveContentToken;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceUnavailableException;
use DDD\Domain\CloudDrive\Services\DriveContentStreamsService;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceClient;
use DDD\Infrastructure\Services\DDDService;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Throwable;

/**
 * The deliveries of previews (THUMBNAIL, TILE, PREVIEW, a thumbnail read) go out as call class `preview`, so a drive
 * server keeps them apart from downloads and tool calls; a refusal for "no free slot" keeps its `Retry-After`.
 */
class PreviewDeliveryCallClassTest extends DriveClientServicesTestCase
{
    protected function tearDown(): void
    {
        $this->getDriveContentStreamsService()->setContentSettings(null);
        parent::tearDown();
    }

    public function testAPreviewTokenIsCallClassPreviewAndADownloadKeepsTheProcessClass(): void
    {
        foreach (DriveContentToken::DERIVATIVE_KINDS as $derivativeKind) {
            $driveContentToken = new DriveContentToken();
            $driveContentToken->derivativeKind = $derivativeKind;
            self::assertSame(DriveServiceClient::CALL_CLASS_PREVIEW, DriveContentStreamsService::findCallClassOfToken($driveContentToken));
        }
        $thumbnailReadToken = new DriveContentToken();
        $thumbnailReadToken->purpose = DriveContentGrant::PURPOSE_THUMBNAIL;
        self::assertSame(DriveServiceClient::CALL_CLASS_PREVIEW, DriveContentStreamsService::findCallClassOfToken($thumbnailReadToken));
        $downloadToken = new DriveContentToken();
        $downloadToken->purpose = DriveContentGrant::PURPOSE_DOWNLOAD;
        self::assertNull(DriveContentStreamsService::findCallClassOfToken($downloadToken));
    }

    public function testTheStreamedDeliveryOfAPreviewSendsTheClass(): void
    {
        $this->getDriveContentStreamsService()->setContentSettings(['deliveryMode' => DriveContentStreamsService::DELIVERY_MODE_STREAM]);
        $this->responseQueue[] = new MockResponse("\x89PNG", ['http_code' => 200, 'response_headers' => ['Content-Type' => 'image/png']]);
        $this->responseQueue[] = new MockResponse('%PDF', ['http_code' => 200, 'response_headers' => ['Content-Type' => 'application/pdf']]);
        $request = Request::create('/api/public/drive/content/token');

        $this->getDriveContentStreamsService()->createDeliveryResponse('/drive-content/deliveries?token=t', $request, DriveServiceClient::CALL_CLASS_PREVIEW);
        $this->getDriveContentStreamsService()->createDeliveryResponse('/drive-content/deliveries?token=u', $request);

        self::assertSame(DriveServiceClient::CALL_CLASS_PREVIEW, $this->requests[0]['headers'][strtolower(DriveServiceClient::HEADER_CALL_CLASS)] ?? null);
        self::assertNotSame(DriveServiceClient::CALL_CLASS_PREVIEW, $this->requests[1]['headers'][strtolower(DriveServiceClient::HEADER_CALL_CLASS)] ?? null, 'a download keeps the process class');
    }

    public function testTheXAccelAnswerOfAPreviewNamesTheClassForNginx(): void
    {
        $this->getDriveContentStreamsService()->setContentSettings(['deliveryMode' => DriveContentStreamsService::DELIVERY_MODE_X_ACCEL]);
        $request = Request::create('/api/public/drive/content/token');

        $previewResponse = $this->getDriveContentStreamsService()->createDeliveryResponse('/drive-content/deliveries?token=t', $request, DriveServiceClient::CALL_CLASS_PREVIEW);
        $downloadResponse = $this->getDriveContentStreamsService()->createDeliveryResponse('/drive-content/deliveries?token=u', $request);

        self::assertSame(DriveServiceClient::CALL_CLASS_PREVIEW, $previewResponse->headers->get(DriveServiceClient::HEADER_CALL_CLASS));
        self::assertNull($downloadResponse->headers->get(DriveServiceClient::HEADER_CALL_CLASS));
    }

    public function testAPreviewRefusedForNoFreeSlotKeepsItsRetryAfter(): void
    {
        $this->responseQueue[] = new MockResponse('', ['http_code' => 503, 'response_headers' => ['Retry-After' => '4']]);
        $refusal = null;
        try {
            $this->asSystem(fn() => static::getDriveServiceClient()->requestJson('POST', '/deliveries', [], ['driveNodeId' => 1, 'derivative' => 'THUMBNAIL'], null, null, [DriveServiceClient::HEADER_CALL_CLASS => DriveServiceClient::CALL_CLASS_PREVIEW]));
        } catch (Throwable $throwable) {
            $refusal = $throwable;
        }

        self::assertInstanceOf(DriveServiceUnavailableException::class, $refusal);
        self::assertSame(['Retry-After' => '4'], $refusal->getResponseHeaders());
        self::assertSame(DriveServiceClient::CALL_CLASS_PREVIEW, $this->requests[0]['headers'][strtolower(DriveServiceClient::HEADER_CALL_CLASS)] ?? null);
    }

    protected function getDriveContentStreamsService(): DriveContentStreamsService
    {
        /** @var DriveContentStreamsService $driveContentStreamsService */
        $driveContentStreamsService = DDDService::instance()->getService(DriveContentStreamsService::class);
        return $driveContentStreamsService;
    }
}
