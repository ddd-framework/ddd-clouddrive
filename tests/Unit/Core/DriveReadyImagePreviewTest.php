<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Core;

use DDD\Domain\CloudDrive\Entities\Content\DriveContentGrant;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Services\Files\CloudDriveFileSourceService;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceClient;
use DDD\Domain\Common\Entities\Files\Sources\FilePreviewVariant;
use DDD\Domain\Common\Services\Files\ReadyImagePreviewFileSourceInterface;
use DDD\Infrastructure\Exceptions\NotFoundException;
use DDD\Tests\CloudDrive\Domain\CloudDrive\Fakes\ReadableNodeCloudDriveFileSourceService;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The file source `drive` answers the READY derivative of the current released version as Core's ready picture:
 * E3 with `derivative` and the delivery, both as call class `preview`; null while it is pending or absent, so Core
 * renders the picture instead.
 */
class DriveReadyImagePreviewTest extends DriveClientServicesTestCase
{
    protected const string WEBP_BYTES = "RIFF\x24\x00\x00\x00WEBPVP8 tile";

    public function testTheSourceKeepsReadyPictures(): void
    {
        self::assertTrue(is_subclass_of(CloudDriveFileSourceService::class, ReadyImagePreviewFileSourceInterface::class));
    }

    public function testTheReadyTileOfTheCurrentVersionIsReadAsCallClassPreview(): void
    {
        $this->queueJson('{"url":"/drive-content/deliveries?token=t1"}');
        $this->responseQueue[] = new MockResponse(self::WEBP_BYTES, ['http_code' => 200, 'response_headers' => ['Content-Type' => 'image/webp']]);

        $fileImagePreview = $this->asSystem(fn() => $this->buildSource()->findReadyImagePreview('41', FilePreviewVariant::TILE, 960));

        self::assertNotNull($fileImagePreview);
        self::assertSame(self::WEBP_BYTES, $fileImagePreview->getContent());
        self::assertSame(CloudDriveFileSourceService::READY_PREVIEW_CACHE_SECONDS, $fileImagePreview->cacheMaxAgeSeconds);
        self::assertSame('POST', $this->requests[0]['method']);
        self::assertStringEndsWith('/deliveries', parse_url($this->requests[0]['url'], PHP_URL_PATH));
        $deliveryRequest = json_decode($this->requests[0]['body'], true);
        self::assertSame(
            ['driveNodeId' => 41, 'versionId' => 7, 'purpose' => DriveContentGrant::PURPOSE_THUMBNAIL, 'derivative' => 'TILE'],
            $deliveryRequest,
            'the current released version (7), never the newer one waiting for its scan (8)'
        );
        self::assertSame('/drive-content/deliveries?token=t1', $this->findRequestPath(1));
        foreach ([0, 1] as $requestIndex) {
            self::assertSame(DriveServiceClient::CALL_CLASS_PREVIEW, $this->requests[$requestIndex]['headers'][strtolower(DriveServiceClient::HEADER_CALL_CLASS)] ?? null);
        }
    }

    public function testAPendingDerivativeIsNull(): void
    {
        $this->responseQueue[] = new MockResponse('{"error":"This file has no preview (yet)."}', ['http_code' => 404, 'response_headers' => ['Content-Type' => 'application/json']]);
        self::assertNull($this->asSystem(fn() => $this->buildSource()->findReadyImagePreview('41', FilePreviewVariant::PREVIEW, 2048)));
    }

    public function testADerivativeGoneAtTheDeliveryIsNull(): void
    {
        $this->queueJson('{"url":"/drive-content/deliveries?token=t2"}');
        $this->responseQueue[] = new MockResponse('{"error":"This file has no preview (yet)."}', ['http_code' => 404, 'response_headers' => ['Content-Type' => 'application/json']]);
        self::assertNull($this->asSystem(fn() => $this->buildSource()->findReadyImagePreview('41', FilePreviewVariant::THUMBNAIL, 320)));
    }

    public function testAnUnknownVariantAsksNothing(): void
    {
        self::assertNull($this->asSystem(fn() => $this->buildSource()->findReadyImagePreview('41', 'ORIGINAL', 2048)));
        self::assertSame([], $this->requests);
    }

    public function testAFileTheCallerMayNotReadIsNotFound(): void
    {
        $this->expectException(NotFoundException::class);
        $this->asSystem(fn() => $this->buildSource()->findReadyImagePreview('99', FilePreviewVariant::TILE, 960));
    }

    protected function buildSource(): ReadableNodeCloudDriveFileSourceService
    {
        $driveNode = new DriveNode();
        $driveNode->id = 41;
        $driveNode->driveSpaceId = 3;
        $driveNode->nodeType = DriveNode::NODE_TYPE_FILE;
        $driveNode->name = 'cover.png';
        $driveNode->contentType = 'image/png';
        $driveNode->currentVersionId = 7;
        $driveNode->latestVersionId = 8;
        return new ReadableNodeCloudDriveFileSourceService($driveNode);
    }
}
