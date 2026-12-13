<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services;

use DDD\Domain\Base\Services\EntitiesService;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\Content\DriveRestoreGrant;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\Uploads\DriveStagedBlobUpload;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveCommitResolutions;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveCommitResult;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveStagedChanges;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveStagedUploads;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveWorkingCopy;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveWorkingCopyChanges;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveWorkingCopyEntries;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveWorkingCopyEntry;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveWorkingCopyFiles;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceNotFoundException;
use DDD\Domain\CloudDrive\Repo\Remote\WorkingCopies\RemoteDriveWorkingCopy;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceCallsTrait;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceClient;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceResponse;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\Exception;
use DDD\Infrastructure\ObjectStorage\ObjectStorageUploadedPart;
use DDD\Infrastructure\ObjectStorage\ObjectStorageUploadedParts;
use DDD\Infrastructure\Services\DDDService;

/**
 * The working copies of the drive service (contract I1-I19): a sandbox's view of a space with saved changes it commits
 * path by path. Every call needs the write right on the space (the service answers 404 otherwise). The host's
 * {@see DriveWorkingCopyListener} port runs here: before the entries are read (I7, I10) the host flushes its live
 * sandbox, after a commit (I10) it reacts to the result.
 *
 * The staged bytes go to the byte routes I16/I17 and are completed by I18 with the working-copy token of the staged
 * upload ({@see self::putStagedBlob()}, {@see self::putStagedBlobPart()}, {@see self::completeStagedBlob()}); a
 * restore grant (I14) is read by I19 ({@see self::readRestoreBlob()}).
 */
class DriveWorkingCopiesService extends EntitiesService
{
    use DriveServiceCallsTrait;

    public const DEFAULT_ENTITY_CLASS = DriveWorkingCopy::class;

    public const int MAX_BASE_MAP_FILES = 50000;
    public const int MAX_STAGED_CHANGES = 1000;
    public const int MAX_CHANGES_PER_PAGE = 5000;

    /**
     * I5: one working copy with `isPullRequested`, as the current context may see it (write right on its space); null
     * otherwise. Read through its remote repository ({@see RemoteDriveWorkingCopy}): Core's `find()` expects a
     * database repository.
     */
    public function find(string|int|null $entityId, bool $useEntityRegistrCache = true): ?DriveWorkingCopy
    {
        if ($entityId === null || $entityId === '') {
            return null;
        }
        $driveWorkingCopy = (new RemoteDriveWorkingCopy())->find($entityId, $useEntityRegistrCache);
        return $driveWorkingCopy instanceof DriveWorkingCopy ? $driveWorkingCopy : null;
    }

    /** I1: the working copy of a sandbox on a space, created on first use; needs the write right */
    public function findOrCreateWorkingCopy(DriveSpace $driveSpace, string $workingCopyKey): DriveWorkingCopy
    {
        return $this->requireWorkingCopyOfResponse($this->writeToService('PUT', $this->buildKeyPath($driveSpace, $workingCopyKey)));
    }

    /** I2: the working copy of a key, null when there is none */
    public function findWorkingCopy(DriveSpace $driveSpace, string $workingCopyKey): ?DriveWorkingCopy
    {
        return $this->findWorkingCopyOfRoute($this->buildKeyPath($driveSpace, $workingCopyKey));
    }

    /** I3: the working copy of the space changed last (a sandbox that did not name its key) */
    public function findNewestWorkingCopy(DriveSpace $driveSpace): ?DriveWorkingCopy
    {
        return $this->findWorkingCopyOfRoute('/spaces/' . (int)$driveSpace->id . '/newestWorkingCopy');
    }

    /**
     * I6: the base map the runner gets at claim: every live file of the space at its newest written version, overlaid
     * with the saved entries, each with the facts of its blob
     */
    public function buildBaseMap(DriveWorkingCopy $driveWorkingCopy): DriveWorkingCopyFiles
    {
        $driveServiceResponse = $this->readFromService('GET', $this->buildCopyPath($driveWorkingCopy) . '/baseMap');
        return $driveServiceResponse->hydrate('files', DriveWorkingCopyFiles::class) ?? new DriveWorkingCopyFiles();
    }

