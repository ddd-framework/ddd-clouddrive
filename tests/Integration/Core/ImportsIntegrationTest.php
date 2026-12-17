<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Integration\Core;

use DDD\Domain\Base\Entities\StaticRegistry;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\Contexts\DriveScopeGrant;
use DDD\Domain\CloudDrive\Entities\Imports\DriveImportOptions;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Settings\DriveServiceSettings;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\DriveServiceSettingsService;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileVersion;
use DDD\Domain\CloudDrive\Services\DriveActorNamesService;
use DDD\Domain\CloudDrive\Services\DriveBlobsService;
use DDD\Domain\CloudDrive\Services\DriveChangesService;
use DDD\Domain\CloudDrive\Services\DriveContentGrantsService;
use DDD\Domain\CloudDrive\Services\DriveImportsService;
use DDD\Domain\CloudDrive\Services\DriveNodesService;
use DDD\Domain\CloudDrive\Services\DriveSpacesService;
use DDD\Domain\CloudDrive\Services\DriveVersionsService;
use DDD\Domain\Common\Entities\Files\Sources\FileAudience;
use DDD\Domain\Common\Entities\Files\Sources\FileContent;
use DDD\Domain\Common\Entities\Files\Sources\FileFacts;
use DDD\Domain\Common\Entities\Files\Sources\FileReference;
use DDD\Infrastructure\Exceptions\ForbiddenException;
use DDD\Infrastructure\Services\DDDService;

/**
 * DriveImportsService against the real server: bytes the host holds copied into a folder (F1, F3, F5 with the import
 * fields, D5 for the content state), a second copy as a new version, the typed origin on the version; the refusal
 * without the write right.
 */
