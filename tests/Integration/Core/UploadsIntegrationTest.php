<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Integration\Core;

use DDD\Domain\Base\Entities\StaticRegistry;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\Contexts\DriveScopeGrant;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Renditions\DriveOfficeRendition;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\Uploads\DriveUploadRequest;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileWrite;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveStagedChange;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveStagedChanges;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceBadRequestException;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceConflictException;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceForbiddenException;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceNotFoundException;
use DDD\Domain\CloudDrive\Services\DriveActorNamesService;
use DDD\Domain\CloudDrive\Services\DriveBlobsService;
use DDD\Domain\CloudDrive\Services\DriveChangesService;
use DDD\Domain\CloudDrive\Services\DriveContentGrantsService;
use DDD\Domain\CloudDrive\Services\DriveImportsService;
use DDD\Domain\CloudDrive\Services\DriveNodesService;
use DDD\Domain\CloudDrive\Services\DriveSpacesService;
use DDD\Domain\CloudDrive\Services\DriveVersionsService;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceClient;
use DDD\Infrastructure\Services\DDDService;
use Throwable;

/**
 * DriveBlobsService against the real server: F1–F8 for a drive space (single PUT and parts), I18 for a working copy's
 * staged blob, and the SYSTEM routes of an EXTERNAL space (K9–K17); the refusals (404 without a grant, 403 WRITE
 * with READ only).
 */
class UploadsIntegrationTest extends DriveCoreIntegrationTestCase
{
    /** @var string[] Services a host overrides at the same path: the package's own are tested here */
    public const array PACKAGE_SERVICES = [
        DriveActorNamesService::class, DriveNodesService::class, DriveChangesService::class, DriveSpacesService::class,
        DriveVersionsService::class, DriveBlobsService::class, DriveContentGrantsService::class, DriveImportsService::class,
    ];

    protected function setUp(): void
    {
        foreach (static::PACKAGE_SERVICES as $serviceClass) {
            StaticRegistry::$frameworkToAppClassNames[$serviceClass] = $serviceClass;
        }
        parent::setUp();
        static::getDriveBlobsService()->reset();
    }

    protected function tearDown(): void
    {
        foreach (static::PACKAGE_SERVICES as $serviceClass) {
            unset(StaticRegistry::$frameworkToAppClassNames[$serviceClass]);
        }
        parent::tearDown();
    }

