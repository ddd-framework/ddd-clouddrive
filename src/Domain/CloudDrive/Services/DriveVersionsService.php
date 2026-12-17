<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services;

use DDD\Domain\Base\Services\EntitiesService;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveFilePath;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceClient;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\Uploads\DriveUploadRequest;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileVersion;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileVersionListItems;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileVersions;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileVersionStates;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileWrite;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileWriteFields;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileWriteResult;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceBadRequestException;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceNotFoundException;
use DDD\Domain\CloudDrive\Repo\Remote\Versions\RemoteDriveFileVersion;
use DDD\Domain\CloudDrive\Repo\Remote\Versions\RemoteDriveFileVersions;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceCallsTrait;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceResponse;
use DDD\Infrastructure\Base\DateTime\DateTime;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\Exception;
use DDD\Infrastructure\Services\DDDService;

/**
 * The versions of a file in the drive service, seen from the host: versions by id with their blob's state (D5), the
 * history of a file with names (D1), the released bytes of a version (D4), restore (D2), rescan (D3) and the write of
 * an uploaded blob into a file (F5: a new file or a new version on top of `expectedLatestVersionId`; a newer version
 * meanwhile answers `isConflict`). Ingest, scan, dedup and release run in the service: a write with
 * `scanWaitSeconds` waits for them inside the call.
 *
 * @method RemoteDriveFileVersion getEntityRepoClassInstance()
 * @method RemoteDriveFileVersions getEntitySetRepoClassInstance()
 */
class DriveVersionsService extends EntitiesService
{
    use DriveServiceCallsTrait;

    public const DEFAULT_ENTITY_CLASS = DriveFileVersion::class;

    /** @var string The note of a restored version (written by the service; kept for callers that read it) */
    public const string RESTORED_VERSION_COMMENT = 'Restored from v%d';

    /** @var int At most this many ids per D5 call */
    public const int MAX_QUERIED_VERSIONS = 500;

    /** @var int The wait for the scan of a write the caller wants at once (seed, server file) */
    public const int IMMEDIATE_SCAN_WAIT_SECONDS = 20;

    /**
     * D5: one version as the current context may see it; null otherwise. Read through its remote repository
     * ({@see RemoteDriveFileVersion}): Core's `find()` expects a database repository.
     */
    public function find(string|int|null $entityId, bool $useEntityRegistrCache = true): ?DriveFileVersion
    {
        if ($entityId === null || $entityId === '') {
            return null;
        }
        $driveFileVersion = (new RemoteDriveFileVersion())->find($entityId, $useEntityRegistrCache);
        return $driveFileVersion instanceof DriveFileVersion ? $driveFileVersion : null;
    }

    /**
     * Versions by id (D5), under the caller's rights; missing ids and versions of unreadable spaces are left out
     *
     * @param int[] $driveFileVersionIds
     * @throws Exception
     */
    public function findVersionsByIds(array $driveFileVersionIds, ?int $driveSpaceId = null): DriveFileVersions
    {
        $driveFileVersions = new DriveFileVersions();
        foreach ($this->findVersionStates($driveFileVersionIds, $driveSpaceId)->getElements() as $driveFileVersionState) {
            $driveFileVersion = $driveFileVersionState->driveFileVersion ?? null;
            if ($driveFileVersion instanceof DriveFileVersion) {
                $driveFileVersions->add($driveFileVersion);
            }
        }
        return $driveFileVersions;
    }

    /**
     * Versions by id with the state of their blob (D5: `blobState`, `blobStateReasonCode`, `blobCreatedAt`), in
     * batches of 500; `$driveSpaceId` keeps only versions of that space
     *
     * @param int[] $driveFileVersionIds
     * @throws Exception
     */
    public function findVersionStates(array $driveFileVersionIds, ?int $driveSpaceId = null): DriveFileVersionStates
    {
        $driveFileVersionStates = new DriveFileVersionStates();
        $driveFileVersionIds = array_values(array_unique(array_filter(array_map('intval', $driveFileVersionIds))));
        foreach (array_chunk($driveFileVersionIds, self::MAX_QUERIED_VERSIONS) as $driveFileVersionIdsChunk) {
            $body = ['driveFileVersionIds' => $driveFileVersionIdsChunk];
            if ($driveSpaceId !== null) {
                $body['driveSpaceId'] = $driveSpaceId;
            }
            $chunkStates = $this->readFromService('POST', '/versions/query', [], $body)->hydrate('items', DriveFileVersionStates::class);
            foreach ($chunkStates?->getElements() ?? [] as $driveFileVersionState) {
                $driveFileVersionStates->add($driveFileVersionState);
            }
        }
        return $driveFileVersionStates;
    }

