<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Integration\External;

use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\Contexts\DriveScopeGrant;
use DDD\Domain\CloudDrive\Entities\Renditions\DriveOfficeRendition;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\Uploads\DriveUploadRequest;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceBadRequestException;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveBlobsService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Tests\CloudDrive\Integration\Support\DriveServerTestCase;

/**
 * The SYSTEM routes a connected drive uses, against the real server: the space by key (K1, K4, K5), the intake (K9,
 * F3, K11, K10), the bytes (K12), a delivery (K13), a rendition (K14), the copy inside the store (K15, then K11 into
 * another EXTERNAL space, F5 into one of our own under the caller's context), the parts (K17), the purge with its 409
 * (K16) and the erase (K8).
 */
class ExternalDriveServiceIntegrationTest extends DriveServerTestCase
{
    public function testAConnectedDriveLivesThroughTheSystemRoutes(): void
    {
        $externalDriveBlobsService = $this->getExternalDriveBlobsService();
        $rootItemId = 'root-' . bin2hex(random_bytes(4));
        $spaceKey = ExternalDriveBlobsService::buildSpaceKey(41, $rootItemId);
        self::assertSame('external:41:' . $rootItemId, $spaceKey);

        // K1 idempotent by key; K4 title; K5 by ids
        $driveSpace = $externalDriveBlobsService->ensureSpace($spaceKey, 'Team drive · Reports', 1024 * 1024 * 1024, 100 * 1024 * 1024);
        self::assertTrue($driveSpace->isExternal());
        self::assertSame($spaceKey, $driveSpace->spaceKey);
        self::assertSame((int)$driveSpace->id, (int)$externalDriveBlobsService->ensureSpace($spaceKey, 'other title', 1024, 1024)->id);
        self::assertSame('Team drive · Renamed', $externalDriveBlobsService->updateSpaceTitle((int)$driveSpace->id, 'Team drive · Renamed')->title);
        self::assertSame('Team drive · Renamed', $externalDriveBlobsService->findSpace((int)$driveSpace->id)?->title);
        self::assertCount(1, $externalDriveBlobsService->findSpacesByIds([(int)$driveSpace->id, 999999999])->getElements());
        self::assertNull($externalDriveBlobsService->findSpace(999999999));

        // K9 + F3 + K11; K10; K12 (whole, bounded, streamed)
        $driveBlob = $externalDriveBlobsService->storeThroughIntake((int)$driveSpace->id, 'notes of the provider', 'text/plain', 'Notes.txt', 30);
        self::assertSame(DriveBlob::STATE_RELEASED, $driveBlob->state, (string)($driveBlob->stateReason ?? ''));
        self::assertSame(hash('sha256', 'notes of the provider'), $externalDriveBlobsService->findBlob((int)$driveBlob->id)?->sha256);
        self::assertNull($externalDriveBlobsService->findBlob(999999999));
        self::assertSame('notes of the provider', $externalDriveBlobsService->readBlobContent((int)$driveBlob->id));
        try {
            $externalDriveBlobsService->readBlobContent((int)$driveBlob->id, 5);
            self::fail('a bounded read cut the content');
        } catch (DriveServiceBadRequestException $refusal) {
            self::assertSame('CONTENT_TOO_LARGE', $refusal->reasonCode);
        }
        self::assertSame('notes of the provider', implode('', iterator_to_array($externalDriveBlobsService->streamBlobContent((int)$driveBlob->id), false)));
        $equalBlob = $externalDriveBlobsService->storeThroughIntake((int)$driveSpace->id, 'notes of the provider', 'text/plain', 'Again.txt', 30);
        self::assertSame((int)$driveBlob->id, (int)$equalBlob->id, 'equal content released in the space before is answered');

        // K13: the service's delivery path, never an address of the store
        $deliveryGrant = $externalDriveBlobsService->createDelivery((int)$driveBlob->id, 'Notes.txt', 'text/plain', 'DOWNLOAD');
        self::assertStringContainsString('/drive-content/', $deliveryGrant->url);
        self::assertNotNull($deliveryGrant->expiresAt);

        // K14: a text file is no Office source; the answer is a state, not a URL to show
        try {
            $driveOfficeRendition = $externalDriveBlobsService->requestRendition((int)$driveBlob->id, 'Notes.txt');
            self::assertContains($driveOfficeRendition->state, [DriveOfficeRendition::STATE_FAILED, DriveOfficeRendition::STATE_PENDING, DriveOfficeRendition::STATE_READY]);
            self::assertNotSame(DriveOfficeRendition::STATE_READY, $driveOfficeRendition->state, 'no PDF of a text file');
        } catch (DriveServiceBadRequestException $refusal) {
            self::assertNotSame('', $refusal->getMessage());
        }

        // K9 + K17 (fresh token, parts known) + F3 + K11 of an upload the host streams
        $driveUploadRequest = DriveUploadRequest::newInstance();
        $driveUploadRequest->sizeBytes = 11;
        $driveUploadRequest->contentType = 'text/plain';
        $driveUploadRequest->fileName = 'Upload.txt';
        $driveExternalUpload = $externalDriveBlobsService->reserveUpload((int)$driveSpace->id, $driveUploadRequest);
        self::assertNotNull($driveExternalUpload->uploadToken);
        self::assertSame($driveExternalUpload->uploadToken, $driveExternalUpload->reservation->uploadToken, 'the reservation carries the token for the host\'s routes');
        $partsUpload = $externalDriveBlobsService->reserveParts($driveExternalUpload->getDriveBlobId());
        self::assertSame($driveExternalUpload->getDriveBlobId(), $partsUpload->getDriveBlobId());
        self::assertNotNull($partsUpload->uploadToken);
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, 'fresh bytes');
        rewind($stream);
        $externalDriveBlobsService->sendUploadContent($driveExternalUpload->getDriveBlobId(), $stream, 11);
        fclose($stream);
        $uploadedBlob = $externalDriveBlobsService->ingestBlob($driveExternalUpload->getDriveBlobId(), 'Upload.txt', 30);
        self::assertSame(DriveBlob::STATE_RELEASED, $uploadedBlob->state);
        self::assertSame('fresh bytes', $externalDriveBlobsService->readBlobContent((int)$uploadedBlob->id));

