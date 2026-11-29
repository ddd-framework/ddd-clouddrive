<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\AI;

use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Drives\AgentDriveFile;
use DDD\Domain\AI\Entities\Drives\AgentDriveFileContent;
use DDD\Domain\AI\Entities\Drives\AgentDriveFiles;
use DDD\Domain\AI\Entities\Drives\AgentDriveListing;
use DDD\Domain\AI\Entities\Drives\AgentDriveMount;
use DDD\Domain\AI\Entities\Drives\AgentDriveMounts;
use DDD\Domain\AI\Entities\Drives\AgentDrivePath;
use DDD\Domain\AI\Entities\Drives\AgentDriveSaveResult;
use DDD\Domain\AI\Services\Drives\AgentDriveFileContentReader;
use DDD\Domain\AI\Services\Drives\AgentDriveStore;
use DDD\Domain\AI\Services\Drives\AgentDriveTransferTarget;
use DDD\Domain\AI\Entities\Drives\AgentFileTransferPlan;
use DDD\Domain\CloudDrive\Entities\AI\Transfers\DriveTransferSource;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\Content\DriveContentGrant;
use DDD\Domain\CloudDrive\Entities\Imports\DriveImportOptions;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileVersion;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileWrite;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveWorkingCopy;
use DDD\Domain\CloudDrive\Repo\DB\Spaces\DBDriveSpace;
use DDD\Domain\CloudDrive\Services\DriveBlobsService;
use DDD\Domain\CloudDrive\Services\DriveChangesService;
use DDD\Domain\CloudDrive\Services\DriveContentGrantsService;
use DDD\Domain\CloudDrive\Services\DriveImportsService;
use DDD\Domain\CloudDrive\Services\DriveNodesService;
use DDD\Domain\CloudDrive\Services\DriveSpacesService;
use DDD\Domain\CloudDrive\Services\DriveVersionsService;
use DDD\Domain\CloudDrive\Services\DriveWorkingCopiesService;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveAgentStoreService;
use DDD\Domain\CloudDrive\Services\AI\FileChanges\CloudDriveAgentFileChangesService;
use DDD\Domain\Common\Entities\Files\Sources\FileReference;
use DDD\Modules\CloudDrive\CloudDriveModule;
use DDD\Domain\Common\Entities\Files\Sources\FileReferences;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\ForbiddenException;
use DDD\Infrastructure\Exceptions\NotFoundException;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;
use Throwable;

/**
 * The cloud drive behind the agent's drive mounts (`ddd-agents`' {@see AgentDriveStore}): the agent space's own drive
 * and the spaces {@see DriveSpaceMountResolverService} mounts. Paths of a mount are paths below its space's root;
 * references are `drive/<node id>`. Everything runs under the rights of the account the call acts for.
 */
class CloudDriveAgentDriveStoreService extends Service implements AgentDriveStore, AgentDriveFileContentReader, AgentDriveTransferTarget
{
    public const string STORE_NAME = 'clouddrive';

    public function getStoreName(): string
    {
        return self::STORE_NAME;
    }

    public function findMountsOfCall(AgentToolCallProvenance $callProvenance): AgentDriveMounts
    {
        $agentDriveMounts = new AgentDriveMounts();
        $agentSpace = $callProvenance->agentSpace;
        if ($agentSpace === null) {
            return $agentDriveMounts;
        }
        $driveSpaceMountResolverService = $this->getDriveSpaceMountResolverService();
        // the agent acts as the audience the host names for the call (the staff by default) for the rest of the job
        // or request: its rights, the type policy and the variant rule of that audience apply to every drive tool
        $this->getDriveSpacesService()->enableAudience($driveSpaceMountResolverService->findAgentAudienceOfCall($callProvenance));
        // an eval case with a scratch drive: that space is the own drive and every further mount is read-only
        $scratchDriveSpace = $callProvenance->workspaceKey !== null
            ? $this->getDriveSpacesService()->findSpaceByScratchKey($callProvenance->workspaceKey)
            : null;
        $ownDriveSpace = $scratchDriveSpace ?? $driveSpaceMountResolverService->findOrCreateOwnDriveSpace($agentSpace);
        if ($ownDriveSpace !== null) {
            $ownDriveMount = $this->buildMount($ownDriveSpace, '', AgentDriveMount::MODE_READ_WRITE, null);
            $ownDriveMount->isOwnDrive = true;
            $agentDriveMounts->add($ownDriveMount);
        }
        foreach ($driveSpaceMountResolverService->findMountsOfAgentSpace($agentSpace)->getElements() as $driveSpaceMount) {
            if ($driveSpaceMount->driveSpace === null || ($ownDriveSpace !== null && $driveSpaceMount->driveSpace->id === $ownDriveSpace->id)) {
                continue;
            }
            $mountMode = $scratchDriveSpace !== null ? AgentDriveMount::MODE_READ_ONLY : $driveSpaceMount->mode;
            // a space the agent's audience may not write (write-locked for it) is mounted read-only
            if ($mountMode !== AgentDriveMount::MODE_READ_ONLY
                && !$this->getDriveSpacesService()->isWriteAllowedForAudience($driveSpaceMount->driveSpace, $this->getDriveSpacesService()->getCurrentAudience())
            ) {
                $mountMode = AgentDriveMount::MODE_READ_ONLY;
            }
            $agentDriveMount = $this->buildMount(
                $driveSpaceMount->driveSpace,
                $driveSpaceMount->mountName,
                $mountMode,
                $driveSpaceMount->audienceDescription
            );
            $agentDriveMounts->add($agentDriveMount);
        }
        // the external drives the acting account reaches through its drive connections: read-only, checked per call
        // (only beside AgentConnections of ddd-agents)
        if (class_exists(CloudDriveModule::AGENT_CONNECTIONS_CLASS)) {
            foreach ($this->getExternalDriveAgentStoreService()->buildMountsOfCall($callProvenance)->getElements() as $externalDriveMount) {
                $agentDriveMounts->add($externalDriveMount);
            }
        }
        return $agentDriveMounts;
    }