    /**
     * The released current version of a file (D5); null when the file has none or its content is not released
     *
     * @throws Exception
     */
    public function findReleasedCurrentVersion(DriveNode $driveNode): ?DriveFileVersion
    {
        $currentVersionId = $driveNode->currentVersionId ?? null;
        if ($currentVersionId === null) {
            return null;
        }
        $driveFileVersionState = $this->findVersionStates([(int)$currentVersionId])->findByVersionId((int)$currentVersionId);
        if ($driveFileVersionState === null || $driveFileVersionState->blobState !== DriveBlob::STATE_RELEASED) {
            return null;
        }
        return $driveFileVersionState->driveFileVersion;
    }

    /**
     * The history of a file as list items (D1, newest first, at most 500): scan status, which version the file
     * shows and which is its newest, whether each can be restored, the note codes; the names are filled here
     *
     * @throws Exception
     */
    public function findVersionListItems(DriveNode|int $driveNode): DriveFileVersionListItems
    {
        $driveNodeId = $driveNode instanceof DriveNode ? (int)$driveNode->id : $driveNode;
        $driveFileVersionListItems = $this->readFromService('GET', '/nodes/' . $driveNodeId . '/versions')->hydrate('items', DriveFileVersionListItems::class)
            ?? new DriveFileVersionListItems();
        $this->getDriveActorNamesService()->fillNames([$driveFileVersionListItems]);
        return $driveFileVersionListItems;
    }

    /**
     * The versions of a file, newest first (D1 for the order, D5 for the versions)
     *
     * @throws Exception
     */
    public function findVersionsOfNode(DriveNode|int $driveNode, int $limit = 50): DriveFileVersions
    {
        $driveNodeId = $driveNode instanceof DriveNode ? (int)$driveNode->id : $driveNode;
        $driveFileVersionListItems = $this->readFromService('GET', '/nodes/' . $driveNodeId . '/versions')->hydrate('items', DriveFileVersionListItems::class);
        $orderedIds = [];
        foreach ($driveFileVersionListItems?->getElements() ?? [] as $driveFileVersionListItem) {
            $orderedIds[] = (int)$driveFileVersionListItem->id;
        }
        $orderedIds = array_slice($orderedIds, 0, max(1, min(self::MAX_QUERIED_VERSIONS, $limit)));
        return static::orderVersionsByIds($this->findVersionsByIds($orderedIds), $orderedIds);
    }

    /**
     * The version history of a file for a file manager (D1), limited to `$driveFileVersions` when given
     *
     * @throws Exception
     */
    public function buildVersionListItems(DriveNode $driveNode, ?DriveFileVersions $driveFileVersions = null): DriveFileVersionListItems
    {
        $driveFileVersionListItems = $this->findVersionListItems($driveNode);
        if ($driveFileVersions === null) {
            return $driveFileVersionListItems;
        }
        $wantedIds = [];
        foreach ($driveFileVersions->getElements() as $driveFileVersion) {
            $wantedIds[(int)$driveFileVersion->id] = true;
        }
        $filteredListItems = new DriveFileVersionListItems();
        foreach ($driveFileVersionListItems->getElements() as $driveFileVersionListItem) {
            if (isset($wantedIds[(int)$driveFileVersionListItem->id])) {
                $filteredListItems->add($driveFileVersionListItem);
            }
        }
        return $filteredListItems;
    }

    /**
     * The version before this one (by version number); null for the first
     *
     * @throws Exception
     */
    public function findPreviousVersion(DriveFileVersion $driveFileVersion): ?DriveFileVersion
    {
        $previousVersion = null;
        foreach ($this->findVersionsOfNode((int)$driveFileVersion->driveNodeId, self::MAX_QUERIED_VERSIONS)->getElements() as $candidateVersion) {
            if ((int)$candidateVersion->versionNumber < (int)$driveFileVersion->versionNumber
                && ($previousVersion === null || (int)$candidateVersion->versionNumber > (int)$previousVersion->versionNumber)
            ) {
                $previousVersion = $candidateVersion;
            }
        }
        return $previousVersion;
    }

