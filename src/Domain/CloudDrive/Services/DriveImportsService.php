<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services;

use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\Imports\DriveImportedFile;
use DDD\Domain\CloudDrive\Entities\Imports\DriveImportOptions;
use DDD\Domain\CloudDrive\Entities\Imports\DriveImportResult;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\Uploads\DriveUploadRequest;
use DDD\Domain\CloudDrive\Entities\Uploads\DriveUploadReservation;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileWrite;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileWriteResult;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveWorkingCopy;
use DDD\Domain\CloudDrive\Entities\Contexts\DriveScopeGrant;
use DDD\Domain\CloudDrive\Services\Files\CloudDriveFileSourceService;
use DDD\Domain\Common\Entities\Files\Sources\FileContent;
use DDD\Domain\Common\Entities\Files\Sources\FileFacts;
use DDD\Domain\Common\Entities\Files\Sources\FileFlowDecision;
use DDD\Domain\Common\Entities\Files\Sources\FileFlowTarget;
use DDD\Domain\Common\Entities\Files\Sources\FileReference;
use DDD\Domain\Common\Entities\Files\Sources\FileReferences;
use DDD\Domain\Common\Services\Files\FileFlowPolicyService;
use DDD\Domain\Common\Services\Files\FileSourcesService;
use DDD\Infrastructure\Base\DateTime\DateTime;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\ForbiddenException;
use DDD\Infrastructure\Exceptions\Exception;
use DDD\Infrastructure\Exceptions\InternalErrorException;
use DDD\Infrastructure\Exceptions\NotFoundException;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;
use DDD\Infrastructure\Untrusted\RasterImageDecoder;

/**
 * Copies files of any file source into a folder of a drive space: the one way a file that is no drive file becomes
 * one (a picture of the media library for a presentation, an attachment for further work). Each file is read
 * through {@see FileSourcesService} under the caller's rights, checked by the application's flow rule
 * ({@see FileFlowPolicyService}: may a file of this audience lie in this space), and written like an upload into the
 * drive service (F1, the bytes to F3/F4, F5 with the import fields of {@see \DDD\Domain\CloudDrive\Entities\Versions\DriveFileWriteFields}):
 * a new file or a new version at its name; the service runs the ingest (hash, type from the bytes, type policy,
 * malware scan) AFTER the write: the import never waits for the scan, a written file is PENDING (shown as being checked,
 * no content for anyone) until the scan released it, and a refusal of the scan reaches the owner and the writing agent
 * later through the feed ({@see \DDD\Domain\CloudDrive\Services\Feed\DriveFeedConsumerService}). A copy from a
 * connected drive whose provider checks files itself claims the provider's verdict instead
 * ({@see DriveImportOptions::$providerMalwareScanMaxBytes}). The node carries the origin `IMPORT`, the source's trust
 * mark and an `IMPORTED` event naming where it came from. A copy, never a link: afterwards the file lives under the
 * rights of its space.
 */
class DriveImportsService extends Service
{
    /** @var string The host event of an imported file in the node's history */
    public const string EVENT_IMPORTED = 'IMPORTED';

    /** @var int At most this many files per import */
    public const int MAX_FILES_PER_IMPORT = 50;