    public function listDriveFiles(AgentToolCallProvenance $callProvenance, AgentDrivePath $agentDrivePath, ?string $cursor, int $limit): AgentDriveListing
    {
        $agentDriveMount = $this->requireMount($agentDrivePath);
        if (ExternalDriveAgentStoreService::isExternalMount($agentDriveMount)) {
            return $this->getExternalDriveAgentStoreService()->listDriveFiles($callProvenance, $agentDrivePath, $cursor, $limit);
        }
        $driveSpace = $this->requireSpaceOfMount($agentDriveMount);
        $driveNode = $this->findNodeOfPath($driveSpace, $agentDrivePath);
        if ($driveNode === null) {
            throw new NotFoundException(sprintf('"%s" does not exist (or you may not read it).', $agentDrivePath->argument));
        }
        $agentDriveMount = $this->requireMountOfNode($this->findMountsOfReference($callProvenance, $agentDrivePath), $agentDrivePath, $driveNode);
        $agentDriveListing = new AgentDriveListing();
        $agentDriveListing->agentDriveMount = $agentDriveMount;
        $agentDriveListing->agentDriveFiles = new AgentDriveFiles();
        $agentDriveListing->path = $agentDriveMount->getPathPrefix() . $this->getDriveNodesService()->buildPath($driveNode);
        if (!$driveNode->isFolder()) {
            $agentDriveFile = $this->buildAgentDriveFile($agentDriveMount, $driveNode);
            $agentDriveListing->agentDriveFiles->add($agentDriveFile);
            return $agentDriveListing;
        }
        $agentDriveListing->totalCount = (int)$driveNode->childCount;
        $childNodes = $this->getDriveNodesService()->findChildren($driveNode, $cursor, $limit, !$agentDriveMount->isOwnDrive);
        $lastChildNode = null;
        foreach ($childNodes->getElements() as $childNode) {
            $lastChildNode = $childNode;
            $agentDriveFile = $this->buildAgentDriveFile($agentDriveMount, $childNode, rtrim($agentDriveListing->path, '/'));
            $agentDriveListing->agentDriveFiles->add($agentDriveFile);
        }
        if ($lastChildNode !== null && $childNodes->count() >= $limit) {
            $agentDriveListing->nextCursor = DriveNodesService::buildListCursor($lastChildNode);
        }
        return $agentDriveListing;
    }

    public function findDriveFiles(AgentToolCallProvenance $callProvenance, array $agentDrivePaths): AgentDriveFiles
    {
        $agentDriveFiles = new AgentDriveFiles();
        foreach ($agentDrivePaths as $agentDrivePath) {
            try {
                $agentDriveMount = $this->requireMount($agentDrivePath);
                if (ExternalDriveAgentStoreService::isExternalMount($agentDriveMount)) {
                    $externalDriveFile = $this->getExternalDriveAgentStoreService()->findDriveFile($callProvenance, $agentDrivePath);
                    if ($externalDriveFile !== null) {
                        $agentDriveFiles->add($externalDriveFile);
                    }
                    continue;
                }
                $driveSpace = $this->requireSpaceOfMount($agentDriveMount);
                // a file of the own drive the sandbox just wrote or changed is committed first, so a card shows it
                $this->commitUncommittedSource($callProvenance, $agentDriveMount, $driveSpace, $agentDrivePath);
                $driveNode = $this->findNodeOfPath($driveSpace, $agentDrivePath);
                if ($driveNode !== null) {
                    $agentDriveMount = $this->requireMountOfNode($this->findMountsOfReference($callProvenance, $agentDrivePath), $agentDrivePath, $driveNode);
                }
            } catch (NotFoundException|BadRequestException|ForbiddenException) {
                continue;
            }
            if ($driveNode !== null && !$driveNode->isRoot()) {
                $agentDriveFile = $this->buildAgentDriveFile($agentDriveMount, $driveNode);
                $agentDriveFiles->add($agentDriveFile);
            }
        }
        return $agentDriveFiles;
    }