    public function testSinglePutWriteKnownContentCopyAndCancel(): void
    {
        $driveSpace = $this->createSpace('uploads');
        $targetSpace = $this->createSpace('uploads-target');
        $driveBlobsService = static::getDriveBlobsService();
        $content = static::uniqueContent('upload');

        // F1 + F3 (through a host route's writeUploadContent: the reservation kept in this process) + F5
        $driveUploadReservation = $this->asWriterOf($driveSpace, fn() => $driveBlobsService->reserveUpload($driveSpace, static::buildUploadRequest($content, 'u.txt')));
        $this->assertFalse($driveUploadReservation->isContentKnown);
        $this->assertNotEmpty($driveUploadReservation->uploadToken);
        $this->asWriterOf($driveSpace, fn() => $driveBlobsService->writeUploadContent($driveUploadReservation->driveBlobId, $content, strlen($content)));
        $rootNode = $this->asWriterOf($driveSpace, fn() => static::getDriveNodesService()->findRootNode($driveSpace));
        $driveFileWrite = new DriveFileWrite();
        $driveFileWrite->driveBlobId = $driveUploadReservation->driveBlobId;
        $driveFileWrite->comment = 'first';
        $driveFileWriteResult = $this->asWriterOf($driveSpace, fn() => static::getDriveVersionsService()->writeFile($driveSpace, $rootNode, 'u.txt', $driveFileWrite, 10));
        $driveNode = $driveFileWriteResult->driveNode;
        $this->assertInstanceOf(DriveNode::class, $driveNode);
        $this->assertTrue($driveFileWriteResult->isNewFile);

        // K10 (find, SYSTEM) and F6: the released blob by its hash
        $driveBlob = $this->asWriterOf($driveSpace, fn() => $driveBlobsService->find($driveUploadReservation->driveBlobId));
        $this->assertSame(DriveBlob::STATE_RELEASED, $driveBlob?->state);
        $releasedBlob = $this->asWriterOf($driveSpace, fn() => $driveBlobsService->findReleasedBlobBySha256((int)$driveSpace->id, hash('sha256', $content)));
        $this->assertSame($driveUploadReservation->driveBlobId, (int)$releasedBlob?->id);
        $this->assertNull($this->asWriterOf($driveSpace, fn() => $driveBlobsService->findReleasedBlobBySha256((int)$driveSpace->id, hash('sha256', 'nothing'))));

        // F1 again with the same hash: the content is known, nothing to send
        $knownReservation = $this->asWriterOf($driveSpace, fn() => $driveBlobsService->reserveUpload($driveSpace, static::buildUploadRequest($content, 'again.txt')));
        $this->assertTrue($knownReservation->isContentKnown);

        // a lost compare and swap on F5: isConflict
        $secondContent = static::uniqueContent('second');
        $secondReservation = $this->asWriterOf($driveSpace, fn() => $driveBlobsService->reserveUpload($driveSpace, static::buildUploadRequest($secondContent, 'u.txt')));
        $this->asWriterOf($driveSpace, fn() => $driveBlobsService->sendContent($secondReservation, $secondContent));
        $staleWrite = new DriveFileWrite();
        $staleWrite->driveBlobId = $secondReservation->driveBlobId;
        $staleWrite->expectedLatestVersionId = (int)$driveNode->latestVersionId + 1000;
        $staleResult = $this->asWriterOf($driveSpace, fn() => static::getDriveVersionsService()->writeFile($driveSpace, $rootNode, 'u.txt', $staleWrite));
        $this->assertTrue($staleResult->isConflict);

        // F7: a copy Drive → Drive into a path of the target
        $copyResult = $this->asWriterOf(
            $driveSpace,
            fn() => $driveBlobsService->copyFileIntoSpace($targetSpace, $driveNode, null, null, 'copies', 'u-copy.txt', 'copied', null, null, 10),
            DriveScopeGrant::RIGHT_WRITE,
            $targetSpace
        );
        $this->assertFalse($copyResult->isConflict);
        $this->assertSame('u-copy.txt', $copyResult->driveNode?->name);
        $this->assertSame((int)$targetSpace->id, (int)$copyResult->driveNode?->driveSpaceId);
        $this->assertSame($content, $this->asWriterOf($targetSpace, fn() => static::getDriveVersionsService()->readVersionContent($copyResult->driveNode, null, 1024)));

        // F8: an open upload given up
        $cancelContent = static::uniqueContent('cancel');
        $cancelReservation = $this->asWriterOf($driveSpace, fn() => $driveBlobsService->reserveUpload($driveSpace, static::buildUploadRequest($cancelContent, 'c.txt')));
        $this->assertSame(strlen($cancelContent), $this->asWriterOf($driveSpace, fn() => $driveBlobsService->cancelUpload($cancelReservation->driveBlobId)));
        $this->assertSame(DriveBlob::STATE_FAILED, $this->asSystem(fn() => $driveBlobsService->find($cancelReservation->driveBlobId))?->state);
    }

    public function testMultipartUploadThroughF2AndF4(): void
    {
        $driveSpace = $this->createSpace('uploads-parts');
        $driveBlobsService = static::getDriveBlobsService();
        $content = str_repeat('p', 16 * 1024 * 1024) . bin2hex(random_bytes(8));
        $driveUploadReservation = $this->asWriterOf($driveSpace, fn() => $driveBlobsService->reserveUpload($driveSpace, static::buildUploadRequest($content, 'big.bin')));
        $this->assertTrue($driveUploadReservation->isMultipart);
        $this->assertSame(2, $driveUploadReservation->partCount);
        $firstPartRange = DriveBlobsService::buildPartRanges(strlen($content), $driveUploadReservation->partSizeBytes)->first();
        // part 1 now, then a resume (F2) that reports it and sends only part 2
        $this->asWriterOf($driveSpace, fn() => $driveBlobsService->sendUploadPart($driveUploadReservation, 1, substr($content, $firstPartRange->offset, $firstPartRange->length), $firstPartRange->length));
        $resumedReservation = $this->asWriterOf($driveSpace, fn() => $driveBlobsService->findUploadParts($driveUploadReservation->driveBlobId));
        $this->assertSame([1], $resumedReservation->uploadedPartNumbers);
        $this->asWriterOf($driveSpace, fn() => $driveBlobsService->sendContent($resumedReservation, $content));
        $driveFileWriteResult = $this->asWriterOf($driveSpace, fn() => static::getDriveVersionsService()->completeUploadIntoFile($driveUploadReservation->driveBlobId, null, 'big', 'big.bin', null, null, false, null, 30));
        $this->assertSame(strlen($content), (int)$driveFileWriteResult->driveNode?->sizeBytes);
    }

