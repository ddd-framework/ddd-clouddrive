<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\AI\Browser;

use DDD\Domain\AI\Entities\Drives\AgentDriveFile;
use DDD\Domain\AI\Entities\AgentSpaces\AgentSpace;
use DDD\Domain\AI\Entities\Browser\Files\BrowserFileSinkContext;
use DDD\Domain\AI\Entities\Browser\Files\BrowserFilesToStore;
use DDD\Domain\AI\Entities\Browser\Files\BrowserFileToStore;
use DDD\Domain\AI\Entities\Browser\Files\BrowserStoredFile;
use DDD\Domain\AI\Entities\Browser\Files\BrowserStoredFiles;
use DDD\Domain\AI\Services\AgentSpaces\AgentSpacesService;
use DDD\Domain\AI\Services\Browser\BrowserFileSink;
use DDD\Domain\AI\Services\Browser\BrowserFileSinksService;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\Uploads\DriveUploadRequest;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileVersion;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileWrite;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileWriteResult;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveWorkingCopy;
use DDD\Domain\CloudDrive\Services\AI\DriveSpaceMountResolverService;
use DDD\Domain\CloudDrive\Services\DriveBlobsService;
use DDD\Domain\CloudDrive\Services\DriveChangesService;
use DDD\Domain\CloudDrive\Services\DriveNodesService;
use DDD\Domain\CloudDrive\Services\DriveSpacesService;
use DDD\Domain\CloudDrive\Services\DriveVersionsService;
use DDD\Domain\CloudDrive\Services\DriveWorkingCopiesService;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\ForbiddenException;
use DDD\Infrastructure\Exceptions\InternalErrorException;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;
use DDD\Infrastructure\Untrusted\UntrustedContentHeaders;
use ReflectionClass;
use Throwable;

/**
 * The drive's file sink of the agent's browser (registers beside ddd-agents and ddd-agent-browser): files that leave
 * the browser (design exports, saved pages, sites and files) land in the own drive of the call's agent space (the
 * scratch drive of an eval case's workspace) in the folder the browser names: `web/<domain>` with `assets/`, `files/`
 * and `pages/<slug>/`, or a folder of the own drive the operator named.
 *
 * Store everything, run nothing: the sink refuses no file type. HTML, SVG (as it came), PDF, Office files, archives
 * and programs are stored; the type is read from the bytes and is the type the drive keeps. The drive delivers such
 * files only through the backend as a download (attachment, nosniff), never inline, and nothing parses them with a
 * script engine. What stays:
 * 1. a safe path in the own drive (plain segments, no `..`); a folder that is not one falls back to `web/<domain>`;
 * 2. the bytes go to the drive as a person's upload does (reserve, store, complete, write with origin UPLOAD); a file
 *    on the disk is sent from the disk, in parts above the drive's single-part size, never whole into memory; equal
 *    bytes share the blob the space holds already;
 * 3. the drive's ingest runs: hash, the space's type policy and quota, the malware scan; a file whose scan has not
 *    decided is `scanPending` (locked until released; {@see findFileStates()} answers the later state), a virus find
 *    is a quarantined file nobody can read (`quarantined` with the reason), a refusal of the drive is the reason;
 * 4. the file is marked as written by a third party (`DriveNode::$isContentUntrusted`), its source is in the version
 *    comment, the browser's tag (`web-download`) is on the node;
 * 5. for the files the agent uses at once (token file, logo) the sink waits within a budget per call until the scan
 *    decided;
 * 6. the working copy of the call's sandbox is marked for a pull ({@see DriveWorkingCopiesService::requestPull()}), so
 *    the shell sees the file in the same turn.
 *
 * The write runs as the signed-in account of the tool call (its rights on the own drive). A host with its own sink
 * overrides this class at the same path; the first sink of the tag wins.
 */
class CloudDriveBrowserFileSinkService extends Service implements BrowserFileSink
{
    /** @var string One folder segment of a target folder: letters, digits, space, dot, dash, underscore; no leading dot */
    public const string FOLDER_SEGMENT_PATTERN = '/^[\p{L}\p{N}_-][\p{L}\p{N} ._-]{0,119}$/u';

    /** @var int Characters of a target folder */
    public const int MAX_FOLDER_CHARACTERS = 1024;

    /** @var string A file name as it is kept: letters, digits, dot, dash, underscore; no leading dot */
    public const string FILE_NAME_PATTERN = '/^[\p{L}\p{N}_-][\p{L}\p{N}._-]{0,119}$/u';