    public function saveDriveFiles(AgentToolCallProvenance $callProvenance, array $sourcePaths, AgentDriveMount $targetMount, string $targetFolderPath): AgentDriveSaveResult
    {
        if (ExternalDriveAgentStoreService::isExternalMount($targetMount)) {
            throw new BadRequestException('An external drive is read-only here: change its native documents with the document tools of the connection.');
        }
        $targetSpace = $this->getDriveSpacesService()->requireSpaceWithRight((int)$targetMount->spaceKey, DBDriveSpace::RIGHT_WRITE);
        $targetFolderNode = $this->getDriveNodesService()->findOrCreateFolderPath($targetSpace, $targetFolderPath);
        $agentDriveSaveResult = new AgentDriveSaveResult();
        $agentDriveSaveResult->savedFiles = new AgentDriveFiles();
        $importedFileReferences = new FileReferences();
        foreach ($sourcePaths as $sourcePath) {
            $importedFileReference = $this->findFileReferenceOfAnotherSource($sourcePath);
            if ($importedFileReference !== null) {
                // a file of another file source (a media library, an attachment): the drive's import copies it in
                $importedFileReferences->add($importedFileReference);
                continue;
            }
            try {
                $sourceMount = $this->requireMount($sourcePath);
                if (ExternalDriveAgentStoreService::isExternalMount($sourceMount)) {
                    // the call's reach materialises it, the drive's import writes it (flow rule, origin, scan); a target
                    // that asks for consent had its yes asked by the tool for the whole copy
                    $driveImportResult = $this->getExternalDriveAgentStoreService()->copyItemIntoDrive(
                        $callProvenance,
                        $sourcePath,
                        $targetSpace,
                        $targetFolderPath,
                        $targetMount->getEffectiveWriteMode() === AgentDriveMount::MODE_WRITE_WITH_CONSENT
                    );
                    foreach ($driveImportResult->importedFiles->getElements() as $driveImportedFile) {
                        $agentDriveFile = $this->buildAgentDriveFile($targetMount, $driveImportedFile->driveNode);
                        $agentDriveSaveResult->savedFiles->add($agentDriveFile);
                    }
                    foreach ($driveImportResult->refusedLines as $refusedLine) {
                        $agentDriveSaveResult->refusedLines[] = $sourcePath->argument . ': ' . $refusedLine;
                    }
                    continue;
                }
                $sourceSpace = $this->requireSpaceOfMount($sourceMount);
                $commitRefusal = $this->commitUncommittedSource($callProvenance, $sourceMount, $sourceSpace, $sourcePath);
                if ($commitRefusal !== null) {
                    $agentDriveSaveResult->refusedLines[] = $sourcePath->argument . ': ' . $commitRefusal;
                    continue;
                }
                $sourceNode = $this->findNodeOfPath($sourceSpace, $sourcePath);
                if ($sourceNode === null || !$sourceNode->isFile() || $sourceNode->latestVersionId === null) {
                    $agentDriveSaveResult->refusedLines[] = $sourcePath->argument . ': no file of the drive (commit it first, or check the path)';
                    continue;
                }
                if ($sourcePath->reference !== null) {
                    // a reference names a node of any space: its own space decides whether the copy counts as third-party content
                    $sourceMount = $this->requireMountOfNode($this->findMountsOfReference($callProvenance, $sourcePath), $sourcePath, $sourceNode);
                    $sourceSpace = $this->requireSpaceOfMount($sourceMount);
                }
                $sourceVersion = $this->getDriveVersionsService()->find((int)$sourceNode->latestVersionId, false);
                $sourceBlob = $sourceVersion !== null ? $this->getDriveBlobsService()->find((int)$sourceVersion->driveBlobId, false) : null;
                if (!$sourceBlob instanceof DriveBlob || $sourceBlob->state === DriveBlob::STATE_BLOCKED) {
                    $agentDriveSaveResult->refusedLines[] = $sourcePath->argument . ': its content is blocked or missing';
                    continue;
                }
                // the base of the write: the target's newest version as it is now; a copy made from an older version of
                // the target is refused instead of written on top of what someone saved meanwhile
                $existingTargetNode = $this->getDriveNodesService()->findChildByName($targetFolderNode, (string)$sourceNode->name);
                if ($existingTargetNode !== null && $existingTargetNode->isFile()) {
                    $staleBaseRefusal = $this->findStaleBaseRefusal($sourceNode, $existingTargetNode);
                    if ($staleBaseRefusal !== null) {
                        $agentDriveSaveResult->refusedLines[] = $sourcePath->argument . ': ' . $staleBaseRefusal;
                        continue;
                    }
                }
                $copiedBlob = $this->getDriveBlobsService()->copyBlobIntoSpace($sourceBlob, $targetSpace);
                $driveFileWrite = new DriveFileWrite();
                $driveFileWrite->driveBlobId = (int)$copiedBlob->id;
                $driveFileWrite->comment = 'copied from ' . $sourcePath->getWorkspacePath();
                $driveFileWrite->origin = DriveNode::ORIGIN_COPY;
                $driveFileWrite->isContentUntrusted = (bool)$sourceNode->isContentUntrusted || $sourceSpace->isShared();
                // compare and swap on the newest version read above: a version written between the read and this write
                // is a conflict (a refused line), never silently replaced
                $driveFileWrite->expectedLatestVersionId = $existingTargetNode?->latestVersionId;
                /** @var DriveChangesService $driveChangesService */
                $driveChangesService = DDDService::instance()->getService(DriveChangesService::class);
                $driveFileWrite->authorAccountId = $driveChangesService->findActingAccountIdOfCurrentCaller();
                $driveFileWrite->onBehalfOfAccountId = $driveChangesService->findOnBehalfOfAccountIdOfCurrentCaller();
                $driveFileWrite->copiedFromNodeId = (int)$sourceNode->id;
                $driveFileWrite->copiedFromVersionId = (int)$sourceVersion->id;
                $driveFileWrite->workingCopyKey = $targetMount->isOwnDrive ? $this->findOwnWorkingCopyOfCall($callProvenance, $targetSpace)?->workingCopyKey : null;
                $driveFileWriteResult = $this->getDriveVersionsService()->writeFile($targetSpace, $targetFolderNode, (string)$sourceNode->name, $driveFileWrite);
                if ($driveFileWriteResult->isConflict || $driveFileWriteResult->driveNode === null) {
                    $agentDriveSaveResult->refusedLines[] = $sourcePath->argument . ': ' . ($driveFileWriteResult->conflictReason ?? 'not written');
                    continue;
                }
                if ($driveFileWriteResult->driveFileVersion !== null) {
                    $this->getDriveVersionsService()->ingestVersion($driveFileWriteResult->driveFileVersion, !(bool)$targetFolderNode->isSystem);
                }
                $savedNode = $this->getDriveNodesService()->find((int)$driveFileWriteResult->driveNode->id, false) ?? $driveFileWriteResult->driveNode;
                $agentDriveFile = $this->buildAgentDriveFile($targetMount, $savedNode);
                $agentDriveSaveResult->savedFiles->add($agentDriveFile);
                $this->recordSavedFile($callProvenance, $targetMount, $savedNode, $driveFileWriteResult->driveFileVersion, $driveFileWriteResult->previousVersionId, $sourceNode, $sourceVersion instanceof DriveFileVersion ? $sourceVersion : null);
            } catch (NotFoundException|BadRequestException $refusal) {
                $agentDriveSaveResult->refusedLines[] = $sourcePath->argument . ': ' . $refusal->getMessage();
            }
        }
        if ($importedFileReferences->count() > 0) {
            $this->importFilesOfOtherSources($callProvenance, $importedFileReferences, $targetMount, $targetSpace, $targetFolderPath, $agentDriveSaveResult);
        }
        return $agentDriveSaveResult;
    }