    /**
     * I8: saves changes of the sandbox; each new content gets a staged blob whose upload (`stagedBlob`) names the
     * byte routes and the working-copy token. Excluded paths are left out here already.
     *
     * @throws BadRequestException
     * @throws Exception
     */
    public function stageChanges(DriveWorkingCopy $driveWorkingCopy, DriveStagedChanges $driveStagedChanges): DriveStagedUploads
    {
        if ($driveStagedChanges->count() > self::MAX_STAGED_CHANGES) {
            throw new BadRequestException(sprintf('At most %d changes are saved per call.', self::MAX_STAGED_CHANGES));
        }
        $changes = [];
        foreach ($driveStagedChanges->getElements() as $driveStagedChange) {
            if ($this->isExcludedPath($driveStagedChange->path)) {
                continue;
            }
            $changes[] = DriveServiceClient::removeNullValues([
                'path' => $driveStagedChange->path,
                'changeKind' => $driveStagedChange->changeKind,
                'previousPath' => $driveStagedChange->previousPath,
                'baseVersionId' => $driveStagedChange->baseVersionId,
                'sha256' => $driveStagedChange->sha256,
                'contentMd5' => $driveStagedChange->contentMd5,
                'sizeBytes' => $driveStagedChange->sizeBytes,
                'contentType' => $driveStagedChange->contentType,
                'conversationKey' => $driveStagedChange->conversationKey,
            ]);
        }
        if ($changes === []) {
            return new DriveStagedUploads();
        }
        $driveServiceResponse = $this->writeToService('POST', $this->buildCopyPath($driveWorkingCopy) . '/stage', ['changes' => $changes]);
        $driveStagedUploads = $driveServiceResponse->hydrate('stagedUploads', DriveStagedUploads::class) ?? new DriveStagedUploads();
        // the service answers paths; the runner gets absolute URLs at its base (runnerBaseUrl)
        foreach ($driveStagedUploads->getElements() as $driveStagedUpload) {
            $driveStagedBlobUpload = $driveStagedUpload->stagedBlob ?? null;
            if ($driveStagedBlobUpload instanceof DriveStagedBlobUpload) {
                $driveStagedBlobUpload->contentUrl = $this->getDriveServiceClient()->buildRunnerUrl($driveStagedBlobUpload->contentUrl ?? null);
                $driveStagedBlobUpload->partUrlPrefix = $this->getDriveServiceClient()->buildRunnerUrl($driveStagedBlobUpload->partUrlPrefix ?? null);
                $driveStagedBlobUpload->completeUrl = $this->getDriveServiceClient()->buildRunnerUrl($driveStagedBlobUpload->completeUrl ?? null);
            }
        }
        return $driveStagedUploads;
    }

    /**
     * I9: drops saved changes the sandbox reverted (the file equals its base again)
     *
     * @param string[] $paths
     */
    public function discardChanges(DriveWorkingCopy $driveWorkingCopy, array $paths): void
    {
        $paths = array_values(array_map('strval', $paths));
        if ($paths === []) {
            return;
        }
        $this->writeToService('POST', $this->buildCopyPath($driveWorkingCopy) . '/discard', ['paths' => $paths]);
    }

    /**
     * I10: commits saved changes (the given paths, or every entry, of one conversation when `$conversationKey` is
     * given); each path is its own compare and swap. The listeners flush the sandbox before and see the result after.
     *
     * @param string[]|null $paths
     * @throws Exception
     */
    public function commitChanges(
        DriveWorkingCopy $driveWorkingCopy,
        string $message,
        ?array $paths = null,
        ?DriveCommitResolutions $driveCommitResolutions = null,
        ?string $conversationKey = null,
        string $origin = DriveNode::ORIGIN_AGENT
    ): DriveCommitResult {
        $this->getDriveWorkingCopyListenersService()->notifyBeforeWorkingCopyRead($driveWorkingCopy);
        $body = ['message' => $message, 'origin' => $origin];
        if ($paths !== null) {
            $body['paths'] = array_values(array_map('strval', $paths));
        }
        if ($conversationKey !== null) {
            $body['conversationKey'] = $conversationKey;
        }
        if ($driveCommitResolutions !== null) {
            $body['resolutions'] = [];
            foreach ($driveCommitResolutions->getElements() as $driveCommitResolution) {
                $body['resolutions'][] = DriveServiceClient::removeNullValues([
                    'path' => $driveCommitResolution->path,
                    'resolution' => $driveCommitResolution->resolution,
                    'bothName' => $driveCommitResolution->bothName,
                ]);
            }
        }
        $driveServiceResponse = $this->writeToService('POST', $this->buildCopyPath($driveWorkingCopy) . '/commit', $body);
        $driveCommitResult = $driveServiceResponse->hydrate('result', DriveCommitResult::class) ?? new DriveCommitResult();
        $driveCommitResult->committedFiles ??= new DriveWorkingCopyFiles();
        $driveCommitResult->conflictedFiles ??= new DriveWorkingCopyFiles();
        $driveCommitResult->lockedLines = $this->buildLockedLinesOfCommit($driveCommitResult);
        $this->getDriveWorkingCopyListenersService()->notifyAfterWorkingCopyCommitted($driveWorkingCopy, $driveCommitResult, $driveCommitResolutions);
        return $driveCommitResult;
    }