    public const string KIND_DESIGN_TOKENS = 'design-tokens';
    public const string KIND_LOGO = 'logo';
    public const string KIND_STYLESHEETS = 'stylesheets';
    public const string KIND_SCREENSHOTS = 'screenshots';
    public const string KIND_FONTS = 'fonts';
    public const string KIND_DOWNLOAD = 'download';

    /** @var string The token file's name: `web/<site>/design-tokens.json` */
    public const string DESIGN_TOKENS_FILE_NAME = 'design-tokens.json';

    public const string CONTENT_TYPE_JSON = 'application/json';

    /** @var string[][] The extension a name without one gets, by type (the first); other types keep the bare name */
    public const array EXTENSIONS_BY_CONTENT_TYPE = [
        self::CONTENT_TYPE_JSON => ['json'],
        'image/png' => ['png'],
        'image/jpeg' => ['jpg', 'jpeg'],
        'image/gif' => ['gif'],
        'image/webp' => ['webp'],
        'image/avif' => ['avif'],
        'image/svg+xml' => ['svg'],
        'text/css' => ['css'],
        'text/html' => ['html', 'htm'],
        'text/markdown' => ['md'],
        'application/pdf' => ['pdf'],
        'application/zip' => ['zip'],
        'font/woff2' => ['woff2'],
        'font/woff' => ['woff'],
        'font/ttf' => ['ttf'],
        'font/otf' => ['otf'],
        'video/mp4' => ['mp4'],
        'audio/mpeg' => ['mp3'],
    ];

    /** @var int Bytes a part waits in memory before the part copy goes to a temporary file */
    public const int PART_MEMORY_BYTES = 2097152;

    /** @var int[] The pauses before an upload part is sent again; one more failure than pauses ends the write */
    public const array PART_RETRY_DELAYS_SECONDS = [2, 5, 15];

    /** @var int Characters of the version comment that names the source */
    public const int MAX_COMMENT_CHARACTERS = 500;

    /** @var string[] Kinds the agent uses at once: the sink waits for the drive's scan to release them */
    public const array KINDS_WAITING_FOR_SCAN = [self::KIND_DESIGN_TOKENS, self::KIND_LOGO];

    /** @var int Seconds one tool call (conversation and tool) may wait for scans in all, below the tools' own limits */
    public const int SCAN_WAIT_SECONDS_PER_CALL = 45;

    /** @var int Seconds after which a call's wait budget is a new call's (a later call of the same tool) */
    public const int SCAN_WAIT_BUDGET_RESET_SECONDS = 120;

    public const int SCAN_POLL_MICROSECONDS = 500000;

    /** @var string[] Blob states of a write the ingest has not decided yet */
    public const array UNDECIDED_BLOB_STATES = [DriveBlob::STATE_UPLOADING, DriveBlob::STATE_STAGED, DriveBlob::STATE_PENDING];

    /** @var float[] The end of the scan wait budget per call (`<conversationId>:<toolName>`), microtime */
    protected array $scanWaitEndsAtByCallKey = [];

    /**
     * The files the drive of the call holds already under the hashes of the given files (released content of the
     * space, the newest file that is not in the trash): the browser does not fetch them again.
     */
    public function findStoredFiles(BrowserFilesToStore $browserFilesToStore, BrowserFileSinkContext $browserFileSinkContext): BrowserStoredFiles
    {
        $browserStoredFiles = new BrowserStoredFiles();
        $driveSpace = $this->findDriveSpaceOfContext($browserFileSinkContext);
        if ($driveSpace === null) {
            return $browserStoredFiles;
        }
        /** @var DriveBlobsService $driveBlobsService */
        $driveBlobsService = DDDService::instance()->getService(DriveBlobsService::class);
        foreach ($browserFilesToStore->getElements() as $browserFileToStore) {
            $sha256 = (string)$browserFileToStore->sha256;
            if (preg_match('/^[0-9a-f]{64}$/', $sha256) !== 1 || $browserStoredFiles->findBySha256($sha256) !== null) {
                continue;
            }
            $drivePath = $this->findPathOfReleasedContent($driveBlobsService, $driveSpace, $sha256);
            if ($drivePath === null) {
                continue;
            }
            $browserStoredFile = new BrowserStoredFile();
            $browserStoredFile->path = $drivePath;
            $browserStoredFile->sha256 = $sha256;
            $browserStoredFile->state = BrowserStoredFile::STATE_STORED;
            $browserStoredFiles->add($browserStoredFile);
        }
        return $browserStoredFiles;
    }