    /**
     * The file reference of a source argument that names a file of another file source (`media/901`): resolved by
     * the agent's file source adapter, so its mount is not one of this store.
     */
    /** @var float Seconds between two looks at a blob that waits for its virus check */
    public const float RELEASE_POLL_SECONDS = 0.5;

    public function handlesTransferInto(AgentDriveMount $agentDriveMount): bool
    {
        return ExternalDriveAgentStoreService::isExternalMount($agentDriveMount);
    }

    public function transferIntoMount(AgentToolCallProvenance $callProvenance, AgentFileTransferPlan $agentFileTransferPlan): AgentDriveSaveResult
    {
        return $this->getExternalDriveAgentStoreService()->transferIntoMount($callProvenance, $agentFileTransferPlan, $this);
    }

    /**
     * The released bytes of a file of OUR drive as the source of a transfer into an external drive, with its name:
     * readable for the caller, committed (an uncommitted workspace file is committed first), not blocked.
     *
     * @throws NotFoundException|BadRequestException
     */
    public function requireSourceBlobForTransfer(AgentToolCallProvenance $callProvenance, AgentDrivePath $sourcePath): DriveTransferSource
    {
        if ($this->findFileReferenceOfAnotherSource($sourcePath) !== null) {
            throw new BadRequestException('a file of another source goes into a connected drive only from the own drive: copy it there first');
        }
        $sourceMount = $this->requireMount($sourcePath);
        $sourceSpace = $this->requireSpaceOfMount($sourceMount);
        $commitRefusal = $this->commitUncommittedSource($callProvenance, $sourceMount, $sourceSpace, $sourcePath);
        if ($commitRefusal !== null) {
            throw new BadRequestException($commitRefusal);
        }
        $sourceNode = $this->findNodeOfPath($sourceSpace, $sourcePath);
        if ($sourceNode === null || !$sourceNode->isFile() || $sourceNode->latestVersionId === null) {
            throw new NotFoundException('no file of the drive (commit it first, or check the path)');
        }
        $sourceVersion = $this->getDriveVersionsService()->find((int)$sourceNode->latestVersionId, false);
        $sourceBlob = $sourceVersion !== null ? $this->getDriveBlobsService()->find((int)$sourceVersion->driveBlobId, false) : null;
        // a file saved just now waits for its virus check: the copy waits as long as an upload does, then says so
        $scanWaitEndsAt = microtime(true) + DriveImportsService::DEFAULT_SCAN_WAIT_SECONDS;
        while ($sourceBlob instanceof DriveBlob && !$sourceBlob->isReadableByPeople() && $sourceBlob->state !== DriveBlob::STATE_BLOCKED && microtime(true) + static::RELEASE_POLL_SECONDS < $scanWaitEndsAt) {
            usleep((int)(static::RELEASE_POLL_SECONDS * 1000000));
            $sourceBlob = $this->getDriveBlobsService()->find((int)$sourceBlob->id, false);
        }
        if (!$sourceBlob instanceof DriveBlob || $sourceBlob->state === DriveBlob::STATE_BLOCKED) {
            throw new BadRequestException('its content is blocked or missing');
        }
        if (!$sourceBlob->isReadableByPeople()) {
            throw new BadRequestException('its virus check is still running: copy it again in a minute');
        }
        return DriveTransferSource::of((string)$sourceNode->name, $sourceBlob);
    }

    protected function findFileReferenceOfAnotherSource(AgentDrivePath $sourcePath): ?FileReference
    {
        if ($sourcePath->reference === null || ($sourcePath->agentDriveMount?->storeName ?? self::STORE_NAME) === self::STORE_NAME) {
            return null;
        }
        return FileReference::tryFromString($sourcePath->reference);
    }

    /**
     * Copies files of other file sources into the target folder through {@see DriveImportsService} (source rights,
     * the application's flow rule, the drive's ingest) and adds what it wrote and refused to the result. The owner's
     * consent counts as given where the tool asked for it (a mount with `WRITE_WITH_CONSENT`); the sandbox's working
     * copy is marked for a pull, so a script sees the files at its next call.
     *
     */
    protected function importFilesOfOtherSources(
        AgentToolCallProvenance $callProvenance,
        FileReferences $fileReferences,
        AgentDriveMount $targetMount,
        DriveSpace $targetSpace,
        string $targetFolderPath,
        AgentDriveSaveResult $agentDriveSaveResult
    ): void {
        $driveImportOptions = new DriveImportOptions();
        $driveImportOptions->hasOwnerConsent = $targetMount->getEffectiveWriteMode() === AgentDriveMount::MODE_WRITE_WITH_CONSENT;
        $driveImportOptions->isOwnDrive = $targetMount->isOwnDrive;
        $driveImportOptions->workingCopyKey = $targetMount->isOwnDrive ? $this->findOwnWorkingCopyOfCall($callProvenance, $targetSpace)?->workingCopyKey : null;
        try {
            $driveImportResult = $this->getDriveImportsService()->importFiles($fileReferences, $targetSpace, $targetFolderPath, $driveImportOptions);
        } catch (NotFoundException|BadRequestException|ForbiddenException $refusal) {
            foreach ($fileReferences->getElements() as $fileReference) {
                $agentDriveSaveResult->refusedLines[] = $fileReference->toString() . ': ' . $refusal->getMessage();
            }
            return;
        }
        foreach ($driveImportResult->importedFiles->getElements() as $driveImportedFile) {
            $agentDriveFile = $this->buildAgentDriveFile($targetMount, $driveImportedFile->driveNode);
            $agentDriveSaveResult->savedFiles->add($agentDriveFile);
            if (!$driveImportedFile->isUnchanged) {
                $this->recordImportedFile($callProvenance, $targetMount, $driveImportedFile->driveNode);
            }
        }
        $agentDriveSaveResult->refusedLines = [...$agentDriveSaveResult->refusedLines, ...$driveImportResult->refusedLines];
    }