    /**
     * The released bytes of a version (D4), at most `$maxBytes`; null when it is larger, not released or gone.
     * `$recordsAgentRead` records READ_BY_AGENT in the history (an agent read the file).
     *
     * @throws Exception
     */
    public function readVersionContent(DriveNode|int $driveNode, DriveFileVersion|int|null $driveFileVersion, int $maxBytes, bool $recordsAgentRead = false): ?string
    {
        $driveNodeId = $driveNode instanceof DriveNode ? (int)$driveNode->id : $driveNode;
        $query = ['maxBytes' => max(1, $maxBytes)];
        if ($driveFileVersion !== null) {
            $query['versionId'] = $driveFileVersion instanceof DriveFileVersion ? (int)$driveFileVersion->id : $driveFileVersion;
        }
        if ($recordsAgentRead) {
            $query['recordsAgentRead'] = 'true';
        }
        try {
            // the service caps the answer itself (404 above maxBytes); one byte more is the client's own guard
            return $this->getDriveServiceClient()->requestBytes('GET', '/nodes/' . $driveNodeId . '/bytes', $query, null, [], max(1, $maxBytes) + 1)->bytes;
        } catch (DriveServiceNotFoundException) {
            return null;
        } catch (DriveServiceBadRequestException $driveServiceBadRequestException) {
            if ($driveServiceBadRequestException->reasonCode === 'CONTENT_TOO_LARGE') {
                return null;
            }
            throw $driveServiceBadRequestException;
        }
    }

    /**
     * Writes an uploaded blob into a file of the folder (F5): a new file, or a new version on top of
     * `expectedLatestVersionId` (a newer version meanwhile is `isConflict`; `ignoresExpectedVersion` replaces it).
     * The service completes the upload and runs the ingest; `$scanWaitSeconds` waits for the scan inside the call.
     * Author and for whom come from the call context, never from `$driveFileWrite`.
     *
     * @throws Exception
     */
    public function writeFile(DriveSpace $driveSpace, DriveNode $folderNode, string $name, DriveFileWrite $driveFileWrite, ?int $scanWaitSeconds = null, ?DateTime $expiresAt = null): DriveFileWriteResult
    {
        return $this->completeUploadIntoFile(
            $driveFileWrite->driveBlobId,
            (int)$folderNode->id,
            null,
            $name,
            $driveFileWrite->comment,
            $driveFileWrite->expectedLatestVersionId,
            $driveFileWrite->ignoresExpectedVersion,
            DriveFileWriteFields::fromFileWrite($driveFileWrite),
            $scanWaitSeconds,
            $expiresAt
        );
    }

    /**
     * A new version of an existing file (F5 into the file's folder under its name)
     *
     * @throws Exception
     */
    public function writeVersionOfNode(DriveNode $driveNode, DriveBlob|int $driveBlob, DriveFileWrite $driveFileWrite, ?int $scanWaitSeconds = null): DriveFileWriteResult
    {
        $driveFileWrite->driveBlobId = DriveBlobsService::idOfBlob($driveBlob);
        $driveFileWrite->expectedLatestVersionId ??= $driveNode->latestVersionId ?? null;
        return $this->completeUploadIntoFile(
            $driveFileWrite->driveBlobId,
            (int)$driveNode->parentNodeId,
            null,
            (string)$driveNode->name,
            $driveFileWrite->comment,
            $driveFileWrite->expectedLatestVersionId,
            $driveFileWrite->ignoresExpectedVersion,
            DriveFileWriteFields::fromFileWrite($driveFileWrite),
            $scanWaitSeconds
        );
    }

    /**
     * 0.9's write of a person's upload (F5): `$asyncIngest` false waits for the scan inside the call
     *
     * @throws Exception
     */
    public function writeUploadedFile(
        DriveBlob|int $driveBlob,
        DriveNode $folderNode,
        string $name,
        ?string $comment,
        ?int $expectedLatestVersionId,
        bool $replaceExisting,
        ?bool $asyncIngest = null
    ): DriveFileWriteResult {
        return $this->completeUploadIntoFile(
            DriveBlobsService::idOfBlob($driveBlob),
            (int)$folderNode->id,
            null,
            $name,
            $comment,
            $expectedLatestVersionId,
            $replaceExisting,
            null,
            $asyncIngest === false ? self::IMMEDIATE_SCAN_WAIT_SECONDS : null
        );
    }