    /** The path of the newest live file of the space whose version holds the released blob of the hash */
    public function findPathOfReleasedContent(DriveBlobsService $driveBlobsService, DriveSpace $driveSpace, string $sha256): ?string
    {
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            $releasedBlob = $driveBlobsService->findReleasedBlobBySha256((int)$driveSpace->id, $sha256);
            if ($releasedBlob === null) {
                return null;
            }
            /** @var DriveVersionsService $driveVersionsService */
            $driveVersionsService = DDDService::instance()->getService(DriveVersionsService::class);
            $driveNodesService = $this->getDriveNodesService();
            $driveFileVersions = array_reverse($driveVersionsService->findVersionsOfBlob($releasedBlob)->getElements());
            foreach ($driveFileVersions as $driveFileVersion) {
                $driveNode = $driveNodesService->findNodeOfSpace($driveSpace, (int)$driveFileVersion->driveNodeId);
                if ($driveNode instanceof DriveNode && !$driveNode->isTrashed()) {
                    return $driveNodesService->buildPath($driveNode);
                }
            }
            return null;
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
    }

    /**
     * Stores the file in the agent space's drive, or answers why the drive did not take it (quarantine after a virus
     * find, the drive's quota or largest file, a conflict); never throws for a file the drive did not take.
     *
     * @throws InternalErrorException the drive failed (the browser turns it into a refusal and logs it)
     */
    public function storeFile(BrowserFileToStore $browserFileToStore, BrowserFileSinkContext $browserFileSinkContext): BrowserStoredFile
    {
        if ((int)($browserFileSinkContext->agentSpaceId ?? 0) <= 0 && ($browserFileSinkContext->workspaceKey ?? '') === '') {
            return BrowserStoredFile::refused('this conversation has no agent space, so there is no drive to store files in');
        }
        $contentType = $this->detectContentType($browserFileToStore);
        $drivePath = $this->buildDrivePath($browserFileToStore, $contentType);
        $driveSpace = $this->findDriveSpaceOfContext($browserFileSinkContext);
        if ($driveSpace === null) {
            return BrowserStoredFile::refused('the agent space has no drive to store files in');
        }
        try {
            $driveFileWriteResult = $this->writeUntrustedFile($driveSpace, $drivePath, $browserFileToStore, $contentType, $this->buildVersionComment($browserFileToStore));
        } catch (BadRequestException|ForbiddenException $driveRefusal) {
            return BrowserStoredFile::refused('the drive refused the file: ' . mb_substr($driveRefusal->getMessage(), 0, 300), BrowserStoredFile::STATE_FAILED);
        }
        if ($driveFileWriteResult->isConflict) {
            return BrowserStoredFile::refused('the drive kept another version (' . ($driveFileWriteResult->conflictReason ?? 'conflict') . ')', BrowserStoredFile::STATE_FAILED);
        }
        $this->tagNode($driveFileWriteResult->driveNode, $browserFileToStore);
        $scanWaitEndsAt = in_array($browserFileToStore->kind, self::KINDS_WAITING_FOR_SCAN, true) ? $this->findScanWaitEndsAt($browserFileSinkContext) : microtime(true);
        $writtenBlob = $this->findBlobOfWrite($driveFileWriteResult, $scanWaitEndsAt);
        $browserStoredFile = $this->buildStateOfBlob($drivePath, $writtenBlob);
        if ($browserStoredFile->getState() !== BrowserStoredFile::STATE_STORED && $browserStoredFile->getState() !== BrowserStoredFile::STATE_SCAN_PENDING) {
            return $browserStoredFile;
        }
        $this->requestPullOfWorkingCopy($driveSpace, $browserFileSinkContext);
        $browserStoredFile->contentType = $contentType;
        $browserStoredFile->sizeBytes = $browserFileToStore->getSizeBytes();
        $browserStoredFile->sha256 = $browserFileToStore->getOrComputeSha256();
        return $browserStoredFile;
    }