    /**
     * Records a file this store saved as a version in the agent's record of file changes
     * ({@see CloudDriveAgentFileChangesService::recordSavedFile()}); nothing where the installed agents package keeps
     * no such record. Never fails the save. A host that keeps no record of drive saves overrides this with an empty
     * method.
     *
     * @param AgentToolCallProvenance $callProvenance
     * @param AgentDriveMount $targetMount
     * @param DriveNode $savedNode the file as it is now
     * @param DriveFileVersion|null $writtenVersion the version the save wrote; null = none
     * @param int|null $previousVersionId the version it replaced; null for a new file
     * @param DriveNode|null $contentSourceNode the file the content was copied from
     * @param DriveFileVersion|null $contentSourceVersion the version the content was copied from
     * @return void
     */
    protected function recordSavedFile(
        AgentToolCallProvenance $callProvenance,
        AgentDriveMount $targetMount,
        DriveNode $savedNode,
        ?DriveFileVersion $writtenVersion,
        ?int $previousVersionId,
        ?DriveNode $contentSourceNode = null,
        ?DriveFileVersion $contentSourceVersion = null
    ): void {
        if (!CloudDriveAgentFileChangesService::isAvailable()) {
            return;
        }
        /** @var CloudDriveAgentFileChangesService $cloudDriveAgentFileChangesService */
        $cloudDriveAgentFileChangesService = DDDService::instance()->getService(CloudDriveAgentFileChangesService::class);
        $cloudDriveAgentFileChangesService->recordSavedFile($callProvenance, $targetMount, $savedNode, $writtenVersion, $previousVersionId, $contentSourceNode, $contentSourceVersion);
    }

    /**
     * Records a file the import of another file source wrote: its newest version and the one before it. A failed
     * lookup is logged and leaves no record.
     *
     * @param AgentToolCallProvenance $callProvenance
     * @param AgentDriveMount $targetMount
     * @param DriveNode $importedNode
     * @return void
     */
    protected function recordImportedFile(AgentToolCallProvenance $callProvenance, AgentDriveMount $targetMount, DriveNode $importedNode): void
    {
        if (!CloudDriveAgentFileChangesService::isAvailable() || $importedNode->latestVersionId === null) {
            return;
        }
        try {
            $driveVersionsService = $this->getDriveVersionsService();
            $writtenVersion = $driveVersionsService->find((int)$importedNode->latestVersionId, false);
            $previousVersion = $writtenVersion instanceof DriveFileVersion ? $driveVersionsService->findPreviousVersion($writtenVersion) : null;
        } catch (Throwable $lookupFailure) {
            DDDService::instance()->getLogger()->warning('[CloudDrive] file change not recorded', [
                'what' => 'an imported file',
                'driveNodeId' => $importedNode->id ?? null,
                'exception' => get_class($lookupFailure),
                'message' => mb_substr($lookupFailure->getMessage(), 0, 500),
            ]);
            return;
        }
        if ($writtenVersion instanceof DriveFileVersion) {
            $this->recordSavedFile($callProvenance, $targetMount, $importedNode, $writtenVersion, $previousVersion?->id !== null ? (int)$previousVersion->id : null);
        }
    }

    /**
     * Why a copy of `$sourceNode` may not become the next version of `$targetNode`, or null when it may. The store
     * knows which version of the target a copy was made from: the source was copied out of the target (its origin), a
     * version of the target was copied onto the source later, or the target's newest version was written from the
     * source. When the source knows the target and the target's newest version is none of these, someone else wrote
     * it since: the agent reads that version first. A source that never met the target has no base; it is written on
     * top of the newest version read in the same call.
     */
    public function findStaleBaseRefusal(DriveNode $sourceNode, DriveNode $targetNode): ?string
    {
        if ($targetNode->latestVersionId === null || (int)$sourceNode->id === (int)$targetNode->id) {
            return null;
        }
        $driveVersionsService = $this->getDriveVersionsService();
        $latestTargetVersionId = (int)$targetNode->latestVersionId;
        $knownTargetVersionIds = [];
        if ($sourceNode->copiedFromNodeId !== null && (int)$sourceNode->copiedFromNodeId === (int)$targetNode->id && $sourceNode->copiedFromVersionId !== null) {
            $knownTargetVersionIds[] = (int)$sourceNode->copiedFromVersionId;
        }
        // versions of the source that are copies: the ones copied from a version of the target count
        $copiedVersionIds = [];
        foreach ($driveVersionsService->findVersionsOfNode($sourceNode, 200)->getElements() as $sourceVersion) {
            if ($sourceVersion->copiedFromVersionId !== null) {
                $copiedVersionIds[] = (int)$sourceVersion->copiedFromVersionId;
            }
        }
        foreach ($driveVersionsService->findVersionsByIds($copiedVersionIds)->getElements() as $copiedVersion) {
            if ((int)$copiedVersion->driveNodeId === (int)$targetNode->id) {
                $knownTargetVersionIds[] = (int)$copiedVersion->id;
            }
        }
        if (in_array($latestTargetVersionId, $knownTargetVersionIds, true)) {
            return null;
        }
        $latestTargetVersions = $driveVersionsService->findVersionsByIds([$latestTargetVersionId])->getElements();
        $latestTargetVersion = $latestTargetVersions[0] ?? null;
        if ($latestTargetVersion !== null && $latestTargetVersion->copiedFromVersionId !== null) {
            $originVersions = $driveVersionsService->findVersionsByIds([(int)$latestTargetVersion->copiedFromVersionId])->getElements();
            if (isset($originVersions[0]) && (int)$originVersions[0]->driveNodeId === (int)$sourceNode->id) {
                // the target's newest version is this source's own last save
                return null;
            }
        }
        if ($knownTargetVersionIds === []) {
            return null;
        }
        return sprintf(
            'the target has a newer version (%d) than the one this copy was made from; nothing was written. '
            . 'Read the target\'s newest version, take its changes into your file (copying the target onto your file makes it the new base), then save again; or save under another name',
            (int)($latestTargetVersion?->versionNumber ?? $targetNode->versionNumber)
        );
    }

