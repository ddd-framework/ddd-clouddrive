<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Core;

use DDD\Domain\CloudDrive\Entities\Content\DriveContentGrant;
use DDD\Domain\CloudDrive\Entities\Content\DriveContentToken;
use DDD\Domain\CloudDrive\Entities\Content\DriveExternalContentToken;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceUnavailableException;
use DDD\Domain\CloudDrive\Services\DriveContentStreamsService;
use DDD\Domain\CloudDrive\Services\Remote\DriveCallContextSigner;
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

    /**
     * A drive service from 3.15.0 names the preview lane in the delivery path: the X-Accel-Redirect keeps it (internal
     * prefix + the path after `/drive-content`), so the service's nginx takes the lane without the header
     */
    public function testTheXAccelAnswerKeepsThePreviewLanePath(): void
    {
        $this->getDriveContentStreamsService()->setContentSettings(['deliveryMode' => DriveContentStreamsService::DELIVERY_MODE_X_ACCEL, 'accelInternalPrefix' => '/internal/drive/']);
        $request = Request::create('/api/public/drive/content/token');

        $previewResponse = $this->getDriveContentStreamsService()->createDeliveryResponse('/drive-content/deliveries/preview?token=t.u', $request, DriveServiceClient::CALL_CLASS_PREVIEW);
        $downloadResponse = $this->getDriveContentStreamsService()->createDeliveryResponse('/drive-content/deliveries?token=v.w', $request);

        self::assertSame('/internal/drive/deliveries/preview?token=t.u', $previewResponse->headers->get('X-Accel-Redirect'));
        self::assertSame('/internal/drive/deliveries?token=v.w', $downloadResponse->headers->get('X-Accel-Redirect'));
    }

    public function testAThumbnailOfAConnectedDriveIsCallClassPreview(): void
    {
        $thumbnailToken = new DriveExternalContentToken();
        $thumbnailToken->purpose = DriveContentGrant::PURPOSE_THUMBNAIL;
        self::assertSame(DriveServiceClient::CALL_CLASS_PREVIEW, DriveContentStreamsService::findCallClassOfExternalToken($thumbnailToken));
        $downloadToken = new DriveExternalContentToken();
        $downloadToken->purpose = DriveContentGrant::PURPOSE_DOWNLOAD;
        self::assertNull(DriveContentStreamsService::findCallClassOfExternalToken($downloadToken));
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

    public function testATileIssueRefusedForNoFreeSlotIsSentAgainInsteadOfBecomingA503(): void
    {
        $this->responseQueue[] = new MockResponse(
            '{"error":"The service has no free slot for this call; retry later.","reasonCode":"TOO_MANY_REQUESTS"}',
            ['http_code' => 429, 'response_headers' => ['Retry-After' => '0', DriveServiceClient::HEADER_REFUSAL => 'slots']]
        );
        $this->responseQueue[] = new MockResponse('{"url":"/drive-content/deliveries?token=t"}', ['http_code' => 200]);
        // the shipped default: a call is tried up to three times
        static::getDriveServiceClient()->setSettings(['url' => 'http://drive.test', 'credential' => 'secret-credential', 'maxAttempts' => 3, 'transientRefusalWaitSeconds' => 0, 'retryBaseDelayMilliseconds' => 1]);
        static::getDriveServiceClient()->setDriveCallContextSigner(new DriveCallContextSigner('host-1', 'key-1', sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair())));

        $driveServiceResponse = $this->asSystem(fn() => static::getDriveServiceClient()->requestJson('POST', '/deliveries', [], ['driveNodeId' => 1, 'derivative' => 'TILE'], null, null, [DriveServiceClient::HEADER_CALL_CLASS => DriveServiceClient::CALL_CLASS_PREVIEW]));

        self::assertSame('/drive-content/deliveries?token=t', $driveServiceResponse->get('url'));
        self::assertCount(2, $this->requests, 'the gateway refused before the service read the issue: sent again');
        self::assertSame(DriveServiceClient::CALL_CLASS_PREVIEW, $this->requests[1]['headers'][strtolower(DriveServiceClient::HEADER_CALL_CLASS)] ?? null);
    }

    public function testAPreviewKeepsTheImmutableCachingAndTheValidatorsOfTheService(): void
    {
        $this->getDriveContentStreamsService()->setContentSettings(['deliveryMode' => DriveContentStreamsService::DELIVERY_MODE_STREAM]);
        $serviceHeaders = ['Content-Type' => 'image/webp', 'Cache-Control' => 'private, max-age=3000, immutable', 'ETag' => '"abc-tile-g1"'];
        $this->responseQueue[] = new MockResponse('RIFF....WEBP', ['http_code' => 200, 'response_headers' => $serviceHeaders]);
        $this->responseQueue[] = new MockResponse('', ['http_code' => 304, 'response_headers' => $serviceHeaders]);

        $previewResponse = $this->getDriveContentStreamsService()->createDeliveryResponse('/drive-content/deliveries?token=t', Request::create('/api/public/drive/content/token'), DriveServiceClient::CALL_CLASS_PREVIEW);
        $revalidationRequest = Request::create('/api/public/drive/content/token', 'GET', [], [], [], ['HTTP_IF_NONE_MATCH' => '"abc-tile-g1"']);
        $revalidationResponse = $this->getDriveContentStreamsService()->createDeliveryResponse('/drive-content/deliveries?token=t', $revalidationRequest, DriveServiceClient::CALL_CLASS_PREVIEW);

        // the browser keeps a tile for the URL's window: the host passes the service's caching on unchanged
        self::assertSame(['immutable', 'max-age=3000', 'private'], static::sortedCacheControlDirectives($previewResponse->headers->get('Cache-Control')));
        self::assertSame('"abc-tile-g1"', $previewResponse->headers->get('ETag'));
        self::assertSame('"abc-tile-g1"', $this->requests[1]['headers']['if-none-match'] ?? null, 'the validator reaches the service');
        self::assertSame(304, $revalidationResponse->getStatusCode());
        self::assertSame(['immutable', 'max-age=3000', 'private'], static::sortedCacheControlDirectives($revalidationResponse->headers->get('Cache-Control')));
    }

    /** @return string[] the directives of a `Cache-Control` value, sorted (Symfony orders them its own way) */
    protected static function sortedCacheControlDirectives(?string $cacheControl): array
    {
        $directives = array_map('trim', explode(',', (string)$cacheControl));
        sort($directives);
        return $directives;
    }

    protected function getDriveContentStreamsService(): DriveContentStreamsService
    {
        /** @var DriveContentStreamsService $driveContentStreamsService */
        $driveContentStreamsService = DDDService::instance()->getService(DriveContentStreamsService::class);
        return $driveContentStreamsService;
    }
}