        // K15 into another EXTERNAL space, released there by K11
        $otherSpace = $externalDriveBlobsService->ensureSpace(ExternalDriveBlobsService::buildSpaceKey(42, $rootItemId), 'Marketing drive', 1024 * 1024 * 1024, 100 * 1024 * 1024);
        $copyUpload = $externalDriveBlobsService->copyBlobIntoSpace((int)$uploadedBlob->id, (int)$otherSpace->id);
        $copiedBlob = $externalDriveBlobsService->ingestBlob($copyUpload->getDriveBlobId(), 'Upload.txt', 30);
        self::assertSame(DriveBlob::STATE_RELEASED, $copiedBlob->state);
        self::assertSame((int)$otherSpace->id, (int)$copiedBlob->driveSpaceId);
        self::assertSame('fresh bytes', $externalDriveBlobsService->readBlobContent((int)$copiedBlob->id));

        // K15 into one of our own spaces, finished by F5 under the caller's context; that blob is then in use (K16 409)
        $ownScopeKey = static::uniqueKey('own');
        $ownSpace = $this->asSystem(fn () => static::getDriveServiceClient()->requestJson('PUT', '/system/spaces/keys/' . rawurlencode(static::uniqueKey('ownspace')), [], ['spaceKind' => 'default', 'audience' => 'INTERNAL', 'title' => 'Own drive', 'scopeKeys' => [$ownScopeKey]], '*')->hydrate('driveSpace', DriveSpace::class));
        $ownCopy = $externalDriveBlobsService->copyBlobIntoSpace((int)$uploadedBlob->id, (int)$ownSpace->id);
        $this->asUser('account:5', [$ownScopeKey], [DriveScopeGrant::RIGHT_READ, DriveScopeGrant::RIGHT_WRITE], fn () => static::getDriveServiceClient()->requestJson('POST', '/uploads/' . $ownCopy->getDriveBlobId() . '/complete', [], [
            'driveBlobId' => $ownCopy->getDriveBlobId(),
            'name' => 'From the connected drive.txt',
            'folderPath' => '/imports',
            'scanWaitSeconds' => 30,
        ], '*'));
        self::assertFalse($externalDriveBlobsService->purgeBlob($ownCopy->getDriveBlobId()), 'a blob a version uses stays (409 BLOB_IN_USE)');
        $spaceSeenFromAPersonsCall = $this->asUser('account:5', ['other:' . $ownScopeKey], [DriveScopeGrant::RIGHT_READ], fn () => $externalDriveBlobsService->findSpace((int)$driveSpace->id));
        self::assertSame((int)$driveSpace->id, (int)$spaceSeenFromAPersonsCall?->id, 'the seam runs as SYSTEM whatever the caller is (the host checked the reach)');

        // K16 of a free blob
        self::assertTrue($externalDriveBlobsService->purgeBlob((int)$copiedBlob->id));
        self::assertNull($externalDriveBlobsService->findBlob((int)$copiedBlob->id));
        self::assertFalse($externalDriveBlobsService->purgeBlob((int)$copiedBlob->id), 'gone is fine');

        // K8: the space with its blobs
        $eraseAnswer = $this->asSystem(fn () => static::getDriveServiceClient()->requestJson('POST', '/system/spaces/' . (int)$driveSpace->id . '/erase', [], null, '*'));
        self::assertSame((int)$driveSpace->id, (int)$eraseAnswer->get('driveSpaceId'));
        self::assertNull($externalDriveBlobsService->findSpace((int)$driveSpace->id));
        self::assertNull($externalDriveBlobsService->findBlob((int)$driveBlob->id));
    }

    protected function getExternalDriveBlobsService(): ExternalDriveBlobsService
    {
        /** @var ExternalDriveBlobsService $externalDriveBlobsService */
        $externalDriveBlobsService = DDDService::instance()->getService(ExternalDriveBlobsService::class);
        return $externalDriveBlobsService;
    }
}