    /**
     * The bytes of a file's released version for the agent's document tools: the same checks as a download of the
     * caller (read right, trash rule, a released blob — never one waiting for or refused by its scan), the bytes read
     * from the store by the backend, never through a URL. A file of the own drive the sandbox just wrote is committed
     * first.
     *
     * @throws NotFoundException
     * @throws ForbiddenException
     * @throws BadRequestException
     */
    public function readDriveFileContent(AgentToolCallProvenance $callProvenance, AgentDrivePath $agentDrivePath, int $maxBytes): AgentDriveFileContent
    {
        $agentDriveMount = $this->requireMount($agentDrivePath);
        if (ExternalDriveAgentStoreService::isExternalMount($agentDriveMount)) {
            return $this->getExternalDriveAgentStoreService()->readDriveFileContent($callProvenance, $agentDrivePath, $maxBytes);
        }
        $driveSpace = $this->requireSpaceOfMount($agentDriveMount);
        $this->commitUncommittedSource($callProvenance, $agentDriveMount, $driveSpace, $agentDrivePath);
        $driveNode = $this->findNodeOfPath($driveSpace, $agentDrivePath);
        if ($driveNode === null) {
            throw new NotFoundException(sprintf('%s does not exist. Check the path with listFiles.', $agentDrivePath->getWorkspacePath()));
        }
        $agentDriveMount = $this->requireMountOfNode($this->findMountsOfReference($callProvenance, $agentDrivePath), $agentDrivePath, $driveNode);
        if (!$driveNode->isFile()) {
            throw new NotFoundException(sprintf('%s is a folder; name a file in it (listFiles shows them).', $agentDrivePath->getWorkspacePath()));
        }
        $driveContentDelivery = $this->getDriveContentGrantsService()->resolveContentDelivery($driveNode, DriveContentGrant::PURPOSE_DOWNLOAD);
        $workspacePath = $agentDriveMount->getPathPrefix() . $this->getDriveNodesService()->buildPath($driveNode);
        if ($driveContentDelivery->sizeBytes !== null && $driveContentDelivery->sizeBytes > $maxBytes) {
            throw new BadRequestException(sprintf(
                '%s has %d MB; the agent reads documents up to %d MB.',
                $workspacePath,
                (int)ceil($driveContentDelivery->sizeBytes / 1_048_576),
                intdiv($maxBytes, 1_048_576)
            ));
        }
        $contentBytes = $this->getDriveBlobsService()->getObjectStorage()->getObjectContent($driveContentDelivery->storageKey);
        if ($contentBytes === null) {
            throw new NotFoundException(sprintf('The stored content of %s is missing.', $workspacePath));
        }
        if (strlen($contentBytes) > $maxBytes) {
            throw new BadRequestException(sprintf('%s is larger than the agent reads (%d MB).', $workspacePath, intdiv($maxBytes, 1_048_576)));
        }
        $agentDriveFileContent = AgentDriveFileContent::fromBytes($contentBytes, $driveContentDelivery->fileName, $driveContentDelivery->contentType);
        $agentDriveFileContent->reference = $driveNode->buildReference();
        $agentDriveFileContent->workspacePath = $workspacePath;
        return $agentDriveFileContent;
    }

    public function findFileCards(array $references, ?int $widgetSelfHydrationKey): AgentDriveFiles
    {
        $agentDriveFiles = new AgentDriveFiles();
        foreach ($references as $reference) {
            if (preg_match('#^drive/(\d+)$#', (string)$reference, $referenceMatches) !== 1) {
                continue;
            }
            $driveNode = $this->getDriveNodesService()->find((int)$referenceMatches[1], false);
            if (!$driveNode instanceof DriveNode || $driveNode->isTrashed()) {
                continue;
            }
            $agentDriveMount = new AgentDriveMount();
            $agentDriveMount->storeName = self::STORE_NAME;
            $agentDriveMount->spaceKey = (string)$driveNode->driveSpaceId;
            $agentDriveMount->isOwnDrive = true;
            $agentDriveFile = $this->buildAgentDriveFile($agentDriveMount, $driveNode);
            $agentDriveFiles->add($agentDriveFile);
        }
        return $agentDriveFiles;
    }