    /**
     * One line per committed version above the service's scan limit ({@see DriveServiceSettingsService::findScanLimitBreach()}):
     * the writer learns at once that the version stays locked and the version before stays current. Nothing when no
     * limit is known (a service before the field) or for a deleted file, a move without new content, a released blob.
     *
     * @return string[]
     */
    public function buildLockedLinesOfCommit(DriveCommitResult $driveCommitResult): array
    {
        $lockedLines = [];
        foreach (($driveCommitResult->committedFiles?->getElements() ?? []) as $committedFile) {
            if (in_array($committedFile->changeKind, [DriveWorkingCopyEntry::CHANGE_DELETED, DriveWorkingCopyEntry::CHANGE_MOVED], true)
                || $committedFile->blobState === DriveBlob::STATE_RELEASED) {
                continue;
            }
            $previousVersionNumber = $committedFile->changeKind === DriveWorkingCopyEntry::CHANGE_ADDED || $committedFile->versionNumber === null
                ? null
                : (int)$committedFile->versionNumber - 1;
            $driveScanLimitBreach = $this->getDriveServiceSettingsService()->findScanLimitBreach($committedFile->sizeBytes, $committedFile->path, $previousVersionNumber);
            if ($driveScanLimitBreach !== null) {
                $lockedLines[] = $committedFile->path . ($committedFile->versionNumber !== null ? ' v' . $committedFile->versionNumber : '') . ': ' . $driveScanLimitBreach->buildText();
            }
        }
        return $lockedLines;
    }

    /**
     * I11: the files others changed in the space since the working copy's cursor (a `spaceSeq`), in their current
     * state with the facts of their blob; the runner applies them and acknowledges the cursor ({@see self::acknowledgeChanges()})
     */
    public function findChangesSince(DriveWorkingCopy $driveWorkingCopy, ?int $afterChangeId = null, int $limit = self::MAX_CHANGES_PER_PAGE): DriveWorkingCopyChanges
    {
        $driveServiceResponse = $this->readFromService('GET', $this->buildCopyPath($driveWorkingCopy) . '/changes', [
            'after' => $afterChangeId ?? (int)$driveWorkingCopy->changeCursor,
            'limit' => max(1, min(self::MAX_CHANGES_PER_PAGE, $limit)),
        ]);
        $driveWorkingCopyChanges = $driveServiceResponse->hydrate('changes', DriveWorkingCopyChanges::class) ?? new DriveWorkingCopyChanges();
        $driveWorkingCopyChanges->changedFiles ??= new DriveWorkingCopyFiles();
        return $driveWorkingCopyChanges;
    }

    /** I15: marks the working copy for a pull at the sandbox's next call (a writer outside the sandbox stored files) */
    public function requestPull(DriveWorkingCopy $driveWorkingCopy): void
    {
        $driveServiceResponse = $this->writeToService('POST', $this->buildCopyPath($driveWorkingCopy) . '/pullRequest');
        $driveWorkingCopy->isPullRequested = (bool)$driveServiceResponse->get('isPullRequested');
    }

    /** Whether a pull is requested (I5's `isPullRequested`, read fresh); leaves the mark in place */
    public function isPullRequested(DriveWorkingCopy $driveWorkingCopy): bool
    {
        $currentWorkingCopy = $this->find((int)$driveWorkingCopy->id, false);
        return $currentWorkingCopy instanceof DriveWorkingCopy && (bool)($currentWorkingCopy->isPullRequested ?? false);
    }

    /** I15 `consume=true`: whether a pull was requested; removes the mark (the caller pulls now) */
    public function consumePullRequest(DriveWorkingCopy $driveWorkingCopy): bool
    {
        $driveServiceResponse = $this->writeToService('POST', $this->buildCopyPath($driveWorkingCopy) . '/pullRequest', null, ['consume' => 'true']);
        $driveWorkingCopy->isPullRequested = false;
        return (bool)$driveServiceResponse->get('wasConsumed');
    }

