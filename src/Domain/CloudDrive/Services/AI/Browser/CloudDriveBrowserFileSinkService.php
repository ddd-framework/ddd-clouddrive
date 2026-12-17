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
use DDD\Domain\CloudDrive\Exceptions\DriveTenantUnavailableException;
use DDD\Domain\CloudDrive\Entities\AI\Browser\DriveSinkWriteResult;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\Contexts\DriveCallContext;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveWorkingCopy;
use DDD\Domain\CloudDrive\Services\AI\AgentDriveServiceCallsService;
use DDD\Domain\CloudDrive\Services\AI\DriveSpaceMountResolverService;
use DDD\Domain\CloudDrive\Services\DriveCallContextsService;
use DDD\Domain\CloudDrive\Services\DriveNodesService;
use DDD\Domain\CloudDrive\Services\DriveServiceSettingsService;
use DDD\Domain\CloudDrive\Services\DriveWorkingCopiesService;
use DDD\Domain\Common\Entities\Accounts\Account;
use DDD\Domain\Common\Services\AccountsService;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\ForbiddenException;
use DDD\Infrastructure\Exceptions\InternalErrorException;
use DDD\Infrastructure\Services\AuthService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;
use DDD\Infrastructure\Untrusted\UntrustedContentHeaders;
use ReflectionClass;
use stdClass;
use Throwable;
use DDD\Domain\Base\Repo\DB\Doctrine\Scopes\ScopeBoundServiceStateInterface;
use Symfony\Contracts\Service\ResetInterface;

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
 * 1. a safe path in the own drive (plain segments, a leading dot allowed as in `.agent/web/<domain>`, never `.` or
 *    `..`, no trailing dot or space); a folder that is not one falls back to `web/<domain>`; a path inside a system
 *    folder the drive releases unscanned (`work/`, {@see findUnscannedSystemFolderReason()}) is refused, the fallback
 *    included: foreign web files never skip the malware scan;
 * 2. the bytes go to the drive service as an upload does (F1 reserve, F3/F4 bytes, F5 complete with origin AGENT, as
 *    an agent run saved it, `isContentUntrusted`, `isBulk`); a file on the disk is sent from the disk, in parts when
 *    the reservation asks for parts, never whole into memory; a failed send gives the upload up at once (F8); content the space holds
 *    released already is not fetched again (F6);
 * 3. the drive's ingest runs: hash, the space's type policy and quota, the malware scan (also below `.agent/`: a
 *    system folder whose `scan` is on in the service's `systemFolders`; drive service 0.5.0; `work/`, the sandbox's
 *    scratch, is released unscanned, so the sink never writes there, see 1.); a file whose scan has not
 *    decided is `scanPending` (locked until released; {@see findFileStates()} answers the later state), a virus find
 *    is a quarantined file nobody can read (`quarantined` with the reason), a refusal of the drive is the reason;
 * 4. the file is marked as written by a third party (`DriveNode::$isContentUntrusted`), its source is in the version
 *    comment, the browser's tag (`web-download`) is on the node;
 * 5. for the files the agent uses at once (token file, logo) the sink waits within a budget per call until the scan
 *    decided;
 * 6. the working copy of the call's sandbox is marked for a pull ({@see DriveWorkingCopiesService::requestPull()}), so
 *    the shell sees the file in the same turn.
 *
 * Rights (decision 13): every call runs USER as the operator of the context (`BrowserFileSinkContext::$accountId`, the
 * context the host's provider builds for that account, e.g. the own-drive grant `agentDrive:account:<id>`); only the
 * scratch drive of an eval case runs SYSTEM `system:browser-sink`. The own drive is found or created by the mount
 * resolver (K2/K1). A host with its own sink overrides this class at the same path; the first sink of the tag wins.
 */
class CloudDriveBrowserFileSinkService extends Service implements BrowserFileSink, ScopeBoundServiceStateInterface, ResetInterface
{
    /**
     * @var string One folder segment of a target folder: letters, digits, space, dot, dash, underscore; it may start
     *     with one dot (`.agent`, a name the drive allows), never with a space; it ends with a letter, digit, dash or
     *     underscore, never with a dot or a space (the rule of ddd-agent-browser's web root folder); a segment of dots
     *     only (`.`, `..`) is refused; at most 120 characters
     */
    public const string FOLDER_SEGMENT_PATTERN = '/^(?=.{1,120}$)\.?[\p{L}\p{N}_-](?:[\p{L}\p{N} ._-]*[\p{L}\p{N}_-])?$/u';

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

    /** @var int[] The 4xx of the service's web gateway a part is sent again on (429, 408); the stream is rewound */
    public const array RETRYABLE_GATEWAY_STATUSES = [408, 429];

    /** @var int Characters of the version comment that names the source */
    public const int MAX_COMMENT_CHARACTERS = 500;

    /**
     * @var string[] Kinds the agent uses at once. No longer waited for: the scan is asynchronous on every path into the
     *     drive, such a file is `scanPending` until released (kept for callers that read the list)
     */
    public const array KINDS_WAITING_FOR_SCAN = [self::KIND_DESIGN_TOKENS, self::KIND_LOGO];

    /** @var int Seconds one tool call (conversation and tool) may wait for scans in all, below the tools' own limits */
    public const int SCAN_WAIT_SECONDS_PER_CALL = 45;

    /** @var int Seconds after which a call's wait budget is a new call's (a later call of the same tool) */
    public const int SCAN_WAIT_BUDGET_RESET_SECONDS = 120;

    public const int SCAN_POLL_MICROSECONDS = 500000;

    /** @var string The system job of the scratch drive's calls */
    public const string SYSTEM_JOB = 'browser-sink';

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
        $this->runInSinkContext($browserFileSinkContext, $this->collectStoredFiles(...), $browserFilesToStore, $browserStoredFiles, $driveSpace);
        return $browserStoredFiles;
    }

    /** The released files of the hashes into `$browserStoredFiles` (runs in the sink's context) */
    protected function collectStoredFiles(BrowserFilesToStore $browserFilesToStore, BrowserStoredFiles $browserStoredFiles, DriveSpace $driveSpace): void
    {
        foreach ($browserFilesToStore->getElements() as $browserFileToStore) {
            $sha256 = (string)$browserFileToStore->sha256;
            if (preg_match('/^[0-9a-f]{64}$/', $sha256) !== 1 || $browserStoredFiles->findBySha256($sha256) !== null) {
                continue;
            }
            $releasedNode = $this->findNodeOfReleasedContent($driveSpace, $sha256);
            if ($releasedNode === null) {
                continue;
            }
            $browserStoredFile = $this->buildStateOfBlob($this->buildPathOfNode($releasedNode), null);
            $browserStoredFile->sha256 = $sha256;
            $this->applyDriveReference($browserStoredFile, $releasedNode);
            $browserStoredFiles->add($browserStoredFile);
        }
    }

    /**
     * The path of a live file of the space whose current version holds the released blob of the hash (F6, then C7 for
     * the path of the newest such file); null when the space holds no such content
     */
    public function findPathOfReleasedContent(DriveSpace $driveSpace, string $sha256): ?string
    {
        $releasedNode = $this->findNodeOfReleasedContent($driveSpace, $sha256);
        return $releasedNode !== null ? $this->buildPathOfNode($releasedNode) : null;
    }

    /** The newest live file of the space whose current version holds the released blob of the hash; null when none */
    protected function findNodeOfReleasedContent(DriveSpace $driveSpace, string $sha256): ?DriveNode
    {
        $releasedBlob = $this->getAgentDriveServiceCallsService()->findReleasedBlob((int)$driveSpace->id, $sha256);
        if ($releasedBlob === null) {
            return null;
        }
        $fileItems = $releasedBlob->fileItems;
        usort($fileItems, static fn(stdClass $firstItem, stdClass $secondItem): int => (int)($secondItem->id ?? 0) <=> (int)($firstItem->id ?? 0));
        $driveNodesService = $this->getDriveNodesService();
        foreach ($fileItems as $fileItem) {
            $driveNode = $driveNodesService->findNodeDetails((int)($fileItem->id ?? 0))?->driveNode;
            if ($driveNode instanceof DriveNode && !$driveNode->isTrashed()) {
                return $driveNode;
            }
        }
        return null;
    }

    /** The node's path in its space, without the leading slash (the form the browser's answers name) */
    protected function buildPathOfNode(DriveNode $driveNode): string
    {
        return ltrim($this->getDriveNodesService()->buildPath($driveNode), '/');
    }

    /**
     * Names the node's drive reference (`drive/<id>`, the form of the Agent.Files tools) on a stored file that people
     * can or soon will read (stored, scan pending): the browser's answers name it beside the path and its galleries
     * show it. Browser versions whose stored file has no `reference` (before 0.10.0) get nothing.
     */
    protected function applyDriveReference(BrowserStoredFile $browserStoredFile, ?DriveNode $driveNode): BrowserStoredFile
    {
        if (!property_exists($browserStoredFile, 'reference') || $driveNode === null || (int)($driveNode->id ?? 0) <= 0) {
            return $browserStoredFile;
        }
        if (!in_array($browserStoredFile->getState(), [BrowserStoredFile::STATE_STORED, BrowserStoredFile::STATE_SCAN_PENDING], true)) {
            return $browserStoredFile;
        }
        $browserStoredFile->reference = $driveNode->buildReference();
        return $browserStoredFile;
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
        return $this->runInSinkContext($browserFileSinkContext, $this->storeFileInSpace(...), $driveSpace, $drivePath, $contentType, $browserFileToStore, $browserFileSinkContext);
    }

    /**
     * Stores the file at the path of the space under the sink's context: the write, the tag, the wait for the scan
     * of the kinds the agent uses at once, the pull of the sandbox's working copy
     *
     * @throws InternalErrorException
     */
    protected function storeFileInSpace(DriveSpace $driveSpace, string $drivePath, string $contentType, BrowserFileToStore $browserFileToStore, BrowserFileSinkContext $browserFileSinkContext): BrowserStoredFile
    {
        $unscannedFolderReason = $this->findUnscannedSystemFolderReason($drivePath);
        if ($unscannedFolderReason !== null) {
            $refusedFile = BrowserStoredFile::refused($unscannedFolderReason);
            $refusedFile->path = $drivePath;
            return $refusedFile;
        }
        try {
            $sinkWriteResult = $this->writeUntrustedFile($driveSpace, $drivePath, $browserFileToStore, $contentType, $this->buildVersionComment($browserFileToStore));
        } catch (BadRequestException|ForbiddenException $driveRefusal) {
            return BrowserStoredFile::refused('the drive refused the file: ' . mb_substr($driveRefusal->getMessage(), 0, 300), BrowserStoredFile::STATE_FAILED);
        }
        if ($sinkWriteResult->isConflict) {
            return BrowserStoredFile::refused('the drive kept another version (' . ($sinkWriteResult->conflictReason ?? 'conflict') . ')', BrowserStoredFile::STATE_FAILED);
        }
        $this->tagNode($sinkWriteResult->driveNode, $browserFileToStore);
        // the state right after the write, never a wait for the scan: a file is `scanPending` until the drive released it
        $scanWaitEndsAt = microtime(true);
        $writtenBlob = $this->findBlobOfWrite($driveSpace, $sinkWriteResult->writtenVersionId, $scanWaitEndsAt);
        $browserStoredFile = $this->buildStateOfBlob($drivePath, $writtenBlob);
        if ($browserStoredFile->getState() !== BrowserStoredFile::STATE_STORED && $browserStoredFile->getState() !== BrowserStoredFile::STATE_SCAN_PENDING) {
            return $browserStoredFile;
        }
        $this->requestPullOfWorkingCopy($driveSpace, $browserFileSinkContext);
        $browserStoredFile->contentType = $contentType;
        $browserStoredFile->sizeBytes = $browserFileToStore->getSizeBytes();
        $browserStoredFile->sha256 = $browserFileToStore->getOrComputeSha256();
        return $this->applyDriveReference($browserStoredFile, $sinkWriteResult->driveNode);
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
        $this->runInSinkContext($browserFileSinkContext, $this->collectFileStates(...), $browserStoredFiles, $currentStates, $driveSpace);
        return $currentStates;
    }

    /** The current state of each stored file into `$currentStates` (runs in the sink's context) */
    protected function collectFileStates(BrowserStoredFiles $browserStoredFiles, BrowserStoredFiles $currentStates, DriveSpace $driveSpace): void
    {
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
            $this->applyDriveReference($currentState, $driveNode);
            $currentStates->add($currentState);
        }
    }

    /** The node at a path of the space, trashed ones included (the caller tells them apart) */
    public function findNodeOfPath(DriveSpace $driveSpace, string $drivePath): ?DriveNode
    {
        return $this->getDriveNodesService()->findNodeByPath($driveSpace, $drivePath);
    }

    /**
     * The blob facts of the node's write head (pending versions included, D5): a blob with state and reason code (no
     * storage facts); null when the node has no version
     */
    public function findLatestBlobOfNode(DriveNode $driveNode): ?DriveBlob
    {
        if ($driveNode->latestVersionId === null) {
            return null;
        }
        return $this->findBlobOfVersion((int)$driveNode->driveSpaceId, (int)$driveNode->latestVersionId);
    }

    /** The blob facts of a version as D5 answers them (state, reason code, created at); null when it is gone */
    public function findBlobOfVersion(int $driveSpaceId, int $driveFileVersionId): ?DriveBlob
    {
        $versionState = $this->getAgentDriveServiceCallsService()->findVersionStates([$driveFileVersionId], $driveSpaceId)[$driveFileVersionId] ?? null;
        return $versionState !== null ? static::buildBlobOfVersionState($versionState) : null;
    }

    /** A blob with the facts of a D5 version state */
    public static function buildBlobOfVersionState(stdClass $versionState): DriveBlob
    {
        $driveBlob = new DriveBlob();
        $driveBlob->id = (int)($versionState->driveFileVersion->driveBlobId ?? 0);
        $driveBlob->state = isset($versionState->blobState) ? (string)$versionState->blobState : null;
        $driveBlob->stateReasonCode = isset($versionState->blobStateReasonCode) ? (string)$versionState->blobStateReasonCode : null;
        $driveBlob->sizeBytes = isset($versionState->driveFileVersion->sizeBytes) ? (int)$versionState->driveFileVersion->sizeBytes : null;
        return $driveBlob;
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
                ? BrowserStoredFile::refused('quarantined: the malware scan found ' . mb_substr(static::describeFindingOfBlob($driveBlob), 0, 200) . '; nobody can read the file', BrowserStoredFile::STATE_QUARANTINED)
                : BrowserStoredFile::refused('the drive blocked the file: ' . mb_substr(static::describeBlobReason($driveBlob, 'blocked'), 0, 300), BrowserStoredFile::STATE_FAILED);
            $browserStoredFile->path = $drivePath;
            return $browserStoredFile;
        }
        if (in_array($blobState, [DriveBlob::STATE_FAILED, DriveBlob::STATE_PURGING], true)) {
            $browserStoredFile = BrowserStoredFile::refused('the drive could not keep the file: ' . mb_substr(static::describeBlobReason($driveBlob, 'failed'), 0, 300), BrowserStoredFile::STATE_FAILED);
            $browserStoredFile->path = $drivePath;
            return $browserStoredFile;
        }
        $browserStoredFile = new BrowserStoredFile();
        $browserStoredFile->path = $drivePath;
        // undecided, or a scan that failed and is repeated by the drive's maintenance: locked until released
        $browserStoredFile->state = $blobState === DriveBlob::STATE_RELEASED ? BrowserStoredFile::STATE_STORED : BrowserStoredFile::STATE_SCAN_PENDING;
        return $browserStoredFile;
    }

    /**
     * The reason of a blob's state: its text where the answer carried one, else the text of its reason code
     * ({@see DriveBlob::findReadableStateReason()}), else the fallback
     */
    public static function describeBlobReason(?DriveBlob $driveBlob, string $fallback): string
    {
        return $driveBlob?->findReadableStateReason() ?? $fallback;
    }

    /**
     * What the scan found: the scanner's finding where the answer carried one (a single-tenant drive service), else
     * "malware" — a multi-tenant service sends only the outcome (`SCAN_INFECTED`), never the signature
     */
    public static function describeFindingOfBlob(?DriveBlob $driveBlob): string
    {
        $stateReason = trim((string)($driveBlob?->stateReason ?? ''));
        return $stateReason !== '' ? $stateReason : 'malware';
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
        // a trailing slash (`.agent/web/<domain>/pages/<page>/`) names the same folder
        $targetFolder = rtrim(trim((string)$browserFileToStore->targetFolder), '/');
        if ($this->isSafeFolder($targetFolder)) {
            return $targetFolder;
        }
        /** @var BrowserFileSinksService $browserFileSinksService */
        $browserFileSinksService = DDDService::instance()->getService(BrowserFileSinksService::class);
        return $browserFileSinksService->buildWebFolder($browserFileToStore->pageUrl ?? $browserFileToStore->sourceUrl);
    }

    /**
     * Why the sink does not write to the path, or null: its first segment is a system folder whose files the drive
     * releases without a malware scan ({@see DriveServiceSettingsService::getUnscannedSystemFolderNames()}: `scan`
     * false in the service's `systemFolders`; settings without `scan` or not readable: every system folder except
     * `.agent`, always `work`). Web files are foreign bytes: a folder that skips the scan is refused, never used.
     */
    public function findUnscannedSystemFolderReason(string $drivePath): ?string
    {
        $firstSegment = explode('/', ltrim($drivePath, '/'), 2)[0];
        if ($firstSegment === '' || !in_array($firstSegment, $this->getDriveServiceSettingsService()->getUnscannedSystemFolderNames(), true)) {
            return null;
        }
        return sprintf(
            'the folder %s/ is a system folder whose files the drive releases without a malware scan, so web files are never stored there; name a folder outside it (e.g. web/<domain>)',
            $firstSegment
        );
    }

    /** Whether the folder is plain segments (a leading dot allowed) without `.`, `..` or empty ones, no leading slash */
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

    /** The scratch drive of an eval case's workspace (K2), else the own drive of the agent space (K2/K1, found or created) */
    public function findDriveSpaceOfContext(BrowserFileSinkContext $browserFileSinkContext): ?DriveSpace
    {
        $scratchDriveSpace = $this->findScratchDriveSpaceOfContext($browserFileSinkContext);
        $agentSpaceId = (int)($browserFileSinkContext->agentSpaceId ?? 0);
        if ($scratchDriveSpace !== null || $agentSpaceId <= 0) {
            return $scratchDriveSpace;
        }
        // the agent space is read as the job's record (the browser's download worker runs without row rights)
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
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

    /** The scratch drive of the context's eval workspace (`evalScratch:<workspaceKey>`); null outside an eval case */
    public function findScratchDriveSpaceOfContext(BrowserFileSinkContext $browserFileSinkContext): ?DriveSpace
    {
        $workspaceKey = (string)($browserFileSinkContext->workspaceKey ?? '');
        if ($workspaceKey === '') {
            return null;
        }
        return $this->getAgentDriveServiceCallsService()->findSpaceByKey(DriveSpaceMountResolverService::buildScratchSpaceKey($workspaceKey), static::SYSTEM_JOB);
    }

    /**
     * Runs the drive calls of `$callback` in the sink's context (decision 13): SYSTEM `system:browser-sink` for the
     * scratch drive of an eval case, else USER as the operator of the context (the host provider's context of
     * `BrowserFileSinkContext::$accountId`); without an operator the drive refuses what needs a right.
     *
     * `$arguments` go to the callback.
     *
     * @template T
     * @param callable(mixed ...): T $callback
     * @return T
     */
    public function runInSinkContext(BrowserFileSinkContext $browserFileSinkContext, callable $callback, mixed ...$arguments): mixed
    {
        $driveCallContextsService = $this->getDriveCallContextsService();
        if ($this->findScratchDriveSpaceOfContext($browserFileSinkContext) !== null) {
            return $driveCallContextsService->runWithContext(DriveCallContext::forSystem(static::SYSTEM_JOB), $callback, ...$arguments);
        }
        return $driveCallContextsService->runWithContext($this->buildOperatorContext($browserFileSinkContext), $callback, ...$arguments);
    }

    /**
     * The USER context of the context's operator, as the host's call context provider builds it. An operator that does
     * not resolve (no account, the account gone) is refused: the sink never writes as nobody.
     *
     * @throws ForbiddenException
     */
    public function buildOperatorContext(BrowserFileSinkContext $browserFileSinkContext): DriveCallContext
    {
        $operatorAccount = $this->findOperatorAccount((int)($browserFileSinkContext->accountId ?? 0));
        if (!$operatorAccount instanceof Account) {
            throw new ForbiddenException(sprintf('The operator of this download (account %d) no longer exists.', (int)($browserFileSinkContext->accountId ?? 0)));
        }
        $driveCallContextsService = $this->getDriveCallContextsService();
        $driveCallContext = $driveCallContextsService->getDriveCallContextProvider()->buildCallContext($operatorAccount);
        $driveCallContext->mode = DriveCallContext::MODE_USER;
        // in the operator's own request: whom it acts for (an agent's operator, an impersonated partner) is kept
        $authAccount = AuthService::instance()->getAccount();
        if ($operatorAccount !== null && $authAccount !== null && isset($authAccount->id) && (int)$authAccount->id === (int)$operatorAccount->id) {
            $driveCallContext->onBehalfOfPrincipalKey ??= $driveCallContextsService->findOnBehalfOfPrincipalKey();
        }
        return $driveCallContext;
    }

    /** The operator's account: the signed-in one when it is the operator, else read as the job's record */
    protected function findOperatorAccount(int $accountId): ?Account
    {
        if ($accountId <= 0) {
            return null;
        }
        $authAccount = AuthService::instance()->getAccount();
        if ($authAccount !== null && isset($authAccount->id) && (int)$authAccount->id === $accountId) {
            return $authAccount;
        }
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            /** @var AccountsService $accountsService */
            $accountsService = DDDService::instance()->getService(AccountsService::class);
            $operatorAccount = $accountsService->find($accountId, false);
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
        return $operatorAccount instanceof Account ? $operatorAccount : null;
    }

    /**
     * An upload from content the server holds (bytes or a file on the disk), under the current context:
     * F1 reserve (content the space holds released already is not sent again), F3 or F4 per part (from the disk, the
     * parts the reservation names), F5 complete into the path (folders created, origin AGENT, marked untrusted,
     * `isBulk` for the bulk ingest of the service, compare and set on the newest version read here). A failed send
     * gives the upload up at once (F8). Needs the context's write right on the space.
     *
     * @throws BadRequestException
     * @throws ForbiddenException
     * @throws InternalErrorException
     */
    public function writeUntrustedFile(DriveSpace $driveSpace, string $drivePath, BrowserFileToStore $browserFileToStore, string $contentType, string $comment): DriveSinkWriteResult
    {
        $agentDriveServiceCallsService = $this->getAgentDriveServiceCallsService();
        $pathSegments = preg_split('#/+#', trim($drivePath, '/'), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $fileName = (string)array_pop($pathSegments);
        $folderPath = implode('/', $pathSegments);
        $existingNode = $this->findNodeOfPath($driveSpace, $drivePath);
        $existingNode = $existingNode instanceof DriveNode && !$existingNode->isTrashed() ? $existingNode : null;
        $reservation = $agentDriveServiceCallsService->reserveUpload((int)$driveSpace->id, [
            'sizeBytes' => $browserFileToStore->getSizeBytes(),
            'contentType' => $contentType,
            'sha256' => $browserFileToStore->getOrComputeSha256(),
            'fileName' => $fileName,
        ]);
        $driveBlobId = (int)($reservation->driveBlobId ?? 0);
        if ($driveBlobId <= 0) {
            throw new InternalErrorException(sprintf('The drive reserved no upload for %s.', $drivePath));
        }
        if (!($reservation->isContentKnown ?? false)) {
            $this->sendContent($reservation, $browserFileToStore);
        }
        // the base is the newest version read here: a version written between this read and the write is a conflict
        $previousVersionId = $existingNode?->latestVersionId !== null ? (int)$existingNode->latestVersionId : null;
        $driveNodeWriteAnswer = $agentDriveServiceCallsService->completeUpload(
            $driveBlobId,
            $folderPath,
            $fileName,
            $comment,
            $previousVersionId,
            ['origin' => DriveNode::ORIGIN_AGENT, 'isContentUntrusted' => true, 'isBulk' => true]
        );
        $writtenNode = $driveNodeWriteAnswer->driveNode;
        $isConflict = $driveNodeWriteAnswer->isConflict;
        $conflictReason = $driveNodeWriteAnswer->conflictReason;
        $sinkWriteResult = new DriveSinkWriteResult();
        $sinkWriteResult->driveNode = $writtenNode;
        $sinkWriteResult->isConflict = $isConflict;
        $sinkWriteResult->conflictReason = $conflictReason;
        $writtenVersionId = $writtenNode?->latestVersionId !== null ? (int)$writtenNode->latestVersionId : null;
        $sinkWriteResult->writtenVersionId = !$isConflict && $writtenVersionId !== $previousVersionId ? $writtenVersionId : null;
        return $sinkWriteResult;
    }

    /**
     * Sends the content of a reserved upload: in one PUT (F3), or part by part (F4; each part copied from the source
     * into a temporary stream that spills to the disk above `PART_MEMORY_BYTES`). A failed send gives the upload up on
     * the service (F8: FAILED, its reserved bytes back at once) and the failure goes on to the caller.
     *
     * @throws BadRequestException
     * @throws InternalErrorException
     */
    public function sendContent(stdClass $reservation, BrowserFileToStore $browserFileToStore): void
    {
        $sourceStream = $this->openSourceStream($browserFileToStore);
        try {
            $sizeBytes = (int)($reservation->sizeBytes ?? $browserFileToStore->getSizeBytes());
            $partCount = (int)($reservation->partCount ?? 0);
            if ($partCount <= 0 || !isset($reservation->partUploadUrlPrefix)) {
                $this->sendWithRetries($reservation, null, $sourceStream, $sizeBytes);
                return;
            }
            $partSizeBytes = max(1, (int)($reservation->partSizeBytes ?? $sizeBytes));
            $uploadedPartNumbers = array_map('intval', is_array($reservation->uploadedPartNumbers ?? null) ? $reservation->uploadedPartNumbers : []);
            for ($partNumber = 1; $partNumber <= $partCount; $partNumber++) {
                $partLength = $partNumber < $partCount ? $partSizeBytes : $sizeBytes - ($partCount - 1) * $partSizeBytes;
                $partStream = fopen('php://temp/maxmemory:' . self::PART_MEMORY_BYTES, 'w+b');
                if ($partStream === false) {
                    throw new InternalErrorException('No temporary stream for an upload part.');
                }
                stream_copy_to_stream($sourceStream, $partStream, $partLength);
                try {
                    if (!in_array($partNumber, $uploadedPartNumbers, true)) {
                        $this->sendWithRetries($reservation, $partNumber, $partStream, $partLength);
                    }
                } finally {
                    fclose($partStream);
                }
            }
        } catch (Throwable $throwable) {
            $this->cancelFailedUpload((int)($reservation->driveBlobId ?? 0), $throwable);
            throw $throwable;
        } finally {
            fclose($sourceStream);
        }
    }

    /**
     * Gives up an upload whose send failed (F8); a cancel that fails too is logged beside the send's failure, which
     * the caller gets
     */
    protected function cancelFailedUpload(int $driveBlobId, Throwable $sendFailure): void
    {
        if ($driveBlobId <= 0) {
            return;
        }
        try {
            $this->getAgentDriveServiceCallsService()->cancelUpload($driveBlobId);
        } catch (Throwable $cancelFailure) {
            DDDService::instance()->getLogger()->warning('[CloudDrive] browser sink: a failed upload could not be cancelled (the service sweeps it later)', [
                'driveBlobId' => $driveBlobId,
                'sendFailure' => static::describeThrowableChain($sendFailure),
                'cancelFailure' => static::describeThrowableChain($cancelFailure),
            ]);
        }
    }

    /**
     * The whole content (`$partNumber` null, F3) or one part (F4), sent again after a failure (a dropped connection
     * mid-way through a large file): a second PUT replaces the first, so a repeat is safe. The last failure is
     * rethrown.
     *
     * @param resource $contentStream
     * @throws Throwable
     */
    protected function sendWithRetries(stdClass $reservation, ?int $partNumber, mixed $contentStream, int $contentLength): void
    {
        $retryDelaysSeconds = static::PART_RETRY_DELAYS_SECONDS;
        while (true) {
            rewind($contentStream);
            try {
                $this->getAgentDriveServiceCallsService()->sendUploadBytes($reservation, $contentStream, $contentLength, $partNumber);
                return;
            } catch (Throwable $throwable) {
                DDDService::instance()->getLogger()->warning('[CloudDrive] browser sink: upload bytes failed', [
                    'driveBlobId' => $reservation->driveBlobId ?? null,
                    'partNumber' => $partNumber,
                    'retriesLeft' => count($retryDelaysSeconds),
                    'causes' => static::describeThrowableChain($throwable),
                ]);
                if ($retryDelaysSeconds === [] || !static::isRetryableSendFailure($throwable)) {
                    throw $throwable;
                }
                $this->waitBeforePartRetry((int)array_shift($retryDelaysSeconds));
            }
        }
    }

    /**
     * Whether a failed send may succeed when sent again: no answer, a 5xx, or a refusal of the service's web gateway
     * before it read the body (429 over a limit or no free slot, 408 a body too slow); not when the service refused the
     * bytes or the token (every other 4xx), and not on a multi-tenant service's 503 `TENANT_UNAVAILABLE` (the tenant
     * stays out longer than the part's retries wait)
     */
    public static function isRetryableSendFailure(Throwable $throwable): bool
    {
        if ($throwable instanceof DriveTenantUnavailableException) {
            return false;
        }
        $serviceStatus = property_exists($throwable, 'serviceStatus') ? (int)($throwable->serviceStatus ?? 0) : 0;
        return $serviceStatus === 0 || $serviceStatus >= 500 || in_array($serviceStatus, static::RETRYABLE_GATEWAY_STATUSES, true);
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
     * The blob facts of the written version (D5), once the ingest decided it or when the time is up (then still
     * undecided); null when the write made no version (the content did not change)
     */
    protected function findBlobOfWrite(DriveSpace $driveSpace, ?int $writtenVersionId, float $scanWaitEndsAt): ?DriveBlob
    {
        if ($writtenVersionId === null || $writtenVersionId <= 0) {
            return null;
        }
        while (true) {
            $driveBlob = $this->findBlobOfVersion((int)$driveSpace->id, $writtenVersionId);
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

    /** Marks the working copy of the call's sandbox (its workspace key, else the space's newest) for a pull (I15) */
    protected function requestPullOfWorkingCopy(DriveSpace $driveSpace, BrowserFileSinkContext $browserFileSinkContext): void
    {
        /** @var DriveWorkingCopiesService $driveWorkingCopiesService */
        $driveWorkingCopiesService = DDDService::instance()->getService(DriveWorkingCopiesService::class);
        $workspaceKey = (string)($browserFileSinkContext->workspaceKey ?? '');
        // I2 / I3 under the sink's context
        $driveWorkingCopy = $workspaceKey !== ''
            ? $driveWorkingCopiesService->findWorkingCopy($driveSpace, $workspaceKey)
            : null;
        $driveWorkingCopy ??= $driveWorkingCopiesService->findNewestWorkingCopy($driveSpace);
        if ($driveWorkingCopy instanceof DriveWorkingCopy) {
            $driveWorkingCopiesService->requestPull($driveWorkingCopy);
        }
    }

    protected function getAgentDriveServiceCallsService(): AgentDriveServiceCallsService
    {
        /** @var AgentDriveServiceCallsService $agentDriveServiceCallsService */
        $agentDriveServiceCallsService = DDDService::instance()->getService(AgentDriveServiceCallsService::class);
        return $agentDriveServiceCallsService;
    }

    protected function getDriveCallContextsService(): DriveCallContextsService
    {
        /** @var DriveCallContextsService $driveCallContextsService */
        $driveCallContextsService = DDDService::instance()->getService(DriveCallContextsService::class);
        return $driveCallContextsService;
    }

    protected function getDriveNodesService(): DriveNodesService
    {
        /** @var DriveNodesService $driveNodesService */
        $driveNodesService = DDDService::instance()->getService(DriveNodesService::class);
        return $driveNodesService;
    }

    protected function getDriveServiceSettingsService(): DriveServiceSettingsService
    {
        /** @var DriveServiceSettingsService $driveServiceSettingsService */
        $driveServiceSettingsService = DDDService::instance()->getService(DriveServiceSettingsService::class);
        return $driveServiceSettingsService;
    }

    /** The scan wait budgets are keyed by conversation ids of the scope database: forgotten on a scope switch */
    public function resetStateForScopeChange(): void
    {
        $this->scanWaitEndsAtByCallKey = [];
    }

    /** The scan wait budgets of the previous job: forgotten before a new worker job (the messenger resets services after each message) and a new request of a long-running runtime */
    public function reset(): void
    {
        $this->scanWaitEndsAtByCallKey = [];
    }
}