    public function testStagedBlobOfAWorkingCopyCompletesThroughI18(): void
    {
        $driveSpace = $this->createSpace('uploads-staged');
        $content = static::uniqueContent('staged');
        $driveBlob = $this->asWriterOf($driveSpace, function () use ($driveSpace, $content): DriveBlob {
            $driveWorkingCopiesService = static::getDriveWorkingCopiesService();
            $driveWorkingCopy = $driveWorkingCopiesService->findOrCreateWorkingCopy($driveSpace, 'staged');
            $driveStagedChange = new DriveStagedChange();
            $driveStagedChange->path = 's.txt';
            $driveStagedChange->changeKind = 'ADDED';
            $driveStagedChange->sha256 = hash('sha256', $content);
            $driveStagedChange->sizeBytes = strlen($content);
            $driveStagedChange->contentType = 'text/plain';
            $driveStagedChanges = new DriveStagedChanges();
            $driveStagedChanges->add($driveStagedChange);
            $driveStagedBlobUpload = $driveWorkingCopiesService->stageChanges($driveWorkingCopy, $driveStagedChanges)->first()?->stagedBlob;
            $this->assertNotNull($driveStagedBlobUpload);
            $driveWorkingCopiesService->putStagedBlob($driveStagedBlobUpload, $content);
            return static::getDriveBlobsService()->completeUpload($driveStagedBlobUpload->driveBlobId, DriveBlob::STATE_STAGED, $driveStagedBlobUpload->workingCopyToken);
        });
        $this->assertSame(DriveBlob::STATE_STAGED, $driveBlob->state);
        $this->assertSame(strlen($content), (int)$driveBlob->sizeBytes);
    }

    public function testExternalSpaceBlobRoutes(): void
    {
        $externalSpace = $this->createExternalSpace();
        $targetSpace = $this->createSpace('uploads-from-external');
        $driveBlobsService = static::getDriveBlobsService();
        $content = static::uniqueContent('external');

        // K9 (reserveUpload of an EXTERNAL space), K17 (F2 refused, the fallback), F3, K11
        $driveUploadReservation = $this->asSystem(fn() => $driveBlobsService->reserveUpload($externalSpace, static::buildUploadRequest($content, 'ext.txt')));
        $driveBlobsService->reset();
        $resumedReservation = $this->asSystem(fn() => $driveBlobsService->findUploadParts($driveUploadReservation->driveBlobId));
        $this->assertNotEmpty($resumedReservation->uploadToken);
        $driveBlobsService->sendContent($resumedReservation, $content);
        $ingestedBlob = $this->asSystem(fn() => $driveBlobsService->ingestBlob($driveUploadReservation->driveBlobId, 'ext.txt', 10));
        $this->assertSame(DriveBlob::STATE_RELEASED, $ingestedBlob->state);

        // K10, K12 whole and streamed, K13, K14 (a text file has no rendition)
        $this->assertSame(DriveBlob::STATE_RELEASED, $this->asSystem(fn() => $driveBlobsService->find($driveUploadReservation->driveBlobId))?->state);
        $this->assertSame($content, $driveBlobsService->readBlobContent($driveUploadReservation->driveBlobId, 1024));
        $streamedResponse = $driveBlobsService->openBlobContentStream($driveUploadReservation->driveBlobId);
        $this->assertSame($content, $streamedResponse->getContent());
        $driveServiceDelivery = $driveBlobsService->createBlobDelivery($driveUploadReservation->driveBlobId, 'ext.txt');
        $this->assertStringStartsWith(DriveServiceClient::CONTENT_PREFIX . '/deliveries?token=', $driveServiceDelivery->url);
        $this->assertNotNull($driveServiceDelivery->expiresAt);
        $renditionRefusal = static::catchThrowable(fn() => $driveBlobsService->requestRenditionOfBlob($driveUploadReservation->driveBlobId, 'ext.txt'));
        $this->assertInstanceOf(DriveServiceBadRequestException::class, $renditionRefusal, 'a text file has no rendition');

        // K15 into a drive space, finished by F5 as a writer; K16 refused while used, then the source purged
        $copiedBlob = $driveBlobsService->copyBlobIntoSpace($driveUploadReservation->driveBlobId, $targetSpace);
        $this->assertSame((int)$targetSpace->id, (int)$copiedBlob->driveSpaceId);
        $writeResult = $this->asWriterOf($targetSpace, fn() => static::getDriveVersionsService()->completeUploadIntoFile((int)$copiedBlob->id, null, null, 'from-external.txt', null, null, false, null, 10));
        $this->assertSame('from-external.txt', $writeResult->driveNode?->name);
        $this->assertInstanceOf(DriveServiceConflictException::class, static::catchThrowable(fn() => $driveBlobsService->purgeBlob((int)$copiedBlob->id)));
        $driveBlobsService->purgeBlob($driveUploadReservation->driveBlobId);
        $this->assertNull($this->asSystem(fn() => $driveBlobsService->find($driveUploadReservation->driveBlobId)));
        $this->assertTrue(class_exists(DriveOfficeRendition::class));
    }

