<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Core;

use DDD\Domain\CloudDrive\Services\DriveContentStreamsService;
use DDD\Infrastructure\Services\DDDService;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The Content-Type of a delivery as the kernel sends it (the response listener sets the kernel's charset, then
 * `prepare()` runs): a binary type never gets a charset. In `x-accel` mode nginx copies the Content-Type of the host's
 * answer on the internal redirect and keeps its charset while the internal answer replaces only the type, so the
 * host's answer must carry a type without a charset.
 */
class ContentDeliveryHeadersTest extends DriveClientServicesTestCase
{
    protected function tearDown(): void
    {
        $this->getDriveContentStreamsService()->setContentSettings(null);
        parent::tearDown();
    }

    public function testTheXAccelAnswerCarriesNoCharsetForNginxToKeep(): void
    {
        $this->getDriveContentStreamsService()->setContentSettings(['deliveryMode' => DriveContentStreamsService::DELIVERY_MODE_X_ACCEL, 'accelInternalPrefix' => '/internal/drive']);
        $request = Request::create('/api/public/drive/content/token');
        $response = $this->getDriveContentStreamsService()->createDeliveryResponse('/drive-content/deliveries?token=t', $request);
        $this->sendThroughKernel($response, $request);
        $this->assertSame('/internal/drive/deliveries?token=t', $response->headers->get('X-Accel-Redirect'));
        $this->assertStringNotContainsStringIgnoringCase('charset', (string)$response->headers->get('Content-Type'));
        $this->assertStringStartsNotWith('text/', (string)$response->headers->get('Content-Type'));
    }

    public function testAStreamedImageKeepsTheServicesTypeWithoutACharset(): void
    {
        $this->getDriveContentStreamsService()->setContentSettings(['deliveryMode' => DriveContentStreamsService::DELIVERY_MODE_STREAM]);
        $this->responseQueue[] = new MockResponse("\x89PNG", ['http_code' => 200, 'response_headers' => ['Content-Type' => 'image/png', 'Content-Length' => '4']]);
        $request = Request::create('/api/public/drive/content/token');
        $response = $this->getDriveContentStreamsService()->createDeliveryResponse('/drive-content/deliveries?token=t', $request);
        $this->sendThroughKernel($response, $request);
        $this->assertSame('image/png', $response->headers->get('Content-Type'));
    }

    /** What the kernel does to every answer before it is sent */
    protected function sendThroughKernel(Response $response, Request $request): void
    {
        $response->setCharset('UTF-8');
        $response->prepare($request);
    }

    protected function getDriveContentStreamsService(): DriveContentStreamsService
    {
        /** @var DriveContentStreamsService $driveContentStreamsService */
        $driveContentStreamsService = DDDService::instance()->getService(DriveContentStreamsService::class);
        return $driveContentStreamsService;
    }
}