class ImportsIntegrationTest extends DriveCoreIntegrationTestCase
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

    public function testImportOfHeldBytesWritesAnImportedFile(): void
    {
        $driveSpace = $this->createSpace('imports');
        $driveImportsService = static::getDriveImportsService();
        $driveImportOptions = new DriveImportOptions();
        $driveImportOptions->scanWaitSeconds = 10;
        $driveImportOptions->importProvider = null;
        $content = static::uniqueContent('imported');
        $driveImportResult = $this->asWriterOf($driveSpace, fn() => $driveImportsService->importFileContentOfOrigin(static::buildFileContent('report.txt', $content), $driveSpace, 'imports/in', $driveImportOptions));
        $this->assertSame([], $driveImportResult->refusedLines);
        $this->assertSame(1, $driveImportResult->importedFiles->count());
        $driveImportedFile = $driveImportResult->importedFiles->first();
        $this->assertSame(DriveBlob::STATE_RELEASED, $driveImportedFile->contentState);
        $this->assertSame('/imports/in/report.txt', '/' . ltrim($driveImportedFile->path, '/'));
        $driveNode = $driveImportedFile->driveNode;
        $this->assertInstanceOf(DriveNode::class, $driveNode);

        // the version carries the typed origin of the copy
        $driveFileVersion = $this->asWriterOf($driveSpace, fn() => static::getDriveVersionsService()->find((int)$driveNode->latestVersionId));
        $this->assertSame(DriveNode::ORIGIN_IMPORT, $driveFileVersion?->origin);
        $this->assertSame(DriveFileVersion::IMPORT_SOURCE_NAME_EXTERNAL, $driveFileVersion?->importSourceName);
        $this->assertSame('901', $driveFileVersion?->importSourceReference);
        $this->assertStringStartsWith('imported from Media library (external/901)', (string)$driveFileVersion?->comment);

        // the same name again: a new version of the same file
        $secondContent = static::uniqueContent('imported again');
        $secondResult = $this->asWriterOf($driveSpace, fn() => $driveImportsService->importFileContentOfOrigin(static::buildFileContent('report.txt', $secondContent), $driveSpace, 'imports/in', $driveImportOptions));
        $this->assertSame(1, $secondResult->importedFiles->count(), implode('; ', $secondResult->refusedLines));
        $this->assertSame((int)$driveNode->id, (int)$secondResult->importedFiles->first()->driveNode->id);
        $this->assertSame($secondContent, $this->asWriterOf($driveSpace, fn() => static::getDriveVersionsService()->readVersionContent((int)$driveNode->id, null, 1024)));
    }

    public function testACopyOfAProviderThatChecksFilesIsReleasedOnItsVerdictAndAnOlderServiceScansIt(): void
    {
        $driveSpace = $this->createSpace('imports-provider');
        $driveImportsService = static::getDriveImportsService();
        $driveImportOptions = new DriveImportOptions();
        $driveImportOptions->importAgentConnectionId = 41;
        $driveImportOptions->importProvider = 'google';
        $driveImportOptions->providerMalwareScanMaxBytes = 104857600;
        /** @var DriveServiceSettingsService $driveServiceSettingsService */
        $driveServiceSettingsService = DDDService::instance()->getService(DriveServiceSettingsService::class);
        $driveServiceSettingsService->reset();
        try {
            $this->assertNotNull($driveServiceSettingsService->findProviderScanVerdictMaxFileBytes(), 'the service announces the verdict (L2)');
            $driveImportResult = $this->asWriterOf($driveSpace, fn() => $driveImportsService->importFileContentOfOrigin(static::buildFileContent('minutes.txt', static::uniqueContent('provider copy')), $driveSpace, 'in', $driveImportOptions));
            $driveImportedFile = $driveImportResult->importedFiles->first();
            $this->assertTrue($driveImportedFile->isProviderMalwareScanClaimed);
            $this->assertSame('PROVIDER', $this->findScanVerdictOrigin($driveSpace, $driveImportedFile->driveNode), 'released on the provider\'s verdict');

            // a client pinned to an older service (no `providerScanVerdictEnabled`): no claim, the copy is scanned as before
            $driveServiceSettingsService->setSettings(new DriveServiceSettings());
            $olderResult = $this->asWriterOf($driveSpace, fn() => $driveImportsService->importFileContentOfOrigin(static::buildFileContent('minutes-older.txt', static::uniqueContent('older service copy')), $driveSpace, 'in', $driveImportOptions));
            $olderFile = $olderResult->importedFiles->first();
            $this->assertFalse($olderFile->isProviderMalwareScanClaimed);
            $this->assertNotSame('PROVIDER', $this->findScanVerdictOrigin($driveSpace, $olderFile->driveNode));
        } finally {
            $driveServiceSettingsService->reset();
        }
    }

    /** D5's `scanVerdictOrigin` of a file's newest version */
    protected function findScanVerdictOrigin(DriveSpace $driveSpace, DriveNode $driveNode): ?string
    {
        $driveFileVersionId = (int)$driveNode->latestVersionId;
        $driveFileVersionStates = $this->asWriterOf($driveSpace, fn() => static::getDriveVersionsService()->findVersionStates([$driveFileVersionId]));
        return $driveFileVersionStates->findByVersionId($driveFileVersionId)?->scanVerdictOrigin;
    }

    public function testImportWithoutWriteRightIsRefused(): void
    {
        $driveSpace = $this->createSpace('imports-rights');
        $refusal = UploadsIntegrationTest::catchThrowable(fn() => $this->asWriterOf(
            $driveSpace,
            fn() => static::getDriveImportsService()->importFileContentOfOrigin(static::buildFileContent('x.txt', 'x'), $driveSpace, 'in'),
            DriveScopeGrant::RIGHT_READ
        ));
        $this->assertInstanceOf(ForbiddenException::class, $refusal);
    }

    public static function buildFileContent(string $name, string $content): FileContent
    {
        $fileReference = new FileReference();
        // the service knows only `external` and its own file sources (contract: a host's source names are not registered there)
        $fileReference->sourceName = DriveFileVersion::IMPORT_SOURCE_NAME_EXTERNAL;
        $fileReference->id = '901';
        $fileFacts = new FileFacts();
        $fileFacts->fileReference = $fileReference;
        $fileFacts->name = $name;
        $fileFacts->contentType = 'text/plain';
        $fileFacts->sizeBytes = strlen($content);
        $fileFacts->audience = FileAudience::INTERNAL;
        $fileFacts->containerLabel = 'Media library';
        return FileContent::fromFactsAndContent($fileFacts, $content);
    }

    public static function getDriveImportsService(): DriveImportsService
    {
        /** @var DriveImportsService $driveImportsService */
        $driveImportsService = DDDService::instance()->getService(DriveImportsService::class);
        return $driveImportsService;
    }

    public static function getDriveVersionsService(): DriveVersionsService
    {
        /** @var DriveVersionsService $driveVersionsService */
        $driveVersionsService = DDDService::instance()->getService(DriveVersionsService::class);
        return $driveVersionsService;
    }
}