    /**
     * The current state of stored files by path: the blob of each file's newest version decides (released: stored;
     * scan pending or to be repeated: scanPending; a virus find: quarantined; blocked otherwise or gone: failed)
     */
    public function findFileStates(BrowserStoredFiles $browserStoredFiles, BrowserFileSinkContext $browserFileSinkContext): BrowserStoredFiles
    {
        $currentStates = new BrowserStoredFiles();
        $driveSpace = $this->findDriveSpaceOfContext($browserFileSinkContext);
        if ($driveSpace === null) {
            return $currentStates;
        }
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            foreach ($browserStoredFiles->getElements() as $browserStoredFile) {
                $drivePath = (string)$browserStoredFile->path;
                if ($drivePath === '' || $currentStates->findByPath($drivePath) !== null) {
                    continue;
                }
                $driveNode = $this->findNodeOfPath($driveSpace, $drivePath);
                if (!$driveNode instanceof DriveNode || $driveNode->isTrashed()) {
                    $goneFile = BrowserStoredFile::refused('the drive no longer holds the file', BrowserStoredFile::STATE_FAILED);
                    $goneFile->path = $drivePath;
                    $currentStates->add($goneFile);
                    continue;
                }
                $currentState = $this->buildStateOfBlob($drivePath, $this->findLatestBlobOfNode($driveNode));
                $currentStates->add($currentState);
            }
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
        return $currentStates;
    }

    /** The node at a path of the space, trashed ones included (the caller tells them apart) */
    public function findNodeOfPath(DriveSpace $driveSpace, string $drivePath): ?DriveNode
    {
        return $this->getDriveNodesService()->findNodeByPath($driveSpace, $drivePath);
    }

    /** The blob of the node's write head (pending versions included); null when the node has no version */
    public function findLatestBlobOfNode(DriveNode $driveNode): ?DriveBlob
    {
        if ($driveNode->latestVersionId === null) {
            return null;
        }
        /** @var DriveVersionsService $driveVersionsService */
        $driveVersionsService = DDDService::instance()->getService(DriveVersionsService::class);
        $driveFileVersion = $driveVersionsService->find((int)$driveNode->latestVersionId, false);
        if (!$driveFileVersion instanceof DriveFileVersion) {
            return null;
        }
        /** @var DriveBlobsService $driveBlobsService */
        $driveBlobsService = DDDService::instance()->getService(DriveBlobsService::class);
        $driveBlob = $driveBlobsService->find((int)$driveFileVersion->driveBlobId, false);
        return $driveBlob instanceof DriveBlob ? $driveBlob : null;
    }

    /** The browser's state of a file from its blob; no blob (the content did not change) is stored */
    public function buildStateOfBlob(string $drivePath, ?DriveBlob $driveBlob): BrowserStoredFile
    {
        $blobState = $driveBlob?->state ?? DriveBlob::STATE_RELEASED;
        if ($blobState === DriveBlob::STATE_BLOCKED && $driveBlob->isBlockedByScanLimit()) {
            // stored, but above the scanner's limit: locked (the bytes are stored, nothing was found), not failed
            $limitBytes = $driveBlob->scanLimitBytes ?? null;
            $browserStoredFile = BrowserStoredFile::refused(
                'stored but locked: too large for the malware scan ('
                . ($limitBytes !== null ? 'limit ' . static::formatBytes($limitBytes) . ', ' : '')
                . 'file ' . static::formatBytes((int)$driveBlob->sizeBytes)
                . '); nobody can read it until a scan with a higher limit releases it',
                BrowserStoredFile::STATE_LOCKED
            );
            $browserStoredFile->path = $drivePath;
            return $browserStoredFile;
        }
        if ($blobState === DriveBlob::STATE_BLOCKED) {
            $browserStoredFile = $driveBlob->findScanStatus() === DriveBlob::SCAN_STATUS_INFECTED
                ? BrowserStoredFile::refused('quarantined: the malware scan found ' . mb_substr((string)($driveBlob->stateReason ?? 'a threat'), 0, 200) . '; nobody can read the file', BrowserStoredFile::STATE_QUARANTINED)
                : BrowserStoredFile::refused('the drive blocked the file: ' . mb_substr((string)$driveBlob->stateReason, 0, 300), BrowserStoredFile::STATE_FAILED);
            $browserStoredFile->path = $drivePath;
            return $browserStoredFile;
        }
        if (in_array($blobState, [DriveBlob::STATE_FAILED, DriveBlob::STATE_PURGING], true)) {
            $browserStoredFile = BrowserStoredFile::refused('the drive could not keep the file: ' . mb_substr((string)$driveBlob?->stateReason, 0, 300), BrowserStoredFile::STATE_FAILED);
            $browserStoredFile->path = $drivePath;
            return $browserStoredFile;
        }
        $browserStoredFile = new BrowserStoredFile();
        $browserStoredFile->path = $drivePath;
        // undecided, or a scan that failed and is repeated by the drive's maintenance: locked until released
        $browserStoredFile->state = $blobState === DriveBlob::STATE_RELEASED ? BrowserStoredFile::STATE_STORED : BrowserStoredFile::STATE_SCAN_PENDING;
        return $browserStoredFile;
    }

