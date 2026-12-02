<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Integration\Core;

use DDD\Domain\Base\Entities\StaticRegistry;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\Contexts\DriveScopeGrant;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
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
use DDD\Infrastructure\Services\DDDService;

/**
 * DriveVersionsService against the real server: F1/F3/F5 through writeFileContent, D1 history with names, D5
 * versions by id with their blob state, D4 bytes, D2 restore, D3 rescan, and the refusals (404 without a grant,
 * 403 WRITE with READ only).
 */
class VersionsIntegrationTest extends DriveCoreIntegrationTestCase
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
    }

    protected function tearDown(): void
    {
        foreach (static::PACKAGE_SERVICES as $serviceClass) {
            unset(StaticRegistry::$frameworkToAppClassNames[$serviceClass]);
        }
        parent::tearDown();
    }

    public function testWriteReadHistoryRestoreAndRescan(): void
    {
        $driveSpace = $this->createSpace('versions');
        $driveVersionsService = static::getDriveVersionsService();
        $firstContent = static::uniqueContent('first');
        $secondContent = static::uniqueContent('second');
        $firstResult = $this->asWriterOf($driveSpace, fn() => $driveVersionsService->writeFileContent($driveSpace, 'notes/a.md', $firstContent, 'text/markdown', 'v1'));
        $this->assertFalse($firstResult->isConflict);
        $this->assertTrue($firstResult->isNewFile);
        $driveNode = $firstResult->driveNode;
        $this->assertInstanceOf(DriveNode::class, $driveNode);
        $this->assertSame('a.md', $driveNode->name);
        $secondResult = $this->asWriterOf($driveSpace, fn() => $driveVersionsService->writeFileContent($driveSpace, 'notes/a.md', $secondContent, 'text/markdown', 'v2'));
        $this->assertSame((int)$driveNode->id, (int)$secondResult->driveNode?->id, 'the same file gets a new version');
        $this->assertSame(2, (int)$secondResult->driveFileVersion?->versionNumber);
        $driveNode = $secondResult->driveNode;

        // D4: the current bytes, an older version, the agent-read record, a cap below the size
        $this->assertSame($secondContent, $this->asWriterOf($driveSpace, fn() => $driveVersionsService->readVersionContent($driveNode, null, 1024, true)));
        $driveFileVersions = $this->asWriterOf($driveSpace, fn() => $driveVersionsService->findVersionsOfNode($driveNode));
        $this->assertSame([2, 1], array_map(static fn($driveFileVersion): int => (int)$driveFileVersion->versionNumber, array_values($driveFileVersions->getElements())));
        $firstVersion = array_values($driveFileVersions->getElements())[1];
        $this->assertSame($firstContent, $this->asWriterOf($driveSpace, fn() => $driveVersionsService->readVersionContent($driveNode, $firstVersion, 1024)));
        $this->assertNull($this->asWriterOf($driveSpace, fn() => $driveVersionsService->readVersionContent($driveNode, null, 4)));

        // D5: states by id, filtered by space; find() through the remote repo
        $driveFileVersionStates = $this->asWriterOf($driveSpace, fn() => $driveVersionsService->findVersionStates([(int)$firstVersion->id, (int)$driveNode->latestVersionId], (int)$driveSpace->id));
        $this->assertSame(2, $driveFileVersionStates->count());
        $this->assertSame(DriveBlob::STATE_RELEASED, $driveFileVersionStates->findByVersionId((int)$firstVersion->id)?->blobState);
        $this->assertSame(0, $this->asWriterOf($driveSpace, fn() => $driveVersionsService->findVersionStates([(int)$firstVersion->id], (int)$driveSpace->id + 100000))->count());
        $this->assertSame((int)$firstVersion->id, (int)$this->asWriterOf($driveSpace, fn() => $driveVersionsService->find((int)$firstVersion->id, false))?->id);
        $this->assertSame((int)$driveNode->currentVersionId, (int)$this->asWriterOf($driveSpace, fn() => $driveVersionsService->findReleasedCurrentVersion($driveNode))?->id);
        $this->assertSame(1, (int)$this->asWriterOf($driveSpace, fn() => $driveVersionsService->findPreviousVersion(array_values($driveFileVersions->getElements())[0]))?->versionNumber);

        // D1: the history with the author's principal key and the restore marks
        $driveFileVersionListItems = $this->asWriterOf($driveSpace, fn() => $driveVersionsService->buildVersionListItems($driveNode));
        $this->assertSame(2, $driveFileVersionListItems->count());
        $listItems = array_values($driveFileVersionListItems->getElements());
        $this->assertTrue($listItems[0]->isLatest);
        $this->assertTrue($listItems[1]->isRestorable);
        $this->assertSame(self::WRITER_PRINCIPAL_KEY, $listItems[0]->authorPrincipalKey);

        // D2: restore v1 → v3 with v1's bytes
        $restoreResult = $this->asWriterOf($driveSpace, fn() => $driveVersionsService->restoreVersion($driveNode, $firstVersion));
        $this->assertFalse($restoreResult->isConflict);
        $this->assertSame(3, (int)$restoreResult->driveFileVersion?->versionNumber);
        $this->assertSame($firstContent, $this->asWriterOf($driveSpace, fn() => $driveVersionsService->readVersionContent((int)$driveNode->id, null, 1024)));

        // D3: a rescan answers the blob's state
        $this->assertSame(DriveBlob::STATE_RELEASED, $this->asWriterOf($driveSpace, fn() => $driveVersionsService->rescanVersion($firstVersion)));
    }

    public function testRefusalsWithoutGrantAndWithoutWriteRight(): void
    {
        $driveSpace = $this->createSpace('versions-rights');
        $otherSpace = $this->createSpace('versions-other');
        $driveVersionsService = static::getDriveVersionsService();
        $driveNode = $this->asWriterOf($driveSpace, fn() => $driveVersionsService->writeFileContent($driveSpace, 'b.txt', static::uniqueContent('b')))->driveNode;
        $this->assertInstanceOf(DriveNode::class, $driveNode);
        $latestVersionId = (int)$driveNode->latestVersionId;

        // a grant on another space only: the file does not exist for the caller
        $this->assertNotFound(fn() => $this->asWriterOf($otherSpace, fn() => $driveVersionsService->findVersionListItems($driveNode)));
        $this->assertNull($this->asWriterOf($otherSpace, fn() => $driveVersionsService->readVersionContent($driveNode, null, 1024)));
        $this->assertSame(0, $this->asWriterOf($otherSpace, fn() => $driveVersionsService->findVersionStates([$latestVersionId]))->count());

        // READ only: reading works, writing is 403
        $this->assertSame(1, $this->asWriterOf($driveSpace, fn() => $driveVersionsService->findVersionListItems($driveNode), DriveScopeGrant::RIGHT_READ)->count());
        $this->assertForbidden(fn() => $this->asWriterOf($driveSpace, fn() => $driveVersionsService->rescanVersion($latestVersionId), DriveScopeGrant::RIGHT_READ));
        $this->assertForbidden(fn() => $this->asWriterOf($driveSpace, fn() => $driveVersionsService->writeFileContent($driveSpace, 'c.txt', 'c'), DriveScopeGrant::RIGHT_READ));
    }

    protected function assertNotFound(callable $callback): void
    {
        $this->expectExceptionOnce(DriveServiceNotFoundException::class, $callback);
    }

    protected function assertForbidden(callable $callback): void
    {
        $this->expectExceptionOnce(DriveServiceForbiddenException::class, $callback);
    }

    /** Runs `$callback` and asserts it threw `$exceptionClass` (several refusals in one test) */
    protected function expectExceptionOnce(string $exceptionClass, callable $callback): void
    {
        $thrownClass = null;
        try {
            $callback();
        } catch (\Throwable $throwable) {
            $thrownClass = $throwable::class;
        }
        $this->assertSame($exceptionClass, $thrownClass);
    }

    public static function getDriveVersionsService(): DriveVersionsService
    {
        /** @var DriveVersionsService $driveVersionsService */
        $driveVersionsService = DDDService::instance()->getService(DriveVersionsService::class);
        return $driveVersionsService;
    }
}
