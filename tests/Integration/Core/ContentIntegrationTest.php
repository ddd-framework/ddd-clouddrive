<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Integration\Core;

use DDD\Domain\Base\Entities\StaticRegistry;
use DDD\Domain\CloudDrive\Entities\Content\DriveContentGrant;
use DDD\Domain\CloudDrive\Entities\Contexts\DriveScopeGrant;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Renditions\DriveOfficeRendition;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceBadRequestException;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceForbiddenException;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceNotFoundException;
use DDD\Domain\CloudDrive\Services\DriveActorNamesService;
use DDD\Domain\CloudDrive\Services\DriveBlobsService;
use DDD\Domain\CloudDrive\Services\DriveChangesService;
use DDD\Domain\CloudDrive\Services\DriveContentGrantsService;
use DDD\Domain\CloudDrive\Services\DriveContentTokensService;
use DDD\Domain\CloudDrive\Services\DriveImportsService;
use DDD\Domain\CloudDrive\Services\DriveNodesService;
use DDD\Domain\CloudDrive\Services\DriveSpacesService;
use DDD\Domain\CloudDrive\Services\DriveVersionsService;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceClient;
use DDD\Infrastructure\Services\DDDService;

/**
 * DriveContentGrantsService against the real server: E1 grants with the host's URL, E2 rendition, E3 delivery (the
 * token answer), C16 cards with host URLs, I14 restore grants; the refusals (404 without a grant, 403 WRITE with READ
 * only).
 */