    /** A size for a reason text as the drive's file lines show it (binary units: 256 MB, 1 GB) */
    public static function formatBytes(int $bytes): string
    {
        return AgentDriveFile::formatSize($bytes);
    }

    /** The type read from the first bytes; a token file that is valid JSON is JSON whatever libmagic calls it */
    public function detectContentType(BrowserFileToStore $browserFileToStore): string
    {
        if ($browserFileToStore->kind === self::KIND_DESIGN_TOKENS) {
            $bytes = $browserFileToStore->getBytes();
            if ($bytes !== '' && json_validate($bytes)) {
                return self::CONTENT_TYPE_JSON;
            }
        }
        /** @var BrowserFileSinksService $browserFileSinksService */
        $browserFileSinksService = DDDService::instance()->getService(BrowserFileSinksService::class);
        return UntrustedContentHeaders::normalizeContentType($browserFileSinksService->detectContentType($browserFileToStore->getHeadBytes(), $browserFileToStore->contentType));
    }

    /** `<folder>/<name>`: a drive path without a leading slash */
    public function buildDrivePath(BrowserFileToStore $browserFileToStore, string $contentType): string
    {
        return $this->buildTargetFolder($browserFileToStore) . '/' . $this->buildFileName($browserFileToStore, $contentType);
    }

    /**
     * The browser's `targetFolder` when it is a safe path of the own drive (`web/<domain>/assets`,
     * `web/<domain>/pages/<slug>`, `research/funding`), else `web/<domain>` of the page's (or the file's) address
     */
    public function buildTargetFolder(BrowserFileToStore $browserFileToStore): string
    {
        $targetFolder = trim((string)$browserFileToStore->targetFolder);
        if ($this->isSafeFolder($targetFolder)) {
            return $targetFolder;
        }
        /** @var BrowserFileSinksService $browserFileSinksService */
        $browserFileSinksService = DDDService::instance()->getService(BrowserFileSinksService::class);
        return $browserFileSinksService->buildWebFolder($browserFileToStore->pageUrl ?? $browserFileToStore->sourceUrl);
    }

    /** Whether the folder is plain segments without `.` and `..`, no leading slash */
    public function isSafeFolder(string $folder): bool
    {
        if ($folder === '' || mb_strlen($folder) > self::MAX_FOLDER_CHARACTERS || str_starts_with($folder, '/')) {
            return false;
        }
        foreach (explode('/', $folder) as $segment) {
            if (preg_match(self::FOLDER_SEGMENT_PATTERN, $segment) !== 1 || trim($segment, '.') === '') {
                return false;
            }
        }
        return true;
    }

    /**
     * The browser's name (made safe when it is not a plain name); `design-tokens.json` for the token file; a name
     * without an extension gets the one of its type when the type has one
     */
    public function buildFileName(BrowserFileToStore $browserFileToStore, string $contentType): string
    {
        if ($browserFileToStore->kind === self::KIND_DESIGN_TOKENS) {
            return self::DESIGN_TOKENS_FILE_NAME;
        }
        $fileName = (string)$browserFileToStore->fileName;
        if (preg_match(self::FILE_NAME_PATTERN, $fileName) !== 1) {
            /** @var BrowserFileSinksService $browserFileSinksService */
            $browserFileSinksService = DDDService::instance()->getService(BrowserFileSinksService::class);
            $fileName = $browserFileSinksService->sanitizeFileName($fileName, 'file');
        }
        if ((string)pathinfo($fileName, PATHINFO_EXTENSION) !== '' || !isset(self::EXTENSIONS_BY_CONTENT_TYPE[$contentType])) {
            return $fileName;
        }
        return $fileName . '.' . self::EXTENSIONS_BY_CONTENT_TYPE[$contentType][0];
    }

    /** The version comment: where the bytes came from, and that a web page wrote them */
    public function buildVersionComment(BrowserFileToStore $browserFileToStore): string
    {
        $source = $browserFileToStore->sourceUrl ?? $browserFileToStore->pageUrl ?? 'a web page';
        return mb_substr(sprintf('Browser (%s) from %s; written by a third-party web page, untrusted', (string)$browserFileToStore->kind, $source), 0, self::MAX_COMMENT_CHARACTERS);
    }