    /**
     * Writes bytes the host holds into a file at a path of the space (folders created when missing, an existing file
     * gets a new version): F1, the bytes to F3 (F4 in parts), F5 with the scan inside the call
     *
     * @throws Exception
     */
    public function writeFileContent(
        DriveSpace $driveSpace,
        string $path,
        string $content,
        ?string $contentType = null,
        ?string $comment = null,
        string $origin = DriveNode::ORIGIN_UPLOAD,
        ?DriveFileWriteFields $driveFileWriteFields = null,
        ?int $scanWaitSeconds = self::IMMEDIATE_SCAN_WAIT_SECONDS
    ): DriveFileWriteResult {
        $driveFilePath = static::splitFilePath($path);
        $driveUploadRequest = new DriveUploadRequest();
        $driveUploadRequest->sizeBytes = strlen($content);
        $driveUploadRequest->contentType = $contentType;
        $driveUploadRequest->sha256 = hash('sha256', $content);
        $driveUploadRequest->fileName = $driveFilePath->fileName;
        $driveBlobsService = $this->getDriveBlobsService();
        $driveUploadReservation = $driveBlobsService->reserveUpload($driveSpace, $driveUploadRequest);
        $driveBlobsService->sendContent($driveUploadReservation, $content);
        $driveFileWriteFields ??= new DriveFileWriteFields();
        $driveFileWriteFields->origin ??= $origin;
        return $this->completeUploadIntoFile(
            $driveUploadReservation->driveBlobId,
            null,
            $driveFilePath->folderPath,
            $driveFilePath->fileName,
            $comment,
            null,
            true,
            $driveFileWriteFields,
            $scanWaitSeconds
        );
    }

    /**
     * F5: completes an upload into a file of a folder (by id, by path created when missing, or the root)
     *
     * @throws Exception
     */
    public function completeUploadIntoFile(
        int $driveBlobId,
        ?int $folderNodeId,
        ?string $folderPath,
        string $name,
        ?string $comment = null,
        ?int $expectedLatestVersionId = null,
        bool $replaceExisting = false,
        ?DriveFileWriteFields $driveFileWriteFields = null,
        ?int $scanWaitSeconds = null,
        ?DateTime $expiresAt = null
    ): DriveFileWriteResult {
        $body = DriveServiceClient::removeNullAndEmptyValues([
            'folderNodeId' => $folderNodeId,
            'folderPath' => $folderPath,
            'name' => $name,
            'comment' => $comment,
            'expectedLatestVersionId' => $expectedLatestVersionId,
            'replaceExisting' => $replaceExisting,
            'fileWrite' => $driveFileWriteFields?->toRequestArray(),
            'scanWaitSeconds' => $scanWaitSeconds,
            'expiresAt' => $expiresAt?->format(DATE_ATOM),
            // a copy from a connected drive whose provider checks files: the service decides it at the ingest
            'providerMalwareScanMaxBytes' => $driveFileWriteFields?->providerMalwareScanMaxBytes,
        ]);
        $driveServiceResponse = $this->writeToService('POST', '/uploads/' . $driveBlobId . '/complete', $body);
        return $this->buildWriteResult($driveServiceResponse, $expectedLatestVersionId);
    }

    /**
     * Makes an older version the newest again (D2); a blocked or pending version is refused (400)
     *
     * @throws Exception
     */
    public function restoreVersion(DriveNode|int $driveNode, DriveFileVersion|int $driveFileVersion): DriveFileWriteResult
    {
        $driveNodeId = $driveNode instanceof DriveNode ? (int)$driveNode->id : $driveNode;
        $driveFileVersionId = $driveFileVersion instanceof DriveFileVersion ? (int)$driveFileVersion->id : $driveFileVersion;
        $previousVersionId = $driveNode instanceof DriveNode ? ($driveNode->latestVersionId ?? null) : null;
        $driveServiceResponse = $this->writeToService('POST', '/nodes/' . $driveNodeId . '/versions/' . $driveFileVersionId . '/restore');
        return $this->buildWriteResult($driveServiceResponse, $previousVersionId);
    }

    /**
     * Scans a version's blob again (D3, write right on its space); answers the blob's state. A multi-tenant drive
     * service queues the scan as a job: then PENDING, and the result arrives later ({@see DriveBlob::findStateOfRescanAnswer()})
     *
     * @throws Exception
     */
    public function rescanVersion(DriveFileVersion|int $driveFileVersion): string
    {
        $driveFileVersionId = $driveFileVersion instanceof DriveFileVersion ? (int)$driveFileVersion->id : $driveFileVersion;
        $driveServiceResponse = $this->writeToService('POST', '/versions/' . $driveFileVersionId . '/rescan');
        return DriveBlob::findStateOfRescanAnswer(is_string($driveServiceResponse->get('state')) ? $driveServiceResponse->get('state') : null, $driveServiceResponse->get('isQueued'));
    }