    /** @var string[] The extension of a picture by its measured content type (after a metadata strip) */
    public const array EXTENSIONS_BY_IMAGE_CONTENT_TYPE = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
        'image/heic' => 'heic',
    ];

    /** @var array<string, string[]> Extensions that already name a format (`photo.jpeg` stays `photo.jpeg`) */
    public const array ALTERNATIVE_EXTENSIONS = [
        'jpg' => ['jpg', 'jpeg', 'jpe'],
        'heic' => ['heic', 'heif'],
    ];

    /** @var int The largest file an import reads into memory, unless `CloudDrive.settings.maxImportBytes` says otherwise */
    public const int DEFAULT_MAX_IMPORT_BYTES = 52428800;

    /**
     * @var float How long an upload INTO a connected drive waits for the drive's intake before its bytes reach the
     *     provider ({@see \DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveAdminService}); an import into
     *     one of our spaces never waits for its scan
     */
    public const float DEFAULT_SCAN_WAIT_SECONDS = 20.0;

    /** @var string[] Blob states that still wait for their ingest */
    public const array UNDECIDED_BLOB_STATES = [DriveBlob::STATE_UPLOADING, DriveBlob::STATE_STAGED, DriveBlob::STATE_PENDING];

    /**
     * Copies the files into the folder (created when missing). A file that cannot be copied is a refused line and
     * never stops the others.
     *
     * @throws BadRequestException When no file or too many are named, or the folder path leaves the space
     * @throws NotFoundException When the space does not exist for the caller
     * @throws ForbiddenException When the caller may not write the space
     * @throws InternalErrorException
     */
    public function importFiles(FileReferences $fileReferences, DriveSpace $driveSpace, string $folderPath, ?DriveImportOptions $driveImportOptions = null): DriveImportResult
    {
        $driveImportOptions ??= new DriveImportOptions();
        if ($fileReferences->count() === 0) {
            throw new BadRequestException('An import needs at least one file reference.');
        }
        if ($fileReferences->count() > static::MAX_FILES_PER_IMPORT) {
            throw new BadRequestException(sprintf('An import takes at most %d files.', static::MAX_FILES_PER_IMPORT));
        }
        $driveSpace = $this->getDriveSpacesService()->requireSpaceWithRight((int)$driveSpace->id, DriveScopeGrant::RIGHT_WRITE);
        $normalizedFolderPath = implode('/', DriveNodesService::splitPath($folderPath));
        $fileFlowTarget = $this->buildImportFlowTarget($driveSpace, $normalizedFolderPath, $driveImportOptions);
        $driveImportResult = new DriveImportResult();
        $folderNode = null;
        // the scan runs after the write: nothing waits for it here (`DriveImportOptions::$scanWaitSeconds` is ignored)
        $scanWaitEndsAt = microtime(true);
        foreach ($fileReferences->getElements() as $fileReference) {
            try {
                $fileFlowDecision = $this->decideImportOfFile($fileReference, $fileFlowTarget, $driveSpace, $driveImportOptions, $driveImportResult);
                if ($fileFlowDecision === null) {
                    continue;
                }
                // a picture whose metadata goes is decoded: Core's pixel cap refuses one with too many pixels from its
                // facts before the read; a plain copy of the bytes decodes nothing and stays uncapped
                $fileContent = $this->getFileSourcesService()->readFileContent(
                    $fileReference,
                    min($this->getMaxImportBytes(), $driveSpace->getEffectiveMaxFileSizeBytes()),
                    $fileFlowDecision->stripsMetadata ? $this->getMaxImportSourcePixels() : null
                );
                $folderNode ??= $this->getDriveNodesService()->findOrCreateFolderPath($driveSpace, $normalizedFolderPath);
                $driveImportedFile = $this->importFileContent($fileContent, $fileFlowDecision, $driveSpace, $folderNode, $scanWaitEndsAt, $driveImportOptions);
                if ($driveImportedFile === null) {
                    $driveImportResult->addRefusal($fileReference, 'not written, the file in the folder changed at the same moment; try again');
                    continue;
                }
                if (in_array($driveImportedFile->contentState, [DriveBlob::STATE_BLOCKED, DriveBlob::STATE_SCAN_FAILED, DriveBlob::STATE_FAILED], true)) {
                    $driveImportResult->addRefusal($fileReference, sprintf(
                        'copied to %s, but the drive did not release its content (%s); it cannot be read or used',
                        $driveImportedFile->path,
                        strtolower(str_replace('_', ' ', $driveImportedFile->contentState))
                    ));
                    continue;
                }
                $driveImportResult->importedFiles->add($driveImportedFile);
            } catch (NotFoundException|BadRequestException|ForbiddenException $refusal) {
                $driveImportResult->addRefusal($fileReference, $refusal->getMessage());
            }
        }
        if ($driveImportResult->hasImportedFiles()) {
            $this->requestPullOfWorkingCopies($driveSpace, $driveImportOptions->workingCopyKey);
        }
        return $driveImportResult;
    }

    /**
     * The files an import would refuse before reading any byte — the caller's write right on the space, the source's
     * read right, the application's flow rule and a consent it asks for that the options do not carry — without
     * writing anything: `refusedLines` and `refusedFileReferences` of the result, `importedFiles` stays empty. For a
     * caller that must know the refusals before it asks the owner (the agent's save into a consent mount).
     *
     * @throws BadRequestException When the folder path leaves the space
     * @throws NotFoundException When the space does not exist for the caller
     * @throws ForbiddenException When the caller may not write the space
     */
    public function findImportRefusals(FileReferences $fileReferences, DriveSpace $driveSpace, string $folderPath, ?DriveImportOptions $driveImportOptions = null): DriveImportResult
    {
        $driveImportOptions ??= new DriveImportOptions();
        $driveSpace = $this->getDriveSpacesService()->requireSpaceWithRight((int)$driveSpace->id, DriveScopeGrant::RIGHT_WRITE);
        $fileFlowTarget = $this->buildImportFlowTarget($driveSpace, implode('/', DriveNodesService::splitPath($folderPath)), $driveImportOptions);
        $driveImportResult = new DriveImportResult();
        foreach ($fileReferences->getElements() as $fileReference) {
            try {
                $this->decideImportOfFile($fileReference, $fileFlowTarget, $driveSpace, $driveImportOptions, $driveImportResult);
            } catch (NotFoundException|BadRequestException|ForbiddenException $refusal) {
                $driveImportResult->addRefusal($fileReference, $refusal->getMessage());
            }
        }
        return $driveImportResult;
    }

    /**
     * Copies ONE file whose bytes the caller already holds into the folder, with the write of {@see importFiles()}:
     * the caller's write right on the space, the flow rule on the given facts (a consent it asks for), the size cap,
     * the drive's own write (origin IMPORT, the comment and the history event name `containerLabel` and the reference
     * of the facts), ingest and scan. For content that is no registered file source — the released bytes of an
     * external drive's file, read through its connection: the reference of the facts only labels where the copy came
     * from, it is never resolved. The caller answers for who may read these bytes and that they are released.
     *
     * @throws BadRequestException When the folder path leaves the space
     * @throws NotFoundException When the space does not exist for the caller
     * @throws ForbiddenException When the caller may not write the space
     * @throws InternalErrorException
     */
    public function importFileContentOfOrigin(FileContent $fileContent, DriveSpace $driveSpace, string $folderPath, ?DriveImportOptions $driveImportOptions = null): DriveImportResult
    {
        $driveImportOptions ??= new DriveImportOptions();
        $fileFacts = $fileContent->fileFacts;
        $fileReference = $fileFacts->fileReference;
        $driveSpace = $this->getDriveSpacesService()->requireSpaceWithRight((int)$driveSpace->id, DriveScopeGrant::RIGHT_WRITE);
        $normalizedFolderPath = implode('/', DriveNodesService::splitPath($folderPath));
        $fileFlowTarget = $this->buildImportFlowTarget($driveSpace, $normalizedFolderPath, $driveImportOptions);
        $driveImportResult = new DriveImportResult();
        try {
            $fileFlowDecision = $this->decideImportOfFacts($fileFacts, $fileFlowTarget, $driveSpace, $driveImportOptions, $driveImportResult);
            if ($fileFlowDecision === null) {
                return $driveImportResult;
            }
            $maxBytes = min($this->getMaxImportBytes(), $driveSpace->getEffectiveMaxFileSizeBytes());
            if (strlen($fileContent->getContent()) > $maxBytes) {
                $driveImportResult->addRefusal($fileReference, sprintf('larger than the %d MB a copy into this space takes', intdiv($maxBytes, 1048576)));
                return $driveImportResult;
            }
            $folderNode = $this->getDriveNodesService()->findOrCreateFolderPath($driveSpace, $normalizedFolderPath);
            $scanWaitEndsAt = microtime(true);
            $driveImportedFile = $this->importFileContent($fileContent, $fileFlowDecision, $driveSpace, $folderNode, $scanWaitEndsAt, $driveImportOptions);
            if ($driveImportedFile === null) {
                $driveImportResult->addRefusal($fileReference, 'not written, the file in the folder changed at the same moment; try again');
                return $driveImportResult;
            }
            if (in_array($driveImportedFile->contentState, [DriveBlob::STATE_BLOCKED, DriveBlob::STATE_SCAN_FAILED, DriveBlob::STATE_FAILED], true)) {
                $driveImportResult->addRefusal($fileReference, sprintf(
                    'copied to %s, but the drive did not release its content (%s); it cannot be read or used',
                    $driveImportedFile->path,
                    strtolower(str_replace('_', ' ', $driveImportedFile->contentState))
                ));
                return $driveImportResult;
            }
            $driveImportResult->importedFiles->add($driveImportedFile);
            $this->requestPullOfWorkingCopies($driveSpace, $driveImportOptions->workingCopyKey);
        } catch (NotFoundException|BadRequestException|ForbiddenException $refusal) {
            $driveImportResult->addRefusal($fileReference, $refusal->getMessage());
        }
        return $driveImportResult;
    }

    /** The flow target of an import into this folder: the drive, the audience of the folder's path */
    public function buildImportFlowTarget(DriveSpace $driveSpace, string $normalizedFolderPath, DriveImportOptions $driveImportOptions): FileFlowTarget
    {
        return FileFlowTarget::forStore(
            CloudDriveFileSourceService::SOURCE_NAME,
            $this->getCloudDriveFileSourceService()->findAudienceOfPath($driveSpace, $normalizedFolderPath),
            $driveSpace->buildDisplayTitle(),
            $driveImportOptions->isOwnDrive,
            $normalizedFolderPath
        );
    }

    /**
     * The flow decision for one file, or null when it is refused (its line added to the result): the source's facts
     * under the caller's rights, the flow rule, a consent the rule asks for.
     *
     * @throws NotFoundException When the caller may not read the file
     */
    protected function decideImportOfFile(
        FileReference $fileReference,
        FileFlowTarget $fileFlowTarget,
        DriveSpace $driveSpace,
        DriveImportOptions $driveImportOptions,
        DriveImportResult $driveImportResult
    ): ?FileFlowDecision {
        return $this->decideImportOfFacts($this->getFileSourcesService()->requireFileFacts($fileReference), $fileFlowTarget, $driveSpace, $driveImportOptions, $driveImportResult);
    }

    /** {@see decideImportOfFile()} for facts the caller holds: the flow rule and a consent it asks for */
    protected function decideImportOfFacts(
        FileFacts $fileFacts,
        FileFlowTarget $fileFlowTarget,
        DriveSpace $driveSpace,
        DriveImportOptions $driveImportOptions,
        DriveImportResult $driveImportResult
    ): ?FileFlowDecision {
        $fileReference = $fileFacts->fileReference;
        $fileFlowDecision = $this->getFileFlowPolicyService()->decideFileFlow($fileFacts, $fileFlowTarget);
        if (!$fileFlowDecision->isAllowed) {
            $driveImportResult->addRefusal($fileReference, $fileFlowDecision->refusalReason ?? 'this file must not be copied into this space');
            return null;
        }
        if ($fileFlowDecision->requiresOwnerConsent && !$driveImportOptions->hasOwnerConsent) {
            $driveImportResult->needsOwnerConsent = true;
            $driveImportResult->addRefusal($fileReference, sprintf(
                'not copied; %s is seen by more people than the file is now, so the owner has to say yes to this copy first',
                $driveSpace->buildDisplayTitle()
            ));
            return null;
        }
        return $fileFlowDecision;
    }

    /**
     * Writes one file's bytes into the folder; its ingest (and scan) runs after the write, nothing waits for it
     * (`$scanWaitEndsAt` is no longer used). null when the file in the folder changed at the same moment (a conflict).
     * The version keeps the typed origin: the file reference and, for a copy from a connected drive, the connection and
     * provider of `$driveImportOptions` as a snapshot, and the claim of the provider's malware check when the bytes are
     * the ones read and the drive service announces the verdict ({@see findProviderMalwareScanMaxBytesOfWrite()}).
     *
     * @throws BadRequestException
     * @throws InternalErrorException
     */
    protected function importFileContent(
        FileContent $fileContent,
        FileFlowDecision $fileFlowDecision,
        DriveSpace $driveSpace,
        DriveNode $folderNode,
        float $scanWaitEndsAt,
        ?DriveImportOptions $driveImportOptions = null
    ): ?DriveImportedFile {
        $fileFacts = $fileContent->fileFacts;
        $bytes = $fileContent->getContent();
        $isMetadataRemoved = false;
        if ($fileFlowDecision->stripsMetadata && $fileFacts->isImage()) {
            $bytesWithoutMetadata = $this->getFileSourcesService()->removeImageMetadata($bytes);
            $isMetadataRemoved = $bytesWithoutMetadata !== $bytes;
            $bytes = $bytesWithoutMetadata;
        }
        $fileName = $this->buildFileName($fileFacts);
        $contentType = $fileFacts->contentType;
        if ($isMetadataRemoved) {
            // the strip may write another format (a HEIC picture becomes a JPEG): type and extension follow the bytes
            [$fileName, $contentType] = $this->adaptNameAndTypeToBytes($fileName, $contentType, $bytes);
        }
        $driveUploadReservation = $this->storeBytes($driveSpace, $fileName, $bytes, $contentType);
        $existingNode = $this->getDriveNodesService()->findChildByName($folderNode, $fileName);
        $driveFileWrite = new DriveFileWrite();
        $driveFileWrite->driveBlobId = $driveUploadReservation->driveBlobId;
        $driveFileWrite->comment = 'imported from ' . $this->buildSourceLabel($fileFacts);
        $driveFileWrite->origin = DriveNode::ORIGIN_IMPORT;
        // the typed origin of the copy (the comment keeps the readable label): source, reference, connection snapshot
        $driveFileWrite->importSourceName = $fileFacts->fileReference?->sourceName;
        $driveFileWrite->importSourceReference = $fileFacts->fileReference?->id;
        $driveFileWrite->importAgentConnectionId = $driveImportOptions?->importAgentConnectionId;
        $driveFileWrite->importProvider = $driveImportOptions?->importProvider;
        $driveFileWrite->isContentUntrusted = $fileFacts->isContentUntrusted;
        $driveFileWrite->providerMalwareScanMaxBytes = $this->findProviderMalwareScanMaxBytesOfWrite($driveImportOptions, strlen($bytes), $isMetadataRemoved);
        // the base is the newest version read here: a version written between this read and the write is a conflict
        $driveFileWrite->expectedLatestVersionId = $existingNode?->latestVersionId ?? null;
        // author and for whom come from the call context (F5); no working copy key: every working copy pulls the file
        $driveFileWriteResult = $this->getDriveVersionsService()->writeFile(
            $driveSpace,
            $folderNode,
            $fileName,
            $driveFileWrite,
            null,
            $this->buildExpiry($fileFlowDecision)
        );
        if ($driveFileWriteResult->isConflict || $driveFileWriteResult->driveNode === null) {
            return null;
        }
        $contentState = $this->findContentState($driveFileWriteResult);
        $driveNode = $driveFileWriteResult->driveNode;
        if (!$driveFileWriteResult->isUnchanged) {
            $this->getDriveChangesService()->recordHostEvent($driveNode, static::EVENT_IMPORTED, 'from ' . $this->buildSourceLabel($fileFacts));
        }
        $driveImportedFile = new DriveImportedFile();
        $driveImportedFile->sourceFileReference = $fileFacts->fileReference;
        $driveImportedFile->driveNode = $driveNode;
        $driveImportedFile->path = $this->getDriveNodesService()->buildPath($driveNode);
        $driveImportedFile->isUnchanged = $driveFileWriteResult->isUnchanged;
        $driveImportedFile->isMetadataRemoved = $isMetadataRemoved;
        $driveImportedFile->contentState = $contentState;
        $driveImportedFile->isProviderMalwareScanClaimed = $driveFileWrite->providerMalwareScanMaxBytes !== null;
        return $driveImportedFile;
    }

    /**
     * The limit of the provider's malware check a write claims (F5 `providerMalwareScanMaxBytes`): the caller's claim
     * ({@see DriveImportOptions::$providerMalwareScanMaxBytes}) capped by the drive service's limit, only for the bytes
     * as read (a metadata strip rewrote them: our scan) that fit it, and only when the service announces the verdict
     * (an older service: none, the copy is scanned as before)
     */
    protected function findProviderMalwareScanMaxBytesOfWrite(?DriveImportOptions $driveImportOptions, int $writtenBytes, bool $isMetadataRemoved): ?int
    {
        $claimedMaxBytes = $driveImportOptions?->providerMalwareScanMaxBytes;
        if ($claimedMaxBytes === null || $claimedMaxBytes < 1 || $isMetadataRemoved) {
            return null;
        }
        $serviceMaxFileBytes = $this->getDriveServiceSettingsService()->findProviderScanVerdictMaxFileBytes();
        if ($serviceMaxFileBytes === null) {
            return null;
        }
        $maxFileBytes = min($claimedMaxBytes, $serviceMaxFileBytes);
        return $writtenBytes >= 1 && $writtenBytes <= $maxFileBytes ? $maxFileBytes : null;
    }

    /**
     * Sends the bytes as an upload into the space (F1, then F3 or F4 in parts); known bytes need no second upload
     *
     * @throws BadRequestException When the space does not take the file (size, quota, type rules)
     * @throws Exception
     */
    protected function storeBytes(DriveSpace $driveSpace, string $fileName, string $bytes, ?string $contentType): DriveUploadReservation
    {
        $driveBlobsService = $this->getDriveBlobsService();
        $driveUploadRequest = new DriveUploadRequest();
        $driveUploadRequest->sizeBytes = strlen($bytes);
        $driveUploadRequest->contentType = $contentType;
        $driveUploadRequest->sha256 = hash('sha256', $bytes);
        $driveUploadRequest->fileName = $fileName;
        $driveUploadReservation = $driveBlobsService->reserveUpload($driveSpace, $driveUploadRequest);
        $driveBlobsService->sendContent($driveUploadReservation, $bytes);
        return $driveUploadReservation;
    }

    /**
     * The name of the file in the drive: the source's name without anything a node name cannot hold.
     */
    public function buildFileName(FileFacts $fileFacts): string
    {
        $fileName = trim((string)preg_replace('/[\x00-\x1F\x7F\/\\\\]+/', '-', $fileFacts->name));
        $fileName = ltrim($fileName, '.');
        if ($fileName === '') {
            $fileName = $fileFacts->fileReference->sourceName . '-' . $fileFacts->fileReference->id;
        }
        if (mb_strlen($fileName) > DriveNode::MAX_NAME_LENGTH) {
            $extension = pathinfo($fileName, PATHINFO_EXTENSION);
            $suffix = $extension !== '' && mb_strlen($extension) <= 10 ? '.' . $extension : '';
            $fileName = mb_substr($fileName, 0, DriveNode::MAX_NAME_LENGTH - mb_strlen($suffix)) . $suffix;
        }
        return $fileName;
    }

    /**
     * The name and content type of bytes rewritten by the metadata strip: the type read from the bytes, and the
     * name's extension replaced when it names another format (`photo.heic` holding JPEG bytes becomes `photo.jpg`).
     *
     * @return string[] [file name, content type]
     */
    public function adaptNameAndTypeToBytes(string $fileName, ?string $contentType, string $bytes): array
    {
        $measuredContentType = RasterImageDecoder::detectMimeType($bytes);
        if ($measuredContentType === null || $measuredContentType === $contentType) {
            return [$fileName, $contentType];
        }
        $extensionsByContentType = static::EXTENSIONS_BY_IMAGE_CONTENT_TYPE;
        $extension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
        $wantedExtension = $extensionsByContentType[$measuredContentType] ?? null;
        if ($wantedExtension !== null && !in_array($extension, static::ALTERNATIVE_EXTENSIONS[$wantedExtension] ?? [$wantedExtension], true)) {
            $baseName = $extension !== '' ? mb_substr($fileName, 0, mb_strlen($fileName) - mb_strlen($extension) - 1) : $fileName;
            $fileName = $baseName . '.' . $wantedExtension;
        }
        return [$fileName, $measuredContentType];
    }

    /** Where a file came from, for the version comment and the event: `Media library (media/901)` */
    public function buildSourceLabel(FileFacts $fileFacts): string
    {
        $containerLabel = trim((string)$fileFacts->containerLabel);
        return ($containerLabel !== '' ? $containerLabel . ' ' : '') . '(' . $fileFacts->fileReference->toString() . ')';
    }

    /** The day the copy has to go when the flow rule names one (sent with the write, F5 `expiresAt`) */
    protected function buildExpiry(FileFlowDecision $fileFlowDecision): ?DateTime
    {
        if ($fileFlowDecision->expiresAfterDays === null) {
            return null;
        }
        return DateTime::fromTimestamp(time() + 86400 * max(1, $fileFlowDecision->expiresAfterDays));
    }

    /**
     * The state of the written content right after the write (D5): usually PENDING, the scan runs after the call;
     * RELEASED when the service ingested in the request (a deployment without asynchronous ingest), BLOCKED when it
     * refused at once
     *
     * @throws Exception
     */
    protected function findContentState(DriveFileWriteResult $driveFileWriteResult): string
    {
        $driveFileVersionId = (int)($driveFileWriteResult->driveFileVersion?->id ?? $driveFileWriteResult->driveNode?->latestVersionId ?? 0);
        if ($driveFileVersionId <= 0) {
            return DriveBlob::STATE_RELEASED;
        }
        $driveFileVersionState = $this->getDriveVersionsService()->findVersionStates([$driveFileVersionId])->findByVersionId($driveFileVersionId);
        return (string)($driveFileVersionState?->blobState ?? DriveBlob::STATE_PENDING);
    }

    /** The seconds left until `$scanWaitEndsAt` (at most 60); 0 waits for nothing. An import no longer sends a scan wait */
    public static function findScanWaitSeconds(float $scanWaitEndsAt): int
    {
        return max(0, min(60, (int)ceil($scanWaitEndsAt - microtime(true))));
    }

    /**
     * The working copies of a space to pull after an import (runs as SYSTEM): the one the caller names, the newest
     *
     * @return array<int, DriveWorkingCopy|null>
     */
    protected function findWorkingCopiesToPull(DriveSpace $driveSpace, ?string $workingCopyKey): array
    {
        $driveWorkingCopiesService = $this->getDriveWorkingCopiesService();
        return [
            $workingCopyKey !== null && $workingCopyKey !== '' ? $driveWorkingCopiesService->findWorkingCopy($driveSpace, $workingCopyKey) : null,
            $driveWorkingCopiesService->findNewestWorkingCopy($driveSpace),
        ];
    }

    /**
     * Marks the space's working copies for a pull, so a sandbox sees the imported files at its next call: the
     * newest one and the one the caller names.
     */
    protected function requestPullOfWorkingCopies(DriveSpace $driveSpace, ?string $workingCopyKey): void
    {
        $driveWorkingCopiesService = $this->getDriveWorkingCopiesService();
        $driveWorkingCopies = $driveWorkingCopiesService->runAsSystem('drive-imports', $this->findWorkingCopiesToPull(...), $driveSpace, $workingCopyKey);
        $markedWorkingCopyIds = [];
        foreach ($driveWorkingCopies as $driveWorkingCopy) {
            if ($driveWorkingCopy instanceof DriveWorkingCopy && !isset($markedWorkingCopyIds[(int)$driveWorkingCopy->id])) {
                $markedWorkingCopyIds[(int)$driveWorkingCopy->id] = true;
                $driveWorkingCopiesService->requestPull($driveWorkingCopy);
            }
        }
    }

    public function getMaxImportBytes(): int
    {
        $maxImportBytes = Config::get('CloudDrive.settings.maxImportBytes');
        return is_int($maxImportBytes) && $maxImportBytes > 0 ? $maxImportBytes : static::DEFAULT_MAX_IMPORT_BYTES;
    }

    /**
     * The most pixels a picture may have that an import decodes (its metadata removed): `CloudDrive.settings.maxImportSourcePixels`,
     * else Core's {@see FileSourcesService::PREVIEW_SOURCE_MAX_PIXELS} (50 megapixels)
     */
    public function getMaxImportSourcePixels(): int
    {
        $maxImportSourcePixels = Config::get('CloudDrive.settings.maxImportSourcePixels');
        return is_int($maxImportSourcePixels) && $maxImportSourcePixels > 0 ? $maxImportSourcePixels : FileSourcesService::PREVIEW_SOURCE_MAX_PIXELS;
    }

    protected function getFileSourcesService(): FileSourcesService
    {
        /** @var FileSourcesService $fileSourcesService */
        $fileSourcesService = DDDService::instance()->getService(FileSourcesService::class);
        return $fileSourcesService;
    }

    protected function getFileFlowPolicyService(): FileFlowPolicyService
    {
        /** @var FileFlowPolicyService $fileFlowPolicyService */
        $fileFlowPolicyService = DDDService::instance()->getService(FileFlowPolicyService::class);
        return $fileFlowPolicyService;
    }

    protected function getCloudDriveFileSourceService(): CloudDriveFileSourceService
    {
        /** @var CloudDriveFileSourceService $cloudDriveFileSourceService */
        $cloudDriveFileSourceService = DDDService::instance()->getService(CloudDriveFileSourceService::class);
        return $cloudDriveFileSourceService;
    }

    protected function getDriveSpacesService(): DriveSpacesService
    {
        /** @var DriveSpacesService $driveSpacesService */
        $driveSpacesService = DDDService::instance()->getService(DriveSpacesService::class);
        return $driveSpacesService;
    }

    protected function getDriveNodesService(): DriveNodesService
    {
        /** @var DriveNodesService $driveNodesService */
        $driveNodesService = DDDService::instance()->getService(DriveNodesService::class);
        return $driveNodesService;
    }

    protected function getDriveBlobsService(): DriveBlobsService
    {
        /** @var DriveBlobsService $driveBlobsService */
        $driveBlobsService = DDDService::instance()->getService(DriveBlobsService::class);
        return $driveBlobsService;
    }

    protected function getDriveVersionsService(): DriveVersionsService
    {
        /** @var DriveVersionsService $driveVersionsService */
        $driveVersionsService = DDDService::instance()->getService(DriveVersionsService::class);
        return $driveVersionsService;
    }

    protected function getDriveChangesService(): DriveChangesService
    {
        /** @var DriveChangesService $driveChangesService */
        $driveChangesService = DDDService::instance()->getService(DriveChangesService::class);
        return $driveChangesService;
    }

    protected function getDriveWorkingCopiesService(): DriveWorkingCopiesService
    {
        /** @var DriveWorkingCopiesService $driveWorkingCopiesService */
        $driveWorkingCopiesService = DDDService::instance()->getService(DriveWorkingCopiesService::class);
        return $driveWorkingCopiesService;
    }

    protected function getDriveServiceSettingsService(): DriveServiceSettingsService
    {
        /** @var DriveServiceSettingsService $driveServiceSettingsService */
        $driveServiceSettingsService = DDDService::instance()->getService(DriveServiceSettingsService::class);
        return $driveServiceSettingsService;
    }
}