    /** The scratch drive of an eval case's workspace, else the own drive of the agent space (found or created) */
    public function findDriveSpaceOfContext(BrowserFileSinkContext $browserFileSinkContext): ?DriveSpace
    {
        $workspaceKey = (string)($browserFileSinkContext->workspaceKey ?? '');
        $agentSpaceId = (int)($browserFileSinkContext->agentSpaceId ?? 0);
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            $scratchDriveSpace = $workspaceKey !== '' ? $this->getDriveSpacesService()->findSpaceByScratchKey($workspaceKey) : null;
            if ($scratchDriveSpace !== null || $agentSpaceId <= 0) {
                return $scratchDriveSpace;
            }
            /** @var AgentSpacesService $agentSpacesService */
            $agentSpacesService = DDDService::instance()->getService(AgentSpacesService::class);
            $agentSpace = $agentSpacesService->find($agentSpaceId, false);
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
        if (!$agentSpace instanceof AgentSpace) {
            return null;
        }
        /** @var DriveSpaceMountResolverService $driveSpaceMountResolverService */
        $driveSpaceMountResolverService = DDDService::instance()->getService(DriveSpaceMountResolverService::class);
        return $driveSpaceMountResolverService->findOrCreateOwnDriveSpace($agentSpace);
    }

    /**
     * A person's upload from content the server holds (bytes or a file on the disk): reserve, store (from the disk, in
     * parts above the drive's single-part size), complete, write (origin UPLOAD, a new version over an existing file,
     * marked untrusted), ingest (hash, type policy, malware scan; in the drive_ingest worker when
     * `CloudDrive.settings.asyncIngest` is on). Content the space holds released already is not sent again. Needs the
     * caller's write right on the space.
     *
     * @throws BadRequestException
     * @throws ForbiddenException
     * @throws InternalErrorException
     */
    public function writeUntrustedFile(DriveSpace $driveSpace, string $drivePath, BrowserFileToStore $browserFileToStore, string $contentType, string $comment): DriveFileWriteResult
    {
        $driveNodesService = $this->getDriveNodesService();
        /** @var DriveBlobsService $driveBlobsService */
        $driveBlobsService = DDDService::instance()->getService(DriveBlobsService::class);
        /** @var DriveVersionsService $driveVersionsService */
        $driveVersionsService = DDDService::instance()->getService(DriveVersionsService::class);
        /** @var DriveChangesService $driveChangesService */
        $driveChangesService = DDDService::instance()->getService(DriveChangesService::class);

        $pathSegments = DriveNodesService::splitPath($drivePath);
        $fileName = (string)array_pop($pathSegments);
        $folderNode = $driveNodesService->findOrCreateFolderPath($driveSpace, implode('/', $pathSegments));
        $driveUploadRequest = new DriveUploadRequest();
        $driveUploadRequest->sizeBytes = $browserFileToStore->getSizeBytes();
        $driveUploadRequest->contentType = $contentType;
        $driveUploadRequest->sha256 = $browserFileToStore->getOrComputeSha256();
        $driveUploadRequest->fileName = $fileName;
        $driveUploadReservation = $driveBlobsService->reserveUpload($driveSpace, $driveUploadRequest);
        $driveBlob = $driveBlobsService->find($driveUploadReservation->driveBlobId, false);
        if (!$driveBlob instanceof DriveBlob) {
            throw new InternalErrorException(sprintf('The reserved blob of %s is missing.', $drivePath));
        }
        if ($driveBlob->state === DriveBlob::STATE_UPLOADING) {
            $this->sendContent($driveBlobsService, $driveBlob, $browserFileToStore);
            $driveBlob = $driveBlobsService->completeUpload($driveBlob);
        }
        $existingNode = $driveNodesService->findChildByName($folderNode, $fileName);
        $driveFileWrite = new DriveFileWrite();
        $driveFileWrite->driveBlobId = (int)$driveBlob->id;
        $driveFileWrite->comment = $comment;
        $driveFileWrite->origin = DriveNode::ORIGIN_UPLOAD;
        $driveFileWrite->isContentUntrusted = true;
        // the base is the newest version read here: a version written between this read and the write is a conflict
        $driveFileWrite->expectedLatestVersionId = $existingNode?->latestVersionId;
        $driveFileWrite->authorAccountId = $driveChangesService->findActingAccountIdOfCurrentCaller();
        $driveFileWrite->onBehalfOfAccountId = $driveChangesService->findOnBehalfOfAccountIdOfCurrentCaller();
        $driveFileWriteResult = $driveVersionsService->writeFile($driveSpace, $folderNode, $fileName, $driveFileWrite);
        if ($driveFileWriteResult->driveFileVersion !== null) {
            $driveVersionsService->ingestVersion($driveFileWriteResult->driveFileVersion, !(bool)$folderNode->isSystem, isBulk: true);
        }
        return $driveFileWriteResult;
    }