class ContentIntegrationTest extends DriveCoreIntegrationTestCase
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
        static::getDriveContentTokensService()->setSecret(str_repeat('k', 32));
    }

    protected function tearDown(): void
    {
        static::getDriveContentTokensService()->setSecret(null);
        foreach (static::PACKAGE_SERVICES as $serviceClass) {
            unset(StaticRegistry::$frameworkToAppClassNames[$serviceClass]);
        }
        parent::tearDown();
    }

    public function testGrantsDeliveryCardsAndRendition(): void
    {
        $driveSpace = $this->createSpace('content');
        $driveContentGrantsService = static::getDriveContentGrantsService();
        $content = static::uniqueContent('content');
        $driveNode = $this->asWriterOf($driveSpace, fn() => static::getDriveVersionsService()->writeFileContent($driveSpace, 'docs/c.md', $content, 'text/markdown'))->driveNode;
        $this->assertInstanceOf(DriveNode::class, $driveNode);
        $contentUrlPrefix = static::getDriveContentTokensService()->getContentUrlPrefix() . '/';

        // E1: the facts from the service, the URL minted here for the checked version
        $driveContentGrant = $this->asWriterOf($driveSpace, fn() => $driveContentGrantsService->createContentGrant($driveNode, DriveContentGrant::PURPOSE_INLINE), DriveScopeGrant::RIGHT_READ);
        $this->assertSame('c.md', $driveContentGrant->fileName);
        $this->assertSame(strlen($content), $driveContentGrant->sizeBytes);
        $this->assertSame((int)$driveNode->currentVersionId, (int)$driveContentGrant->driveFileVersionId);
        $this->assertStringStartsWith($contentUrlPrefix, $driveContentGrant->url);
        $driveContentToken = static::getDriveContentTokensService()->readToken(substr($driveContentGrant->url, strlen($contentUrlPrefix)));
        $this->assertSame((int)$driveNode->currentVersionId, $driveContentToken?->driveFileVersionId);

        // E3: a delivery path of the service, 60 s, never a browser URL
        $driveServiceDelivery = $this->asWriterOf($driveSpace, fn() => $driveContentGrantsService->requestDelivery($driveNode), DriveScopeGrant::RIGHT_READ);
        $this->assertStringStartsWith(DriveServiceClient::CONTENT_PREFIX . '/deliveries?token=', $driveServiceDelivery->url);
        $this->assertNotNull($driveServiceDelivery->expiresAt);

        // C16: cards with host URLs; an unreadable reference is left out
        $driveFileCards = $this->asWriterOf($driveSpace, fn() => $driveContentGrantsService->findFileCards(['drive/' . (int)$driveNode->id, 'drive/999999999']), DriveScopeGrant::RIGHT_READ);
        $this->assertSame(1, $driveFileCards->count());
        $driveFileCard = $driveFileCards->first();
        $this->assertSame('/docs/c.md', '/' . ltrim($driveFileCard->path, '/'));
        $this->assertStringStartsWith($contentUrlPrefix, (string)$driveFileCard->downloadUrl);
        $this->assertStringStartsWith($contentUrlPrefix, (string)$driveFileCard->inlineUrl);

        // E2: a text file has no rendition
        $renditionAnswer = UploadsIntegrationTest::catchThrowable(fn() => $this->asWriterOf($driveSpace, fn() => $driveContentGrantsService->findRendition($driveNode), DriveScopeGrant::RIGHT_READ));
        $this->assertTrue(
            $renditionAnswer instanceof DriveServiceBadRequestException || $renditionAnswer === null,
            'E2 answers a refusal or a state: ' . ($renditionAnswer?->getMessage() ?? '')
        );
        $driveOfficeRendition = $renditionAnswer === null ? $this->asWriterOf($driveSpace, fn() => $driveContentGrantsService->findRendition($driveNode)) : null;
        if ($driveOfficeRendition !== null) {
            $this->assertNotSame(DriveOfficeRendition::STATE_READY, $driveOfficeRendition->state);
        }
    }

    public function testRestoreGrantOfAWorkingCopy(): void
    {
        $driveSpace = $this->createSpace('content-restore');
        $content = static::uniqueContent('restore');
        $driveNode = $this->asWriterOf($driveSpace, fn() => static::getDriveVersionsService()->writeFileContent($driveSpace, 'r.txt', $content))->driveNode;
        $driveFileVersion = $this->asWriterOf($driveSpace, fn() => static::getDriveVersionsService()->find((int)$driveNode?->currentVersionId));
        $driveWorkingCopy = $this->asWriterOf($driveSpace, fn() => static::getDriveWorkingCopiesService()->findOrCreateWorkingCopy($driveSpace, 'restore'));
        $driveRestoreGrant = $this->asWriterOf($driveSpace, fn() => static::getDriveContentGrantsService()->createWorkspaceRestoreGrant($driveWorkingCopy, (int)$driveFileVersion?->driveBlobId, 'r.txt'));
        $this->assertSame((int)$driveFileVersion?->driveBlobId, $driveRestoreGrant->driveBlobId);
        $this->assertSame('r.txt', $driveRestoreGrant->fileName);
        $this->assertStringStartsWith((string)static::getDriveServiceClient()->buildRunnerUrl(DriveServiceClient::CONTENT_PREFIX . '/workingCopies/blobs/'), $driveRestoreGrant->url);
        $this->assertNotEmpty($driveRestoreGrant->workingCopyToken);
        $this->assertInstanceOf(DriveServiceNotFoundException::class, UploadsIntegrationTest::catchThrowable(
            fn() => $this->asWriterOf($driveSpace, fn() => static::getDriveContentGrantsService()->createWorkspaceRestoreGrant($driveWorkingCopy, 999999999, 'x.txt'))
        ));
    }

    /** I14B: the grants of many blobs in one call; an unknown blob gets none */
    public function testRestoreGrantsOfManyBlobsInOneCall(): void
    {
        $driveSpace = $this->createSpace('content-restore-batch');
        $driveBlobIds = [];
        foreach (['a.txt', 'b.txt', 'c.txt'] as $fileName) {
            $driveNode = $this->asWriterOf($driveSpace, fn() => static::getDriveVersionsService()->writeFileContent($driveSpace, $fileName, static::uniqueContent($fileName)))->driveNode;
            $driveBlobIds[] = (int)$this->asWriterOf($driveSpace, fn() => static::getDriveVersionsService()->find((int)$driveNode?->currentVersionId))?->driveBlobId;
        }
        $driveWorkingCopy = $this->asWriterOf($driveSpace, fn() => static::getDriveWorkingCopiesService()->findOrCreateWorkingCopy($driveSpace, 'restore-batch'));
        $driveRestoreGrants = $this->asWriterOf($driveSpace, fn() => static::getDriveContentGrantsService()->createWorkspaceRestoreGrants($driveWorkingCopy, [...$driveBlobIds, 999999999]));
        $this->assertSame(3, $driveRestoreGrants->count());
        foreach ($driveBlobIds as $driveBlobId) {
            $driveRestoreGrant = $driveRestoreGrants->findByDriveBlobId($driveBlobId);
            $this->assertNotNull($driveRestoreGrant);
            $this->assertStringStartsWith((string)static::getDriveServiceClient()->buildRunnerUrl(DriveServiceClient::CONTENT_PREFIX . '/workingCopies/blobs/'), $driveRestoreGrant->url);
            $this->assertNotEmpty($driveRestoreGrant->workingCopyToken);
        }
        $this->assertNull($driveRestoreGrants->findByDriveBlobId(999999999));
    }

    public function testRefusalsWithoutGrantAndWithoutWriteRight(): void
    {
        $driveSpace = $this->createSpace('content-rights');
        $otherSpace = $this->createSpace('content-rights-other');
        $driveNode = $this->asWriterOf($driveSpace, fn() => static::getDriveVersionsService()->writeFileContent($driveSpace, 'x.txt', static::uniqueContent('x')))->driveNode;
        $driveContentGrantsService = static::getDriveContentGrantsService();
        $this->assertInstanceOf(DriveServiceNotFoundException::class, UploadsIntegrationTest::catchThrowable(
            fn() => $this->asWriterOf($otherSpace, fn() => $driveContentGrantsService->createContentGrant($driveNode))
        ));
        $this->assertInstanceOf(DriveServiceNotFoundException::class, UploadsIntegrationTest::catchThrowable(
            fn() => $this->asWriterOf($otherSpace, fn() => $driveContentGrantsService->requestDelivery($driveNode))
        ));
        $this->assertSame(0, $this->asWriterOf($otherSpace, fn() => $driveContentGrantsService->findFileCards(['drive/' . (int)$driveNode?->id]))->count());
        // a restore grant needs WRITE on the working copy's space
        $driveWorkingCopy = $this->asWriterOf($driveSpace, fn() => static::getDriveWorkingCopiesService()->findOrCreateWorkingCopy($driveSpace, 'rights'));
        $refusal = UploadsIntegrationTest::catchThrowable(
            fn() => $this->asWriterOf($driveSpace, fn() => $driveContentGrantsService->createWorkspaceRestoreGrant($driveWorkingCopy, 1, 'x.txt'), DriveScopeGrant::RIGHT_READ)
        );
        $this->assertTrue($refusal instanceof DriveServiceForbiddenException || $refusal instanceof DriveServiceNotFoundException, (string)$refusal?->getMessage());
    }

    public static function getDriveContentGrantsService(): DriveContentGrantsService
    {
        /** @var DriveContentGrantsService $driveContentGrantsService */
        $driveContentGrantsService = DDDService::instance()->getService(DriveContentGrantsService::class);
        return $driveContentGrantsService;
    }

    public static function getDriveContentTokensService(): DriveContentTokensService
    {
        /** @var DriveContentTokensService $driveContentTokensService */
        $driveContentTokensService = DDDService::instance()->getService(DriveContentTokensService::class);
        return $driveContentTokensService;
    }

    public static function getDriveVersionsService(): DriveVersionsService
    {
        /** @var DriveVersionsService $driveVersionsService */
        $driveVersionsService = DDDService::instance()->getService(DriveVersionsService::class);
        return $driveVersionsService;
    }
}