    /** I13: the runner applied the changes up to the cursor (a `spaceSeq`) */
    public function acknowledgeChanges(DriveWorkingCopy $driveWorkingCopy, int $toCursor): void
    {
        if ($toCursor <= (int)$driveWorkingCopy->changeCursor) {
            return;
        }
        $driveServiceResponse = $this->writeToService('POST', $this->buildCopyPath($driveWorkingCopy) . '/acknowledge', ['toCursor' => $toCursor]);
        $acknowledgedWorkingCopy = $driveServiceResponse->hydrate('driveWorkingCopy', DriveWorkingCopy::class);
        $driveWorkingCopy->changeCursor = $acknowledgedWorkingCopy instanceof DriveWorkingCopy ? (int)$acknowledgedWorkingCopy->changeCursor : $toCursor;
    }

    /** I7 after the host flushed its live sandbox ({@see DriveWorkingCopyListener::beforeWorkingCopyRead()}): what a status shows */
    public function findCurrentEntries(DriveWorkingCopy $driveWorkingCopy): DriveWorkingCopyEntries
    {
        $this->getDriveWorkingCopyListenersService()->notifyBeforeWorkingCopyRead($driveWorkingCopy);
        return $this->findEntries($driveWorkingCopy);
    }

    /** I7: the saved entries of a working copy, by path (as saved; {@see self::findCurrentEntries()} flushes the sandbox first) */
    public function findEntries(DriveWorkingCopy $driveWorkingCopy): DriveWorkingCopyEntries
    {
        $driveServiceResponse = $this->readFromService('GET', $this->buildCopyPath($driveWorkingCopy) . '/entries');
        return $driveServiceResponse->hydrate('entries', DriveWorkingCopyEntries::class) ?? new DriveWorkingCopyEntries();
    }

    /** I7 `path`: the saved entry of one path, null when there is none */
    public function findEntryByPath(DriveWorkingCopy $driveWorkingCopy, string $path): ?DriveWorkingCopyEntry
    {
        $driveServiceResponse = $this->readFromService('GET', $this->buildCopyPath($driveWorkingCopy) . '/entries', ['path' => $path]);
        $driveWorkingCopyEntries = $driveServiceResponse->hydrate('entries', DriveWorkingCopyEntries::class);
        foreach ($driveWorkingCopyEntries?->getElements() ?? [] as $driveWorkingCopyEntry) {
            if ($driveWorkingCopyEntry->path === $path) {
                return $driveWorkingCopyEntry;
            }
        }
        return null;
    }

    /** True for a path the working copy never commits (`.venv`, `node_modules`, `.git`, …; L2 `workingCopyExcludedNames`) */
    public function isExcludedPath(string $path): bool
    {
        $excludedNames = array_flip($this->getDriveServiceSettingsService()->getWorkingCopyExcludedNames());
        foreach (explode('/', $path) as $pathSegment) {
            if (isset($excludedNames[$pathSegment])) {
                return true;
            }
        }
        return false;
    }

    /**
     * I16: the whole content of a staged blob (a string, a stream resource or an iterable of chunks with
     * `$contentLength`), sent with the staged upload's working-copy token
     *
     * @param string|resource|iterable<string> $content
     * @throws Exception
     */
    public function putStagedBlob(DriveStagedBlobUpload $driveStagedBlobUpload, mixed $content, ?int $contentLength = null, ?string $contentMd5 = null): void
    {
        $contentUrl = $driveStagedBlobUpload->contentUrl ?? (DriveServiceClient::CONTENT_PREFIX . '/workingCopies/blobs/' . $driveStagedBlobUpload->driveBlobId . '/content');
        $this->getDriveServiceClient()->sendBytes('PUT', $contentUrl, $content, (string)$driveStagedBlobUpload->workingCopyToken, $contentLength, $contentMd5 !== null ? ['Content-MD5' => $contentMd5] : []);
    }

    /**
     * I17: one part of a staged blob; answers the part's ETag
     *
     * @param string|resource|iterable<string> $content
     * @throws Exception
     */
    public function putStagedBlobPart(DriveStagedBlobUpload $driveStagedBlobUpload, int $partNumber, mixed $content, ?int $contentLength = null, ?string $contentMd5 = null): ?string
    {
        $partUrlPrefix = $driveStagedBlobUpload->partUrlPrefix ?? (DriveServiceClient::CONTENT_PREFIX . '/workingCopies/blobs/' . $driveStagedBlobUpload->driveBlobId . '/parts');
        $driveServiceResponse = $this->getDriveServiceClient()->sendBytes('PUT', $partUrlPrefix . '/' . $partNumber, $content, (string)$driveStagedBlobUpload->workingCopyToken, $contentLength, $contentMd5 !== null ? ['Content-MD5' => $contentMd5] : []);
        $etag = $driveServiceResponse->get('etag');
        return is_string($etag) && $etag !== '' ? $etag : null;
    }