    /**
     * Sends the content of a reserved upload: in one stream, or part by part (each part copied from the source into a
     * temporary stream that spills to the disk above `PART_MEMORY_BYTES`). A failed send marks the blob failed (the drive's
     * sweep gives its reserved bytes back) and the failure goes on to the caller.
     *
     * @throws BadRequestException
     * @throws InternalErrorException
     */
    public function sendContent(DriveBlobsService $driveBlobsService, DriveBlob $driveBlob, BrowserFileToStore $browserFileToStore): void
    {
        $sourceStream = $this->openSourceStream($browserFileToStore);
        try {
            $sizeBytes = (int)$driveBlob->sizeBytes;
            if ($driveBlob->multipartUploadId === null) {
                $driveBlobsService->writeUploadContent($driveBlob, $sourceStream, $sizeBytes);
                return;
            }
            $partSizeBytes = $driveBlobsService->findPartSizeBytes($sizeBytes);
            $partCount = max(1, (int)ceil($sizeBytes / $partSizeBytes));
            for ($partNumber = 1; $partNumber <= $partCount; $partNumber++) {
                $partLength = $partNumber < $partCount ? $partSizeBytes : $sizeBytes - ($partCount - 1) * $partSizeBytes;
                $partStream = fopen('php://temp/maxmemory:' . self::PART_MEMORY_BYTES, 'w+b');
                if ($partStream === false) {
                    throw new InternalErrorException('No temporary stream for an upload part.');
                }
                stream_copy_to_stream($sourceStream, $partStream, $partLength);
                try {
                    $this->writePartWithRetries($driveBlobsService, $driveBlob, $partNumber, $partStream, $partLength);
                } finally {
                    fclose($partStream);
                }
            }
        } catch (Throwable $throwable) {
            $driveBlobsService->markFailed($driveBlob, 'the browser sink could not send the content: ' . mb_substr(static::describeThrowableChain($throwable), 0, 900));
            throw $throwable;
        } finally {
            fclose($sourceStream);
        }
    }

    /**
     * One upload part, sent again after a failure (a dropped connection to the object store mid-way through a large
     * file): a part number written twice is replaced, so a repeat is safe. The last failure is rethrown.
     *
     * @param resource $partStream
     * @throws Throwable
     */
    protected function writePartWithRetries(DriveBlobsService $driveBlobsService, DriveBlob $driveBlob, int $partNumber, mixed $partStream, int $partLength): void
    {
        $retryDelaysSeconds = static::PART_RETRY_DELAYS_SECONDS;
        while (true) {
            rewind($partStream);
            try {
                $driveBlobsService->writeUploadPart($driveBlob, $partNumber, $partStream, $partLength);
                return;
            } catch (Throwable $throwable) {
                DDDService::instance()->getLogger()->warning('[CloudDrive] browser sink: upload part failed', [
                    'driveBlobId' => $driveBlob->id,
                    'partNumber' => $partNumber,
                    'retriesLeft' => count($retryDelaysSeconds),
                    'causes' => static::describeThrowableChain($throwable),
                ]);
                if ($retryDelaysSeconds === []) {
                    throw $throwable;
                }
                $this->waitBeforePartRetry((int)array_shift($retryDelaysSeconds));
            }
        }
    }

    /**
     * The exception and every cause behind it (`getPrevious()`), outermost first: a client's generic message (e.g.
     * "Could not contact remote server") often hides the real cause, such as an interrupted system call
     */
    public static function describeThrowableChain(Throwable $throwable): string
    {
        $causeTexts = [];
        for ($cause = $throwable; $cause !== null && count($causeTexts) < 5; $cause = $cause->getPrevious()) {
            $causeTexts[] = (new ReflectionClass($cause))->getShortName() . ': ' . mb_substr($cause->getMessage(), 0, 300);
        }
        return implode(' <- ', $causeTexts);
    }

    /** The pause before a part is sent again (a seam for the tests) */
    protected function waitBeforePartRetry(int $delaySeconds): void
    {
        sleep($delaySeconds);
    }