    /** The node a resolved path or reference names in the space, live only */
    public function findNodeOfPath(DriveSpace $driveSpace, AgentDrivePath $agentDrivePath): ?DriveNode
    {
        if ($agentDrivePath->reference !== null) {
            if (preg_match('#^drive/(\d+)$#', $agentDrivePath->reference, $referenceMatches) !== 1) {
                return null;
            }
            $driveNode = $this->getDriveNodesService()->find((int)$referenceMatches[1], false);
            return $driveNode instanceof DriveNode && !$driveNode->isTrashed() ? $driveNode : null;
        }
        return $this->getDriveNodesService()->findNodeByPath($driveSpace, $agentDrivePath->pathInMount);
    }

    /** One file or folder for the model and the cards: workspace path, facts, state */
    public function buildAgentDriveFile(AgentDriveMount $agentDriveMount, DriveNode $driveNode, ?string $folderPath = null): AgentDriveFile
    {
        $agentDriveFile = new AgentDriveFile();
        $agentDriveFile->storeName = self::STORE_NAME;
        $agentDriveFile->reference = $driveNode->buildReference();
        $agentDriveFile->path = $folderPath !== null
            ? ($folderPath !== '' ? $folderPath . '/' : '') . $driveNode->name
            : $agentDriveMount->getPathPrefix() . $this->getDriveNodesService()->buildPath($driveNode);
        $agentDriveFile->name = (string)$driveNode->name;
        $agentDriveFile->isFolder = $driveNode->isFolder();
        $agentDriveFile->sizeBytes = $driveNode->isFile() ? $driveNode->sizeBytes : null;
        $agentDriveFile->contentType = $driveNode->contentType;
        $agentDriveFile->modifiedAt = $driveNode->getLastEditTime();
        $agentDriveFile->versionNumber = $driveNode->versionNumber;
        $agentDriveFile->childCount = $driveNode->isFolder() ? (int)$driveNode->childCount : null;
        $agentDriveFile->description = $driveNode->description;
        $agentDriveFile->tags = $driveNode->getTagList();
        if ($driveNode->isFile() && $driveNode->latestVersionId !== null && $driveNode->currentVersionId !== $driveNode->latestVersionId) {
            $agentDriveFile->state = 'pending scan';
        } elseif ($driveNode->isContentUntrusted) {
            $agentDriveFile->state = 'written by a third party';
        }
        $this->applyOpenLink($agentDriveFile, $driveNode);
        return $agentDriveFile;
    }

    /**
     * The card's link into the host's drive screen (`CloudDrive.settings.adminLinkTemplate`), when the template is set
     * and the installed ddd-agents knows the field (`AgentDriveFile::$openLink` exists since 0.1.33).
     */
    protected function applyOpenLink(AgentDriveFile $agentDriveFile, DriveNode $driveNode): void
    {
        if (!property_exists($agentDriveFile, 'openLink') || !method_exists($agentDriveFile, 'setOpenLinkIfSafe')) {
            return;
        }
        $driveNodesService = $this->getDriveNodesService();
        if ($driveNodesService->getAdminLinkTemplate() === null) {
            return;
        }
        $agentDriveFile->setOpenLinkIfSafe($driveNodesService->buildAdminLink($driveNode));
    }

    /**
     * The working copy of the call's sandbox on the own drive space: by the resolver's key (created on first use), else
     * the space's newest working copy; null without one.
     */
    public function findOwnWorkingCopyOfCall(AgentToolCallProvenance $callProvenance, DriveSpace $ownDriveSpace): ?DriveWorkingCopy
    {
        $driveWorkingCopiesService = $this->getDriveWorkingCopiesService();
        $workingCopyKey = $this->getDriveSpaceMountResolverService()->findWorkingCopyKeyOfCall($callProvenance);
        return $workingCopyKey !== null
            ? $driveWorkingCopiesService->findOrCreateWorkingCopy($ownDriveSpace, $workingCopyKey)
            : $driveWorkingCopiesService->findNewestWorkingCopy($ownDriveSpace);
    }

    /**
     * A source of the own drive with a saved, uncommitted change is committed first, so the copy carries what the
     * sandbox holds now. Answers why the source cannot be copied (the commit failed or left a conflict), null when it can.
     */
    protected function commitUncommittedSource(AgentToolCallProvenance $callProvenance, AgentDriveMount $sourceMount, DriveSpace $sourceSpace, AgentDrivePath $sourcePath): ?string
    {
        if (!$sourceMount->isOwnDrive || $sourcePath->reference !== null) {
            return null;
        }
        try {
            $driveWorkingCopiesService = $this->getDriveWorkingCopiesService();
            $driveWorkingCopy = $this->findOwnWorkingCopyOfCall($callProvenance, $sourceSpace);
            if ($driveWorkingCopy === null) {
                return null;
            }
            // the host flushes its live sandbox first: a change not yet saved becomes an entry
            $driveWorkingCopiesService->findCurrentEntries($driveWorkingCopy);
            if ($driveWorkingCopiesService->findEntryByPath($driveWorkingCopy, $sourcePath->pathInMount) === null) {
                return null;
            }
            $driveCommitResult = $driveWorkingCopiesService->commitChanges($driveWorkingCopy, 'committed before a copy', [$sourcePath->pathInMount]);
            if (($driveCommitResult->conflictedFiles?->count() ?? 0) > 0 || $driveCommitResult->refusedLines !== []) {
                return 'its saved change could not be committed first (' . str_replace("\n", '; ', $driveCommitResult->buildSummaryLine()) . '): resolve it with commitDriveChanges, then copy';
            }
            return null;
        } catch (Throwable $throwable) {
            DDDService::instance()->getLogger()->warning('[CloudDrive] commit before a copy failed', ['path' => $sourcePath->pathInMount, 'reason' => $throwable->getMessage()]);
            return 'its saved change could not be committed first: ' . $throwable->getMessage();
        }
    }

