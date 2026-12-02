<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Core;

use DDD\Domain\CloudDrive\Exceptions\DriveServiceConflictException;
use DDD\Domain\CloudDrive\Services\Content\DriveUploadBytesService;
use DDD\Infrastructure\Exceptions\BadRequestException;

/**
 * The byte route of an own-drive upload asked again from F2: an open upload gets its route and fresh token, a completed
 * one (F2 answers `isContentKnown` without a token) is the service's 409 `UPLOAD_COMPLETED` towards the browser.
 */
class UploadBytesServiceTest extends DriveClientServicesTestCase
{
    public function testAnOpenUploadGetsItsByteRouteAndAFreshToken(): void
    {
        $this->queueJson('{"reservation":{"driveBlobId":5,"sizeBytes":3,"uploadToken":"fresh-token","uploadUrl":"/drive-content/uploads/content"}}');
        $driveUploadTarget = $this->asSystem(static fn () => (new DriveUploadBytesService())->findUploadTarget(5));
        $this->assertSame(['/drive-content/uploads/content', 'fresh-token'], [$driveUploadTarget->bytePath, $driveUploadTarget->uploadToken]);
        $this->assertSame('/api/drive/uploads/5/parts', $this->findRequestPath(0));
    }

    public function testACompletedUploadIsAnUploadCompletedConflictNotABadRequest(): void
    {
        foreach ([null, 2] as $partNumber) {
            $this->queueJson('{"reservation":{"driveBlobId":5,"sizeBytes":3,"isContentKnown":true}}');
            try {
                $this->asSystem(static fn () => (new DriveUploadBytesService())->findUploadTarget(5, $partNumber));
                $this->fail('A completed upload was answered with a byte route.');
            } catch (DriveServiceConflictException $exception) {
                $this->assertSame(DriveServiceConflictException::REASON_UPLOAD_COMPLETED, $exception->reasonCode);
                $this->assertSame(409, $exception->getCode());
            }
        }
    }

    public function testAnUploadWithoutTokenThatIsNotCompletedStaysABadRequest(): void
    {
        $this->queueJson('{"reservation":{"driveBlobId":5,"sizeBytes":3}}');
        $this->expectException(BadRequestException::class);
        $this->asSystem(static fn () => (new DriveUploadBytesService())->findUploadTarget(5));
    }
}