    /**
     * I18: completes a staged blob (state STAGED); repeatable. `$uploadedParts` (Core's
     * {@see ObjectStorageUploadedPart}: number and ETag; the size is not sent) is optional: without it the service lists
     * the parts. They go in part number order.
     *
     * @throws Exception
     */
    public function completeStagedBlob(DriveStagedBlobUpload $driveStagedBlobUpload, ?ObjectStorageUploadedParts $uploadedParts = null): DriveBlob
    {
        $completeUrl = $driveStagedBlobUpload->completeUrl ?? (DriveServiceClient::CONTENT_PREFIX . '/workingCopies/blobs/' . $driveStagedBlobUpload->driveBlobId . '/complete');
        $body = (string)json_encode($uploadedParts !== null ? ['parts' => static::buildPartsBody($uploadedParts)] : new \stdClass(), JSON_UNESCAPED_SLASHES);
        $driveServiceResponse = $this->getDriveServiceClient()->sendBytes('POST', $completeUrl, $body, (string)$driveStagedBlobUpload->workingCopyToken, null, ['Content-Type' => 'application/json']);
        $driveBlob = $driveServiceResponse->hydrate('driveBlob', DriveBlob::class);
        if (!$driveBlob instanceof DriveBlob) {
            throw new BadRequestException(sprintf('The drive service did not answer the staged blob %d.', $driveStagedBlobUpload->driveBlobId));
        }
        return $driveBlob;
    }

    /**
     * The `parts` of I18: `{partNumber, etag}` per part, in part number order
     *
     * @return array<int, array<string, int|string>>
     */
    public static function buildPartsBody(ObjectStorageUploadedParts $uploadedParts): array
    {
        $partsByNumber = [];
        foreach ($uploadedParts->getElements() as $uploadedPart) {
            $partsByNumber[$uploadedPart->partNumber] = ['partNumber' => $uploadedPart->partNumber, 'etag' => $uploadedPart->etag];
        }
        ksort($partsByNumber);
        return array_values($partsByNumber);
    }

    /**
     * I19: the bytes of a restore grant (I14), at most `$maxBytes` (null: the service's own cap)
     *
     * @throws Exception
     */
    public function readRestoreBlob(DriveRestoreGrant $driveRestoreGrant, ?int $maxBytes = null): string
    {
        $driveServiceResponse = $this->getDriveServiceClient()->requestBytes('GET', $driveRestoreGrant->url, [], null, [DriveServiceClient::HEADER_TOKEN => $driveRestoreGrant->workingCopyToken], $maxBytes);
        return (string)$driveServiceResponse->bytes;
    }

    protected function findWorkingCopyOfRoute(string $path): ?DriveWorkingCopy
    {
        try {
            $driveServiceResponse = $this->readFromService('GET', $path);
        } catch (DriveServiceNotFoundException) {
            return null;
        }
        $driveWorkingCopy = $driveServiceResponse->hydrate('driveWorkingCopy', DriveWorkingCopy::class);
        return $driveWorkingCopy instanceof DriveWorkingCopy ? $driveWorkingCopy : null;
    }

    /**
     * @throws BadRequestException
     */
    protected function requireWorkingCopyOfResponse(DriveServiceResponse $driveServiceResponse): DriveWorkingCopy
    {
        $driveWorkingCopy = $driveServiceResponse->hydrate('driveWorkingCopy', DriveWorkingCopy::class);
        if (!$driveWorkingCopy instanceof DriveWorkingCopy) {
            throw new BadRequestException('The drive service answered no working copy.');
        }
        return $driveWorkingCopy;
    }

    protected function buildKeyPath(DriveSpace $driveSpace, string $workingCopyKey): string
    {
        return '/spaces/' . (int)$driveSpace->id . '/workingCopies/' . rawurlencode($workingCopyKey);
    }

    protected function buildCopyPath(DriveWorkingCopy $driveWorkingCopy): string
    {
        return '/workingCopies/' . (int)$driveWorkingCopy->id;
    }

    protected function getDriveWorkingCopyListenersService(): DriveWorkingCopyListenersService
    {
        /** @var DriveWorkingCopyListenersService $driveWorkingCopyListenersService */
        $driveWorkingCopyListenersService = DDDService::instance()->getService(DriveWorkingCopyListenersService::class);
        return $driveWorkingCopyListenersService;
    }

    protected function getDriveServiceSettingsService(): DriveServiceSettingsService
    {
        /** @var DriveServiceSettingsService $driveServiceSettingsService */
        $driveServiceSettingsService = DDDService::instance()->getService(DriveServiceSettingsService::class);
        return $driveServiceSettingsService;
    }
}