    /**
     * The mount a node belongs to. A path names a node inside the mount it was resolved in; a reference (`drive/<id>`)
     * names a node of any space and is resolved against the own drive, so its real mount is the one of the node's
     * space — that mount's mode (read-only, write with consent) applies, never the own drive's.
     *
     * @throws NotFoundException when the referenced node lies in no mounted space
     */
    public function requireMountOfNode(AgentDriveMounts $agentDriveMounts, AgentDrivePath $agentDrivePath, DriveNode $driveNode): AgentDriveMount
    {
        if ($agentDrivePath->reference === null && $agentDrivePath->agentDriveMount !== null) {
            return $agentDrivePath->agentDriveMount;
        }
        foreach ($agentDriveMounts->getElements() as $agentDriveMount) {
            if ($agentDriveMount->storeName === self::STORE_NAME && (int)$agentDriveMount->spaceKey === (int)$driveNode->driveSpaceId) {
                return $agentDriveMount;
            }
        }
        throw new NotFoundException(sprintf('%s is not in a mounted drive.', $agentDrivePath->reference ?? $agentDrivePath->argument));
    }

    /** Whether the call runs on an eval case's scratch drive (shared spaces then are mounted read-only) */
    public function isScratchDriveCall(AgentToolCallProvenance $callProvenance): bool
    {
        return $callProvenance->workspaceKey !== null
            && $this->getDriveSpacesService()->findSpaceByScratchKey($callProvenance->workspaceKey) !== null;
    }

    /** The mounts of the call, read only for a reference (a path carries its mount) */
    protected function findMountsOfReference(AgentToolCallProvenance $callProvenance, AgentDrivePath $agentDrivePath): AgentDriveMounts
    {
        return $agentDrivePath->reference !== null ? $this->findMountsOfCall($callProvenance) : new AgentDriveMounts();
    }

    protected function buildMount(DriveSpace $driveSpace, string $mountName, string $mode, ?string $audienceDescription): AgentDriveMount
    {
        $agentDriveMount = new AgentDriveMount();
        $agentDriveMount->storeName = self::STORE_NAME;
        $agentDriveMount->mountName = $mountName;
        $agentDriveMount->spaceKey = (string)$driveSpace->id;
        $agentDriveMount->title = $driveSpace->buildDisplayTitle();
        $agentDriveMount->mode = $driveSpace->isShared() && $mode === AgentDriveMount::MODE_READ_WRITE ? AgentDriveMount::MODE_WRITE_WITH_CONSENT : $mode;
        $agentDriveMount->isOutwardVisible = $driveSpace->isShared();
        $agentDriveMount->audienceDescription = $audienceDescription;
        $agentDriveMount->fileCount = (int)$driveSpace->fileCount;
        return $agentDriveMount;
    }

    /**
     * @throws BadRequestException
     */
    protected function requireMount(AgentDrivePath $agentDrivePath): AgentDriveMount
    {
        if ($agentDrivePath->agentDriveMount === null || $agentDrivePath->agentDriveMount->storeName !== self::STORE_NAME) {
            throw new BadRequestException(sprintf('"%s" is no path of the drive.', $agentDrivePath->argument));
        }
        return $agentDrivePath->agentDriveMount;
    }

    /**
     * @throws NotFoundException
     */
    protected function requireSpaceOfMount(AgentDriveMount $agentDriveMount): DriveSpace
    {
        return $this->getDriveSpacesService()->requireSpaceWithRight((int)$agentDriveMount->spaceKey, DBDriveSpace::RIGHT_READ);
    }

    protected function getExternalDriveAgentStoreService(): ExternalDriveAgentStoreService
    {
        /** @var ExternalDriveAgentStoreService $externalDriveAgentStoreService */
        $externalDriveAgentStoreService = DDDService::instance()->getService(ExternalDriveAgentStoreService::class);
        return $externalDriveAgentStoreService;
    }

    protected function getDriveSpaceMountResolverService(): DriveSpaceMountResolverService
    {
        /** @var DriveSpaceMountResolverService $driveSpaceMountResolverService */
        $driveSpaceMountResolverService = DDDService::instance()->getService(DriveSpaceMountResolverService::class);
        return $driveSpaceMountResolverService;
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

    protected function getDriveVersionsService(): DriveVersionsService
    {
        /** @var DriveVersionsService $driveVersionsService */
        $driveVersionsService = DDDService::instance()->getService(DriveVersionsService::class);
        return $driveVersionsService;
    }

    protected function getDriveContentGrantsService(): DriveContentGrantsService
    {
        /** @var DriveContentGrantsService $driveContentGrantsService */
        $driveContentGrantsService = DDDService::instance()->getService(DriveContentGrantsService::class);
        return $driveContentGrantsService;
    }

    protected function getDriveBlobsService(): DriveBlobsService
    {
        /** @var DriveBlobsService $driveBlobsService */
        $driveBlobsService = DDDService::instance()->getService(DriveBlobsService::class);
        return $driveBlobsService;
    }

    protected function getDriveImportsService(): DriveImportsService
    {
        /** @var DriveImportsService $driveImportsService */
        $driveImportsService = DDDService::instance()->getService(DriveImportsService::class);
        return $driveImportsService;
    }

    protected function getDriveWorkingCopiesService(): DriveWorkingCopiesService
    {
        /** @var DriveWorkingCopiesService $driveWorkingCopiesService */
        $driveWorkingCopiesService = DDDService::instance()->getService(DriveWorkingCopiesService::class);
        return $driveWorkingCopiesService;
    }
}
