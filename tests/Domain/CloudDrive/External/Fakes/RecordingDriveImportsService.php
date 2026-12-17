<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\External\Fakes;

use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\Imports\DriveImportedFile;
use DDD\Domain\CloudDrive\Entities\Imports\DriveImportOptions;
use DDD\Domain\CloudDrive\Entities\Imports\DriveImportResult;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\DriveImportsService;
use DDD\Domain\Common\Entities\Files\Sources\FileContent;

/**
 * The drive's import in a test of a copy from a connected drive: records what the copy hands over (the bytes, their
 * facts, the options with a provider claim) and answers the written file as still in its scan, as the drive service
 * answers a write whose ingest runs after the call
 */
class RecordingDriveImportsService extends DriveImportsService
{
    /** @var FileContent[] */
    public array $importedFileContents = [];

    /** @var DriveImportOptions[] */
    public array $importOptions = [];

    public function __construct()
    {
    }

    public function importFileContentOfOrigin(FileContent $fileContent, DriveSpace $driveSpace, string $folderPath, ?DriveImportOptions $driveImportOptions = null): DriveImportResult
    {
        $this->importedFileContents[] = $fileContent;
        $this->importOptions[] = $driveImportOptions ?? new DriveImportOptions();
        $driveNode = new DriveNode();
        $driveNode->id = 900 + count($this->importedFileContents);
        $driveImportedFile = new DriveImportedFile();
        $driveImportedFile->sourceFileReference = $fileContent->fileFacts->fileReference;
        $driveImportedFile->driveNode = $driveNode;
        $driveImportedFile->path = trim($folderPath, '/') . '/' . $fileContent->fileFacts->name;
        $driveImportedFile->contentState = DriveBlob::STATE_PENDING;
        $driveImportedFile->isProviderMalwareScanClaimed = $driveImportOptions?->providerMalwareScanMaxBytes !== null;
        $driveImportResult = new DriveImportResult();
        $driveImportResult->importedFiles->add($driveImportedFile);
        return $driveImportResult;
    }

    public function getMaxImportBytes(): int
    {
        return static::DEFAULT_MAX_IMPORT_BYTES;
    }
}