    /**
     * A readable stream of the content: the file on the disk, or the bytes in a temporary stream
     *
     * @return resource
     * @throws InternalErrorException
     */
    public function openSourceStream(BrowserFileToStore $browserFileToStore): mixed
    {
        $sourceFilePath = $browserFileToStore->getSourceFilePath();
        $sourceStream = $sourceFilePath !== null ? fopen($sourceFilePath, 'rb') : fopen('php://temp/maxmemory:' . self::PART_MEMORY_BYTES, 'w+b');
        if ($sourceStream === false) {
            throw new InternalErrorException('The content of the file to store cannot be read.');
        }
        if ($sourceFilePath === null) {
            fwrite($sourceStream, $browserFileToStore->getBytes());
            rewind($sourceStream);
        }
        return $sourceStream;
    }

    /** Puts the browser's tag (`web-download`) on the written file, beside its other tags */
    protected function tagNode(?DriveNode $driveNode, BrowserFileToStore $browserFileToStore): void
    {
        $tag = (string)($browserFileToStore->tag ?? '');
        if ($driveNode === null || $tag === '' || in_array($tag, $driveNode->getTagList(), true)) {
            return;
        }
        $this->getDriveNodesService()->updateMetadata($driveNode, array_merge($driveNode->getTagList(), [$tag]), null);
    }

    /**
     * The blob of the written version, once the ingest decided it or when the time is up (then still undecided); null
     * when the write made no version (the content did not change)
     */
    protected function findBlobOfWrite(DriveFileWriteResult $driveFileWriteResult, float $scanWaitEndsAt): ?DriveBlob
    {
        $driveFileVersionId = (int)($driveFileWriteResult->driveFileVersion?->id ?? 0);
        if ($driveFileVersionId <= 0) {
            return null;
        }
        /** @var DriveVersionsService $driveVersionsService */
        $driveVersionsService = DDDService::instance()->getService(DriveVersionsService::class);
        /** @var DriveBlobsService $driveBlobsService */
        $driveBlobsService = DDDService::instance()->getService(DriveBlobsService::class);
        while (true) {
            $driveFileVersion = $driveVersionsService->find($driveFileVersionId, false);
            $driveBlob = $driveFileVersion instanceof DriveFileVersion ? $driveBlobsService->find((int)$driveFileVersion->driveBlobId, false) : null;
            if (!$driveBlob instanceof DriveBlob) {
                return null;
            }
            if (!in_array((string)$driveBlob->state, self::UNDECIDED_BLOB_STATES, true) || microtime(true) >= $scanWaitEndsAt) {
                return $driveBlob;
            }
            usleep(self::SCAN_POLL_MICROSECONDS);
        }
    }

    /** The end of the wait budget of this call (shared by every file it stores) */
    protected function findScanWaitEndsAt(BrowserFileSinkContext $browserFileSinkContext): float
    {
        $callKey = (int)($browserFileSinkContext->conversationId ?? 0) . ':' . (string)$browserFileSinkContext->toolName;
        $now = microtime(true);
        $scanWaitEndsAt = $this->scanWaitEndsAtByCallKey[$callKey] ?? null;
        if ($scanWaitEndsAt === null || $now > $scanWaitEndsAt + self::SCAN_WAIT_BUDGET_RESET_SECONDS) {
            $scanWaitEndsAt = $now + self::SCAN_WAIT_SECONDS_PER_CALL;
            $this->scanWaitEndsAtByCallKey[$callKey] = $scanWaitEndsAt;
        }
        return $scanWaitEndsAt;
    }

    /** Marks the working copy of the call's sandbox (its workspace key, else the space's newest) for a pull */
    protected function requestPullOfWorkingCopy(DriveSpace $driveSpace, BrowserFileSinkContext $browserFileSinkContext): void
    {
        /** @var DriveWorkingCopiesService $driveWorkingCopiesService */
        $driveWorkingCopiesService = DDDService::instance()->getService(DriveWorkingCopiesService::class);
        $workspaceKey = (string)($browserFileSinkContext->workspaceKey ?? '');
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            $driveWorkingCopy = $workspaceKey !== ''
                ? $driveWorkingCopiesService->findWorkingCopy($driveSpace, $workspaceKey)
                : null;
            $driveWorkingCopy ??= $driveWorkingCopiesService->findNewestWorkingCopy($driveSpace);
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
        if ($driveWorkingCopy instanceof DriveWorkingCopy) {
            $driveWorkingCopiesService->requestPull($driveWorkingCopy);
        }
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
}