    public function testRefusalsWithoutGrantAndWithoutWriteRight(): void
    {
        $driveSpace = $this->createSpace('uploads-rights');
        $otherSpace = $this->createSpace('uploads-rights-other');
        $driveBlobsService = static::getDriveBlobsService();
        $content = static::uniqueContent('rights');
        $driveUploadReservation = $this->asWriterOf($driveSpace, fn() => $driveBlobsService->reserveUpload($driveSpace, static::buildUploadRequest($content, 'r.txt')));

        // no grant on the space: 404 for the space and for its blob
        $this->assertInstanceOf(DriveServiceNotFoundException::class, static::catchThrowable(
            fn() => $this->asWriterOf($otherSpace, fn() => $driveBlobsService->reserveUpload($driveSpace, static::buildUploadRequest($content, 'r.txt')))
        ));
        $this->assertInstanceOf(DriveServiceNotFoundException::class, static::catchThrowable(
            fn() => $this->asWriterOf($otherSpace, fn() => $driveBlobsService->cancelUpload($driveUploadReservation->driveBlobId))
        ));
        // READ only: 403 for a reservation and for a cancel
        $this->assertInstanceOf(DriveServiceForbiddenException::class, static::catchThrowable(
            fn() => $this->asWriterOf($driveSpace, fn() => $driveBlobsService->reserveUpload($driveSpace, static::buildUploadRequest($content, 'r.txt')), DriveScopeGrant::RIGHT_READ)
        ));
        $this->assertInstanceOf(DriveServiceForbiddenException::class, static::catchThrowable(
            fn() => $this->asWriterOf($driveSpace, fn() => $driveBlobsService->cancelUpload($driveUploadReservation->driveBlobId), DriveScopeGrant::RIGHT_READ)
        ));
    }

    /** An EXTERNAL space (K1 as SYSTEM, space kind `externalDrive`) */
    protected function createExternalSpace(): DriveSpace
    {
        $spaceKey = static::uniqueKey('external');
        /** @var DriveSpace $driveSpace */
        $driveSpace = $this->asSystem(fn() => static::getDriveServiceClient()->requestJson('PUT', '/system/spaces/keys/' . rawurlencode($spaceKey), [], [
            'spaceKind' => DriveSpace::EXTERNAL_SPACE_KIND, 'audience' => 'INTERNAL', 'title' => 'External ' . $spaceKey, 'scopeKeys' => [],
        ], DriveServiceClient::OPERATION_KEY_AUTO))->hydrate('driveSpace', DriveSpace::class);
        $this->assertTrue($driveSpace->isExternal());
        return $driveSpace;
    }

    public static function buildUploadRequest(string $content, string $fileName): DriveUploadRequest
    {
        $driveUploadRequest = new DriveUploadRequest();
        $driveUploadRequest->sizeBytes = strlen($content);
        $driveUploadRequest->contentType = 'text/plain';
        $driveUploadRequest->sha256 = hash('sha256', $content);
        $driveUploadRequest->fileName = $fileName;
        return $driveUploadRequest;
    }

    /** The throwable `$callback` threw; null when it returned */
    public static function catchThrowable(callable $callback): ?Throwable
    {
        try {
            $callback();
        } catch (Throwable $throwable) {
            return $throwable;
        }
        return null;
    }

    public static function getDriveBlobsService(): DriveBlobsService
    {
        /** @var DriveBlobsService $driveBlobsService */
        $driveBlobsService = DDDService::instance()->getService(DriveBlobsService::class);
        return $driveBlobsService;
    }

    public static function getDriveVersionsService(): DriveVersionsService
    {
        /** @var DriveVersionsService $driveVersionsService */
        $driveVersionsService = DDDService::instance()->getService(DriveVersionsService::class);
        return $driveVersionsService;
    }

    public static function getDriveNodesService(): DriveNodesService
    {
        /** @var DriveNodesService $driveNodesService */
        $driveNodesService = DDDService::instance()->getService(DriveNodesService::class);
        return $driveNodesService;
    }
}
