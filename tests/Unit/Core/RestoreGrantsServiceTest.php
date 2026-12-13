<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Core;

use DDD\Domain\CloudDrive\Services\DriveContentGrantsService;
use DDD\Infrastructure\Services\DDDService;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * I14B: the restore grants of many blobs in one call, with the runner's URLs; against a service without the route
 * (an older release) each blob is granted by I14 and the process remembers it.
 */
class RestoreGrantsServiceTest extends DriveClientServicesTestCase
{
    public function testManyBlobsAreGrantedInOneCall(): void
    {
        $this->queueJson('{"grants":{"elements":[{"driveBlobId":3,"url":"/drive-content/workingCopies/blobs/3","workingCopyToken":"t3"},{"driveBlobId":4,"url":"/drive-content/workingCopies/blobs/4","workingCopyToken":"t4"}]},"refusedDriveBlobIds":[5]}');

        $driveRestoreGrants = $this->asSystem(fn() => $this->buildGrantsService()->createWorkspaceRestoreGrants(9, [3, 4, 5, 4]));

        $this->assertCount(1, $this->requests);
        $this->assertSame('/api/drive/workingCopies/9/restoreGrants/batch', $this->findRequestPath(0));
        $this->assertSame(['driveBlobIds' => [3, 4, 5]], $this->findRequestBody(0));
        $this->assertSame(2, $driveRestoreGrants->count());
        $this->assertSame('http://drive.test/drive-content/workingCopies/blobs/4', $driveRestoreGrants->findByDriveBlobId(4)?->url);
        $this->assertNull($driveRestoreGrants->findByDriveBlobId(5));
    }

    public function testAnOlderServiceIsAskedPerBlob(): void
    {
        $this->responseQueue[] = new MockResponse('{}', ['http_code' => 404]);
        $this->queueJson(
            '{"grant":{"driveBlobId":3,"url":"/drive-content/workingCopies/blobs/3","workingCopyToken":"t3"}}',
            '{"grant":{"driveBlobId":4,"url":"/drive-content/workingCopies/blobs/4","workingCopyToken":"t4"}}'
        );
        $driveContentGrantsService = $this->buildGrantsService();

        $driveRestoreGrants = $this->asSystem(fn() => $driveContentGrantsService->createWorkspaceRestoreGrants(9, [3, 4]));

        $this->assertSame(2, $driveRestoreGrants->count());
        $this->assertSame('/api/drive/workingCopies/9/restoreGrants', $this->findRequestPath(1));
        $this->queueJson('{"grant":{"driveBlobId":6,"url":"/drive-content/workingCopies/blobs/6","workingCopyToken":"t6"}}');
        $this->asSystem(fn() => $driveContentGrantsService->createWorkspaceRestoreGrants(9, [6]));
        $this->assertSame('/api/drive/workingCopies/9/restoreGrants', $this->findRequestPath(3), 'the missing route is asked once');
    }

    protected function buildGrantsService(): DriveContentGrantsService
    {
        /** @var DriveContentGrantsService $driveContentGrantsService */
        $driveContentGrantsService = DDDService::instance()->getService(DriveContentGrantsService::class);
        return clone $driveContentGrantsService;
    }
}