    /**
     * 0.9's rescan by blob: the service rescans by version, so this takes a version on the blob — `$driveFileVersion`
     * when the caller has it, else the blob is answered unchanged when no version is known
     *
     * @throws Exception
     */
    public function rescanBlob(DriveBlob $driveBlob, DriveFileVersion|int|null $driveFileVersion = null): string
    {
        if ($driveFileVersion === null) {
            throw new BadRequestException(sprintf('Blob %d is rescanned through one of its versions (D3).', (int)$driveBlob->id));
        }
        return $this->rescanVersion($driveFileVersion);
    }

    /**
     * The result of a write from the node answer of F5, F7 or D2: the node, the written version (the node's write
     * head among the answered versions), a conflict, and whether nothing changed (the write head stayed the base)
     */
    public function buildWriteResult(DriveServiceResponse $driveServiceResponse, ?int $expectedLatestVersionId = null): DriveFileWriteResult
    {
        $driveFileWriteResult = new DriveFileWriteResult();
        $driveNode = $driveServiceResponse->hydrate('driveNode', DriveNode::class);
        $driveFileWriteResult->driveNode = $driveNode instanceof DriveNode ? $driveNode : null;
        $driveFileWriteResult->isConflict = (bool)$driveServiceResponse->get('isConflict');
        $conflictReason = $driveServiceResponse->get('conflictReason');
        $driveFileWriteResult->conflictReason = is_string($conflictReason) ? $conflictReason : null;
        $driveFileWriteResult->previousVersionId = $expectedLatestVersionId;
        $latestVersionId = $driveFileWriteResult->driveNode?->latestVersionId ?? null;
        if ($driveFileWriteResult->isConflict) {
            $driveFileWriteResult->conflictVersionId = $latestVersionId;
            return $driveFileWriteResult;
        }
        $driveFileVersions = $driveServiceResponse->hydrate('driveFileVersions', DriveFileVersions::class);
        foreach ($driveFileVersions?->getElements() ?? [] as $driveFileVersion) {
            if ($latestVersionId !== null && (int)$driveFileVersion->id === (int)$latestVersionId) {
                $driveFileWriteResult->driveFileVersion = $driveFileVersion;
            }
        }
        $driveFileWriteResult->isUnchanged = $latestVersionId !== null && $expectedLatestVersionId !== null && (int)$latestVersionId === $expectedLatestVersionId;
        $driveFileWriteResult->isNewFile = !$driveFileWriteResult->isUnchanged
            && $expectedLatestVersionId === null
            && (int)($driveFileWriteResult->driveFileVersion?->versionNumber ?? 0) === 1;
        return $driveFileWriteResult;
    }

    /**
     * A file path split into its folder path and its name
     *
     * @throws BadRequestException
     */
    public static function splitFilePath(string $path): DriveFilePath
    {
        $pathSegments = [];
        foreach (explode('/', str_replace('\\', '/', $path)) as $pathSegment) {
            if ($pathSegment === '' || $pathSegment === '.') {
                continue;
            }
            if ($pathSegment === '..') {
                throw new BadRequestException(sprintf('"%s" leaves its folder (..).', $path));
            }
            $pathSegments[] = $pathSegment;
        }
        $fileName = array_pop($pathSegments);
        if ($fileName === null || trim($fileName) === '') {
            throw new BadRequestException(sprintf('"%s" names no file.', $path));
        }
        return DriveFilePath::create(implode('/', $pathSegments), $fileName);
    }

    /**
     * @param int[] $orderedIds
     */
    public static function orderVersionsByIds(DriveFileVersions $driveFileVersions, array $orderedIds): DriveFileVersions
    {
        $versionsById = [];
        foreach ($driveFileVersions->getElements() as $driveFileVersion) {
            $versionsById[(int)$driveFileVersion->id] = $driveFileVersion;
        }
        $orderedVersions = new DriveFileVersions();
        foreach ($orderedIds as $orderedId) {
            if (isset($versionsById[$orderedId])) {
                $orderedVersions->add($versionsById[$orderedId]);
            }
        }
        return $orderedVersions;
    }

    protected function getDriveBlobsService(): DriveBlobsService
    {
        /** @var DriveBlobsService $driveBlobsService */
        $driveBlobsService = DDDService::instance()->getService(DriveBlobsService::class);
        return $driveBlobsService;
    }
}
