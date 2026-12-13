<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\AI\FileSink;

use DDD\Domain\AI\Entities\AgentSpaces\AgentSpace;
use DDD\Domain\AI\Entities\Files\AgentFileSinkContext;
use DDD\Domain\AI\Entities\Files\AgentFileToStore;
use DDD\Domain\AI\Entities\Files\AgentStoredFile;
use DDD\Domain\AI\Services\AgentSpaces\AgentSpacesService;
use DDD\Domain\AI\Services\Files\AgentFileSink;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\AI\FileSink\DriveAgentFileSinkWrite;
use DDD\Domain\CloudDrive\Entities\AI\FileSink\DriveAgentFileSinkWriteSlot;
use DDD\Domain\CloudDrive\Entities\Contexts\DriveCallContext;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\Versions\DriveNodeWriteAnswer;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveWorkingCopy;
use DDD\Domain\CloudDrive\Services\AI\AgentDriveServiceCallsService;
use DDD\Domain\CloudDrive\Services\AI\DriveSpaceMountResolverService;
use DDD\Domain\CloudDrive\Services\DriveCallContextsService;
use DDD\Domain\CloudDrive\Services\DriveNodesService;
use DDD\Domain\CloudDrive\Services\DriveServiceSettingsService;
use DDD\Domain\CloudDrive\Services\DriveWorkingCopiesService;
use DDD\Domain\Common\Entities\Accounts\Account;
use DDD\Domain\Common\Services\AccountsService;
use DDD\Domain\Base\Repo\DB\Doctrine\Scopes\ScopeBoundServiceStateInterface;
use DDD\Infrastructure\Cache\Cache;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\ForbiddenException;
use DDD\Infrastructure\Exceptions\InternalErrorException;
use DDD\Infrastructure\Exceptions\NotFoundException;
use DDD\Infrastructure\Exceptions\ServiceUnavailableException;
use DDD\Infrastructure\Services\AuthService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Services\Service;
use stdClass;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;

/**
 * The drive's sink of the files the agent's tools MAKE (ddd-agents' {@see AgentFileSink}; first user: the image
 * tools): the file lands in the own drive of the call's agent space (the scratch drive of an eval case's workspace) in
 * the folder it names, a VISIBLE and permanent folder (no system folder, no expiry), under a free name (`name (2).png`).
 *
 * Modelled on the browser's sink (`CloudDriveBrowserFileSinkService`): F1 reserve (content the space holds released
 * already is not sent again), F3 one PUT of the bytes (a tool's file is in memory), F5 complete with origin AGENT and
 * the file's untrusted flag, the drive's scan waited for inside the complete up to the file's `scanWaitSeconds`; then
 * the description and the tags (C11). A failed send gives the upload up (F8). The AI mark is the file's bytes' own
 * (XMP the drive reads at the ingest, `DriveNode::$aiImageKind`); a picture that carries a provider's C2PA manifest
 * keeps it and is marked by its tags and version comment (the description holds only its subject).
 *
 * Rights: USER as the context's operator (the host provider's context of that account; never as nobody); the scratch
 * drive of an eval case runs SYSTEM `system:agent-file-sink`. A file the drive refuses (type policy, quota, largest
 * file, a conflict) is a refused answer; a drive that fails throws.
 *
 * Write slots: waves of tool runs (12 per conversation tree in ddd-agents, many trees and operators on a host with
 * dozens of turn workers) storing pictures at once would hold most of the drive service's slots and leave none for
 * the agent's shell and the person's reads. A store therefore takes one of the host's
 * `CloudDrive.settings.agentFileSink.maxConcurrentWrites` write slots first (default
 * {@see DEFAULT_MAX_CONCURRENT_WRITES}; cache locks, across the host's processes), waiting up to `writeSlotWaitSeconds`
 * (default {@see DEFAULT_WRITE_SLOT_WAIT_SECONDS}) for one; after that wait, or without a cache that holds locks, it
 * writes without a slot (the client waits for a busy drive itself, `DriveServiceClient`). The slot covers only the
 * write's short calls (reserve, bytes, complete without a scan wait, tags): the scan is waited for afterwards, outside
 * the slot, by short reads of the blob's state ({@see waitForScanOfStoredFile()}), so a slot turns over in seconds.
 *
 * The sandbox: a written file marks the working copy of the context's workspace (else the space's newest) for a pull
 * ({@see requestPullOfWorkingCopy()}), so the shell's next call in the same turn has it (a build script that refers to
 * the picture's path); without the mark only the next turn pulled it.
 *
 * Calls per file: a wave of pictures goes into one folder, so the process keeps the folder's node id
 * ({@see FOLDER_MEMO_SECONDS}, learnt from the first lookup or the first written file) and whether the context's
 * workspace has an eval scratch drive ({@see SCRATCH_SPACE_MEMO_SECONDS}); the state of a written file comes from the
 * list item the metadata (else the complete) answer carries ({@see buildBlobOfWriteAnswer()}), a separate read of the
 * blob only when that answer cannot tell (blocked or failed: the reason, an older service without the item). Both
 * memos are emptied on a database scope switch and per worker job (`kernel.reset`). A file: free name, reserve, bytes, complete, tags,
 * pull mark (find the working copy, mark it): seven calls, the scan reads after them.
 */
class CloudDriveAgentFileSinkService extends Service implements AgentFileSink, ScopeBoundServiceStateInterface, ResetInterface
{
    /** @var string The system job of the scratch drive's calls */
    public const string SYSTEM_JOB = 'agent-file-sink';

    /** @var string One folder segment: letters, digits, space, dot, dash, underscore; no leading dot (visible folders only) */
    public const string FOLDER_SEGMENT_PATTERN = '/^(?=.{1,120}$)[\p{L}\p{N}_-](?:[\p{L}\p{N} ._-]*[\p{L}\p{N}_-])?$/u';

    /** @var string A file name: letters, digits, space, dot, dash, underscore, round brackets; no leading dot */
    public const string FILE_NAME_PATTERN = '/^[\p{L}\p{N}_-][\p{L}\p{N} ._()-]{0,159}$/u';

    /**
     * @var int Characters of the version comment (the service keeps 2000): the provenance of a file a tool made (an AI
     *     picture's whole prompt, model, kind), kept with the version and not read by the drive's search
     */
    public const int MAX_COMMENT_CHARACTERS = 2000;

    /** @var int Characters of the description */
    public const int MAX_DESCRIPTION_CHARACTERS = 2000;

    /** @var int Stores of the host that write to the drive at once (`agentFileSink.maxConcurrentWrites`; 0 = no limit) */
    public const int DEFAULT_MAX_CONCURRENT_WRITES = 4;

    /** @var int The longest wait of a store for a write slot (`agentFileSink.writeSlotWaitSeconds`) */
    public const int DEFAULT_WRITE_SLOT_WAIT_SECONDS = 60;

    /** @var string The lock key prefix of the write slots (`<prefix><index>`) */
    public const string WRITE_SLOT_LOCK_KEY_PREFIX = 'clouddrive_agent_file_sink_write_slot_';

    /**
     * @var int The first pause between two looks for a free write slot, in milliseconds (with jitter); it grows by this
     *     much per look up to {@see MAX_WRITE_SLOT_POLL_MILLISECONDS}, so a long queue of waiting stores asks the cache
     *     less often
     */
    public const int WRITE_SLOT_POLL_MILLISECONDS = 250;

    /** @var int The longest pause between two looks for a free write slot, in milliseconds */
    public const int MAX_WRITE_SLOT_POLL_MILLISECONDS = 1000;

    /** @var int The lifetime of a write slot's lock: a store holds it for its few calls only (a crashed store frees it by itself) */
    public const int WRITE_SLOT_LOCK_SECONDS = 120;

    /**
     * @var int The longest pause between two reads of a written file's scan state, outside the write slot; the pauses
     *     start at {@see FIRST_SCAN_POLL_MILLISECONDS} and double up to this one
     */
    public const int SCAN_POLL_MILLISECONDS = 1000;

    /** @var int The pause before the first read of a written file's scan state (a small picture is scanned in well under a second) */
    public const int FIRST_SCAN_POLL_MILLISECONDS = 100;

    /**
     * @var int Seconds the process keeps the node id of a folder the sink wrote into (a wave of pictures goes into one
     *     folder); a folder gone meanwhile is looked up again
     */
    public const int FOLDER_MEMO_SECONDS = 30;

    /** @var int Seconds the process keeps whether a workspace key has an eval scratch drive (the sink asks it for every call context) */
    public const int SCRATCH_SPACE_MEMO_SECONDS = 30;

    /** @var array<string, int> Folder node ids by `<driveSpaceId>:<folderPath>` */
    protected array $folderNodeIdsByFolderKey = [];

    /** @var array<string, float> When a folder's node id was learnt, by `<driveSpaceId>:<folderPath>` */
    protected array $folderNodeFoundAtByFolderKey = [];

    /** @var array<string, DriveSpace|false> The scratch drive of a workspace key, false for none */
    protected array $scratchDriveSpacesByWorkspaceKey = [];

    /** @var array<string, float> When a workspace key's scratch drive was looked up */
    protected array $scratchDriveSpaceFoundAtByWorkspaceKey = [];

    public function storeFile(AgentFileToStore $agentFileToStore, AgentFileSinkContext $agentFileSinkContext): AgentStoredFile
    {
        if ((int)($agentFileSinkContext->agentSpaceId ?? 0) <= 0 && trim((string)($agentFileSinkContext->workspaceKey ?? '')) === '') {
            return AgentStoredFile::refused('this conversation has no agent space, so there is no drive to keep the file in');
        }
        $folderPath = trim($agentFileToStore->folderPath, '/');
        if (!$this->isSafeFolder($folderPath)) {
            return AgentStoredFile::refused(sprintf('the folder "%s" is no plain visible folder of the drive', $folderPath));
        }
        if ($agentFileToStore->bytes === '') {
            return AgentStoredFile::refused('the file is empty');
        }
        $driveSpace = $this->findDriveSpaceOfContext($agentFileSinkContext);
        if ($driveSpace === null) {
            return AgentStoredFile::refused('the agent space has no drive to keep the file in');
        }
        // the write holds a slot only for its calls; the scan is waited for after it, outside the slot
        $writtenFileToStore = clone $agentFileToStore;
        $writtenFileToStore->scanWaitSeconds = 0;
        $driveAgentFileSinkWriteSlot = $this->acquireWriteSlot();
        try {
            /** @var DriveAgentFileSinkWrite $driveAgentFileSinkWrite */
            $driveAgentFileSinkWrite = $this->runInSinkContext($agentFileSinkContext, $this->writeFileInSpace(...), $driveSpace, $folderPath, $writtenFileToStore);
        } finally {
            $this->releaseWriteSlot($driveAgentFileSinkWriteSlot);
        }
        $agentStoredFile = $driveAgentFileSinkWrite->agentStoredFile;
        if ($agentStoredFile->state === AgentStoredFile::STATE_SCAN_PENDING && $agentFileToStore->scanWaitSeconds > 0 && $agentStoredFile->path !== null) {
            $agentStoredFile = $this->runInSinkContext($agentFileSinkContext, $this->waitForScanOfStoredFile(...), $driveSpace, $agentStoredFile, $agentFileToStore->scanWaitSeconds, $driveAgentFileSinkWrite->writtenNode);
        }
        if ($agentStoredFile->isWritten()) {
            $this->runInSinkContext($agentFileSinkContext, $this->requestPullOfWorkingCopy(...), $driveSpace, $agentFileSinkContext);
        }
        return $agentStoredFile;
    }

    /**
     * Marks the working copy of the context's sandbox (its workspace key, else the space's newest) for a pull (I15), so
     * the shell's next call in this turn pulls the written file. Creates no working copy; a failure is logged, never
     * fails the store (the next turn pulls).
     */
    protected function requestPullOfWorkingCopy(DriveSpace $driveSpace, AgentFileSinkContext $agentFileSinkContext): void
    {
        try {
            /** @var DriveWorkingCopiesService $driveWorkingCopiesService */
            $driveWorkingCopiesService = DDDService::instance()->getService(DriveWorkingCopiesService::class);
            $workspaceKey = trim((string)($agentFileSinkContext->workspaceKey ?? ''));
            $driveWorkingCopy = $workspaceKey !== '' ? $driveWorkingCopiesService->findWorkingCopy($driveSpace, $workspaceKey) : null;
            $driveWorkingCopy ??= $driveWorkingCopiesService->findNewestWorkingCopy($driveSpace);
            if ($driveWorkingCopy instanceof DriveWorkingCopy) {
                $driveWorkingCopiesService->requestPull($driveWorkingCopy);
            }
        } catch (Throwable $throwable) {
            DDDService::instance()->getLogger()->warning('[CloudDrive] agent file sink: pull mark after a store not set', ['driveSpaceId' => $driveSpace->id ?? null, 'reason' => mb_substr($throwable->getMessage(), 0, 300)]);
        }
    }

    /**
     * Waits up to `$scanWaitSeconds` for the drive's scan of a written file, outside the write slot: short reads of the
     * newest version's blob, the first after {@see FIRST_SCAN_POLL_MILLISECONDS}, each pause twice the one before up to
     * {@see SCAN_POLL_MILLISECONDS} (100, 200, 400, 800, 1000, 1000 … ms; the last one cut at the wait's end), a busy
     * drive read again at the next look; the state of the last read (still pending after the wait). The written node
     * (from the write) spares the lookup of its path.
     */
    protected function waitForScanOfStoredFile(DriveSpace $driveSpace, AgentStoredFile $agentStoredFile, int $scanWaitSeconds, ?DriveNode $writtenNode = null): AgentStoredFile
    {
        $deadline = microtime(true) + $scanWaitSeconds;
        $pauseMilliseconds = static::FIRST_SCAN_POLL_MILLISECONDS;
        while (microtime(true) < $deadline) {
            $remainingMilliseconds = (int)ceil(($deadline - microtime(true)) * 1000);
            $this->waitForScan(max(1, min($pauseMilliseconds, $remainingMilliseconds)));
            $pauseMilliseconds = min(static::SCAN_POLL_MILLISECONDS, $pauseMilliseconds * 2);
            try {
                $writtenNode ??= $this->getDriveNodesService()->findNodeByPath($driveSpace, (string)$agentStoredFile->path);
                if (!$writtenNode instanceof DriveNode) {
                    return $agentStoredFile;
                }
                $scannedState = $this->buildStateOfBlob($this->findLatestBlobOfNode($writtenNode));
            } catch (ServiceUnavailableException $serviceUnavailableException) {
                if ($serviceUnavailableException->getRetryAfterSeconds() === null) {
                    throw $serviceUnavailableException;
                }
                continue;
            }
            if ($scannedState->state !== AgentStoredFile::STATE_SCAN_PENDING) {
                $scannedState->path = $agentStoredFile->path;
                $scannedState->reference = $scannedState->isWritten() ? $agentStoredFile->reference : null;
                $scannedState->contentType = $agentStoredFile->contentType;
                $scannedState->sizeBytes = $agentStoredFile->sizeBytes;
                return $scannedState;
            }
        }
        return $agentStoredFile;
    }

    /** The pause between two reads of a file's scan state (a test records it) */
    protected function waitForScan(int $pauseMilliseconds): void
    {
        usleep($pauseMilliseconds * 1000);
    }

    /** The stores of the host that write to the drive at once (`CloudDrive.settings.agentFileSink.maxConcurrentWrites`); 0 = no limit */
    public function getMaxConcurrentWrites(): int
    {
        return max(0, (int)($this->getAgentFileSinkSetting('maxConcurrentWrites') ?? static::DEFAULT_MAX_CONCURRENT_WRITES));
    }

    /** The longest wait of a store for a write slot in milliseconds (`CloudDrive.settings.agentFileSink.writeSlotWaitSeconds`) */
    public function getWriteSlotWaitMilliseconds(): int
    {
        return (int)max(0.0, (float)($this->getAgentFileSinkSetting('writeSlotWaitSeconds') ?? static::DEFAULT_WRITE_SLOT_WAIT_SECONDS) * 1000);
    }

    /** A value of `CloudDrive.settings.agentFileSink`; null when it is not set */
    protected function getAgentFileSinkSetting(string $name): mixed
    {
        $agentFileSinkSettings = Config::get('CloudDrive.settings.agentFileSink');
        return is_array($agentFileSinkSettings) ? ($agentFileSinkSettings[$name] ?? null) : null;
    }

    /**
     * One of the host's write slots: the first free of `maxConcurrentWrites` cache locks, looked for again after a
     * growing pause ({@see WRITE_SLOT_POLL_MILLISECONDS} more per look, at most {@see MAX_WRITE_SLOT_POLL_MILLISECONDS})
     * up to `writeSlotWaitSeconds`; the lock lives {@see WRITE_SLOT_LOCK_SECONDS} (a crashed store frees its slot by
     * itself). Null = the store writes without a slot: no limit set, no
     * cache that holds locks, or the wait ran out (logged as a warning).
     */
    public function acquireWriteSlot(): ?DriveAgentFileSinkWriteSlot
    {
        $maxConcurrentWrites = $this->getMaxConcurrentWrites();
        $lockCache = $maxConcurrentWrites > 0 ? $this->getWriteSlotLockCache() : null;
        if ($lockCache === null || (method_exists($lockCache, 'canHoldLocks') && !$lockCache->canHoldLocks())) {
            return null;
        }
        $lockSeconds = static::WRITE_SLOT_LOCK_SECONDS;
        $lookCount = 0;
        $waitMilliseconds = $this->getWriteSlotWaitMilliseconds();
        $waitedMilliseconds = 0;
        $firstSlotIndex = random_int(0, $maxConcurrentWrites - 1);
        while (true) {
            for ($offset = 0; $offset < $maxConcurrentWrites; $offset++) {
                $lockKey = static::WRITE_SLOT_LOCK_KEY_PREFIX . (($firstSlotIndex + $offset) % $maxConcurrentWrites);
                $lockToken = $lockCache->acquireLock($lockKey, $lockSeconds);
                if ($lockToken !== null) {
                    return DriveAgentFileSinkWriteSlot::create($lockKey, $lockToken);
                }
            }
            if ($waitedMilliseconds >= $waitMilliseconds) {
                DDDService::instance()->getLogger()->warning('[CloudDrive] agent file sink: no free write slot after the wait; the file is written without one', [
                    'maxConcurrentWrites' => $maxConcurrentWrites,
                    'waitedMilliseconds' => $waitedMilliseconds,
                ]);
                return null;
            }
            $lookCount++;
            $basePauseMilliseconds = min(static::MAX_WRITE_SLOT_POLL_MILLISECONDS, static::WRITE_SLOT_POLL_MILLISECONDS * $lookCount);
            $pauseMilliseconds = min($waitMilliseconds - $waitedMilliseconds, (int)round($basePauseMilliseconds * (0.5 + mt_rand(0, 1000) / 1000)));
            $this->waitForWriteSlot(max(1, $pauseMilliseconds));
            $waitedMilliseconds += max(1, $pauseMilliseconds);
        }
    }

    /**
     * Whether the host limits its writes to the drive with write slots: `maxConcurrentWrites` above 0 and a cache that
     * holds locks. False: every writer writes without a slot.
     */
    public function isWriteSlotLimitActive(): bool
    {
        if ($this->getMaxConcurrentWrites() <= 0) {
            return false;
        }
        $lockCache = $this->getWriteSlotLockCache();
        return $lockCache !== null && (!method_exists($lockCache, 'canHoldLocks') || $lockCache->canHoldLocks());
    }

    /**
     * A free write slot at this moment, without waiting (one look at every slot); null when all are taken or the limit
     * is not active ({@see isWriteSlotLimitActive()}). A batch that holds one slot from {@see acquireWriteSlot()} takes
     * further ones with this to write side by side, never more than are free.
     */
    public function acquireFreeWriteSlot(): ?DriveAgentFileSinkWriteSlot
    {
        if (!$this->isWriteSlotLimitActive()) {
            return null;
        }
        $maxConcurrentWrites = $this->getMaxConcurrentWrites();
        $lockCache = $this->getWriteSlotLockCache();
        $firstSlotIndex = random_int(0, $maxConcurrentWrites - 1);
        for ($offset = 0; $offset < $maxConcurrentWrites; $offset++) {
            $lockKey = static::WRITE_SLOT_LOCK_KEY_PREFIX . (($firstSlotIndex + $offset) % $maxConcurrentWrites);
            $lockToken = $lockCache?->acquireLock($lockKey, static::WRITE_SLOT_LOCK_SECONDS);
            if ($lockToken !== null) {
                return DriveAgentFileSinkWriteSlot::create($lockKey, $lockToken);
            }
        }
        return null;
    }

    /** Frees a write slot with its own token (a slot another store took after its lock ran out stays); never throws */
    public function releaseWriteSlot(?DriveAgentFileSinkWriteSlot $driveAgentFileSinkWriteSlot): void
    {
        if ($driveAgentFileSinkWriteSlot === null) {
            return;
        }
        try {
            $this->getWriteSlotLockCache()?->releaseLock($driveAgentFileSinkWriteSlot->lockKey, $driveAgentFileSinkWriteSlot->lockToken);
        } catch (Throwable $releaseFailure) {
            DDDService::instance()->getLogger()->warning('[CloudDrive] agent file sink: a write slot could not be released (its lock runs out by itself)', ['reason' => mb_substr($releaseFailure->getMessage(), 0, 300)]);
        }
    }

    /** The cache that holds the write slots (Redis across hosts, APCu on one; a test hands in its own); null = none */
    protected function getWriteSlotLockCache(): ?Cache
    {
        try {
            return Cache::instance(Cache::isGroupConfigured(Cache::CACHE_GROUP_REDIS) ? Cache::CACHE_GROUP_REDIS : Cache::CACHE_GROUP_APC);
        } catch (Throwable) {
            return null;
        }
    }

    /** The pause before the next look for a free write slot (a test records it) */
    protected function waitForWriteSlot(int $pauseMilliseconds): void
    {
        usleep($pauseMilliseconds * 1000);
    }

    /**
     * Writes the file under the sink's context: a free name in the folder, the upload, the description and tags
     *
     * @throws InternalErrorException
     */
    protected function storeFileInSpace(DriveSpace $driveSpace, string $folderPath, AgentFileToStore $agentFileToStore): AgentStoredFile
    {
        return $this->writeFileInSpace($driveSpace, $folderPath, $agentFileToStore)->agentStoredFile;
    }

    /**
     * {@see storeFileInSpace()} with the written node: a free name in the folder (its node id kept for the next files,
     * {@see findFreeNameInFolder()}), the upload, the description and tags; the state from the last answer's list item,
     * read from the blob only when that cannot tell
     *
     * @throws InternalErrorException
     */
    protected function writeFileInSpace(DriveSpace $driveSpace, string $folderPath, AgentFileToStore $agentFileToStore): DriveAgentFileSinkWrite
    {
        $fileName = $this->findFreeNameInFolder($driveSpace, $folderPath, $this->buildSafeFileName($agentFileToStore->fileName));
        try {
            $driveNodeWriteAnswer = $this->writeFileWithAnswer($driveSpace, $folderPath, $fileName, $agentFileToStore);
        } catch (BadRequestException|ForbiddenException $driveRefusal) {
            return DriveAgentFileSinkWrite::create(AgentStoredFile::refused('the drive refused the file: ' . mb_substr($driveRefusal->getMessage(), 0, 300)));
        }
        $writtenNode = $driveNodeWriteAnswer->isConflict ? null : $driveNodeWriteAnswer->driveNode;
        if (!$writtenNode instanceof DriveNode) {
            // the name was taken after all (a folder kept from an earlier file may be another one now): looked up again next time
            $this->forgetFolderNodeId($driveSpace, $folderPath);
            return DriveAgentFileSinkWrite::create(AgentStoredFile::refused('the drive kept another version of ' . $folderPath . '/' . $fileName));
        }
        if ((int)($writtenNode->parentNodeId ?? 0) > 0) {
            $this->keepFolderNodeId($driveSpace, $folderPath, (int)$writtenNode->parentNodeId);
        }
        $driveNodeWriteAnswer = $this->applyMetadataWithWriteAnswer($writtenNode, $agentFileToStore) ?? $driveNodeWriteAnswer;
        $latestBlob = $this->buildBlobOfWriteAnswer($driveNodeWriteAnswer) ?? $this->findLatestBlobOfNode($writtenNode);
        $agentStoredFile = $this->buildStateOfBlob($latestBlob);
        // above the scan limit the file stays locked: said now, while the agent can still make it smaller
        $driveScanLimitBreach = $agentStoredFile->state === AgentStoredFile::STATE_SCAN_PENDING
            ? $this->getDriveServiceSettingsService()->findScanLimitBreach($latestBlob?->sizeBytes ?? $agentFileToStore->getSizeBytes(), $folderPath . '/' . $fileName)
            : null;
        if ($driveScanLimitBreach !== null) {
            $agentStoredFile = AgentStoredFile::refused($folderPath . '/' . $fileName . ' was stored but ' . lcfirst($driveScanLimitBreach->buildText()));
        }
        $agentStoredFile->path = $folderPath . '/' . $fileName;
        if ($agentStoredFile->isWritten()) {
            $agentStoredFile->reference = $writtenNode->buildReference();
            $agentStoredFile->contentType = $agentFileToStore->contentType;
            $agentStoredFile->sizeBytes = $agentFileToStore->getSizeBytes();
        }
        return DriveAgentFileSinkWrite::create($agentStoredFile, $writtenNode);
    }

    /**
     * The name, or `name (2).ext` … when it is taken in the folder (C17); the folder's node id from the process when an
     * earlier file of this folder taught it ({@see FOLDER_MEMO_SECONDS}), else by its path (C6, one call; kept). A
     * folder that does not exist yet takes the name as it is (the complete creates it); a kept folder that is gone is
     * looked up again.
     */
    public function findFreeNameInFolder(DriveSpace $driveSpace, string $folderPath, string $fileName): string
    {
        $driveNodesService = $this->getDriveNodesService();
        $memoizedFolderNodeId = $this->findMemoizedFolderNodeId($driveSpace, $folderPath);
        if ($memoizedFolderNodeId !== null) {
            try {
                return $driveNodesService->findFreeName(static::buildFolderNodeOfId($memoizedFolderNodeId), $fileName);
            } catch (NotFoundException) {
                $this->forgetFolderNodeId($driveSpace, $folderPath);
            }
        }
        $folderNodeId = $driveNodesService->findNodeIdByPath($driveSpace, $folderPath);
        if ($folderNodeId === null) {
            return $fileName;
        }
        $this->keepFolderNodeId($driveSpace, $folderPath, $folderNodeId);
        return $driveNodesService->findFreeName(static::buildFolderNodeOfId($folderNodeId), $fileName);
    }

    /** A folder node carrying only its id (what the free-name call needs) */
    public static function buildFolderNodeOfId(int $folderNodeId): DriveNode
    {
        $folderNode = new DriveNode();
        $folderNode->id = $folderNodeId;
        $folderNode->nodeType = DriveNode::NODE_TYPE_FOLDER;
        return $folderNode;
    }

    /** The kept node id of a folder; null when none is kept or it is older than {@see FOLDER_MEMO_SECONDS} */
    public function findMemoizedFolderNodeId(DriveSpace $driveSpace, string $folderPath): ?int
    {
        $folderKey = static::buildFolderKey($driveSpace, $folderPath);
        $folderNodeId = $this->folderNodeIdsByFolderKey[$folderKey] ?? null;
        if ($folderNodeId === null || microtime(true) - ($this->folderNodeFoundAtByFolderKey[$folderKey] ?? 0.0) >= static::FOLDER_MEMO_SECONDS) {
            return null;
        }
        return $folderNodeId;
    }

    protected function keepFolderNodeId(DriveSpace $driveSpace, string $folderPath, int $folderNodeId): void
    {
        $folderKey = static::buildFolderKey($driveSpace, $folderPath);
        $this->folderNodeIdsByFolderKey[$folderKey] = $folderNodeId;
        $this->folderNodeFoundAtByFolderKey[$folderKey] = microtime(true);
    }

    protected function forgetFolderNodeId(DriveSpace $driveSpace, string $folderPath): void
    {
        $folderKey = static::buildFolderKey($driveSpace, $folderPath);
        unset($this->folderNodeIdsByFolderKey[$folderKey], $this->folderNodeFoundAtByFolderKey[$folderKey]);
    }

    /** The memo key of a folder: `<driveSpaceId>:<folderPath>` */
    public static function buildFolderKey(DriveSpace $driveSpace, string $folderPath): string
    {
        return (int)$driveSpace->id . ':' . trim($folderPath, '/');
    }

    /** Forgets the kept folders and scratch drives (a scope switch, a new worker job, a test) */
    public function forgetProcessMemos(): void
    {
        $this->folderNodeIdsByFolderKey = [];
        $this->folderNodeFoundAtByFolderKey = [];
        $this->scratchDriveSpacesByWorkspaceKey = [];
        $this->scratchDriveSpaceFoundAtByWorkspaceKey = [];
    }

    public function resetStateForScopeChange(): void
    {
        $this->forgetProcessMemos();
    }

    /** A new worker job or request (`kernel.reset`) looks its folders and scratch drives up again */
    public function reset(): void
    {
        $this->forgetProcessMemos();
    }

    /**
     * The blob facts of the written version from the list item of a write answer (complete, metadata), so no further
     * read is needed: CLEAN → released, UPLOADING / PENDING → in its scan, INFECTED → blocked by malware. Null when the
     * answer cannot tell: no item (an older service), another node, a newer version beside a current one, or a state
     * whose reason only the blob carries (blocked by the type policy or the scan limit, failed).
     */
    public function buildBlobOfWriteAnswer(DriveNodeWriteAnswer $driveNodeWriteAnswer): ?DriveBlob
    {
        $driveNode = $driveNodeWriteAnswer->driveNode;
        $driveNodeListItem = $driveNodeWriteAnswer->item;
        if ($driveNode === null || $driveNodeListItem === null || (int)$driveNodeListItem->id !== (int)$driveNode->id || $driveNode->latestVersionId === null) {
            return null;
        }
        // the item shows the current version, else the newest: only the newest when both are the same
        if ($driveNode->currentVersionId !== null && (int)$driveNode->currentVersionId !== (int)$driveNode->latestVersionId) {
            return null;
        }
        $driveBlob = new DriveBlob();
        $driveBlob->sizeBytes = $driveNodeListItem->sizeBytes ?? $driveNode->sizeBytes;
        switch ($driveNodeListItem->scanStatus) {
            case DriveBlob::SCAN_STATUS_CLEAN:
                $driveBlob->state = DriveBlob::STATE_RELEASED;
                return $driveBlob;
            case DriveBlob::SCAN_STATUS_UPLOADING:
            case DriveBlob::SCAN_STATUS_PENDING:
                $driveBlob->state = DriveBlob::STATE_PENDING;
                return $driveBlob;
            case DriveBlob::SCAN_STATUS_INFECTED:
                $driveBlob->state = DriveBlob::STATE_BLOCKED;
                $driveBlob->stateReasonCode = DriveBlob::STATE_REASON_CODE_SCAN_INFECTED;
                return $driveBlob;
            default:
                return null;
        }
    }

    /**
     * F1 reserve, F3 the bytes (unless the space holds them released already), F5 complete into the folder (created
     * when missing) with origin AGENT, the scan waited for up to the file's `scanWaitSeconds`; the written node, null on
     * a conflict
     *
     * @throws BadRequestException
     * @throws ForbiddenException
     * @throws InternalErrorException
     */
    public function writeFile(DriveSpace $driveSpace, string $folderPath, string $fileName, AgentFileToStore $agentFileToStore): ?DriveNode
    {
        $driveNodeWriteAnswer = $this->writeFileWithAnswer($driveSpace, $folderPath, $fileName, $agentFileToStore);
        return $driveNodeWriteAnswer->isConflict ? null : $driveNodeWriteAnswer->driveNode;
    }

    /**
     * {@see writeFile()} with the complete's whole answer (the node, its list item, the conflict)
     *
     * @throws BadRequestException
     * @throws ForbiddenException
     * @throws InternalErrorException
     */
    public function writeFileWithAnswer(DriveSpace $driveSpace, string $folderPath, string $fileName, AgentFileToStore $agentFileToStore): DriveNodeWriteAnswer
    {
        $agentDriveServiceCallsService = $this->getAgentDriveServiceCallsService();
        $reservation = $agentDriveServiceCallsService->reserveUpload((int)$driveSpace->id, [
            'sizeBytes' => $agentFileToStore->getSizeBytes(),
            'contentType' => $agentFileToStore->contentType,
            'sha256' => hash('sha256', $agentFileToStore->bytes),
            'fileName' => $fileName,
        ]);
        $driveBlobId = (int)($reservation->driveBlobId ?? 0);
        if ($driveBlobId <= 0) {
            throw new InternalErrorException(sprintf('The drive reserved no upload for %s/%s.', $folderPath, $fileName));
        }
        if (!($reservation->isContentKnown ?? false)) {
            $this->sendContent($reservation, $agentFileToStore);
        }
        return $agentDriveServiceCallsService->completeUpload(
            $driveBlobId,
            $folderPath,
            $fileName,
            $agentFileToStore->comment !== null ? mb_substr($agentFileToStore->comment, 0, static::MAX_COMMENT_CHARACTERS) : null,
            null,
            ['origin' => DriveNode::ORIGIN_AGENT, 'isContentUntrusted' => $agentFileToStore->isContentUntrusted],
            $agentFileToStore->scanWaitSeconds > 0 ? $agentFileToStore->scanWaitSeconds : null
        );
    }

    /**
     * F3: the bytes in one PUT; a failed send gives the upload up (F8) and goes on to the caller
     *
     * @throws Throwable
     */
    protected function sendContent(stdClass $reservation, AgentFileToStore $agentFileToStore): void
    {
        $contentStream = fopen('php://temp', 'w+b');
        if ($contentStream === false) {
            throw new InternalErrorException('No temporary stream for an upload.');
        }
        fwrite($contentStream, $agentFileToStore->bytes);
        rewind($contentStream);
        try {
            $partCount = (int)($reservation->partCount ?? 0);
            if ($partCount > 1) {
                throw new InternalErrorException(sprintf('The drive asked for %d parts; a tool file is sent in one.', $partCount));
            }
            $this->getAgentDriveServiceCallsService()->sendUploadBytes($reservation, $contentStream, $agentFileToStore->getSizeBytes(), $partCount === 1 && isset($reservation->partUploadUrlPrefix) ? 1 : null);
        } catch (Throwable $sendFailure) {
            $this->cancelFailedUpload((int)($reservation->driveBlobId ?? 0), $sendFailure);
            throw $sendFailure;
        } finally {
            fclose($contentStream);
        }
    }

    /** F8 for a failed send; a cancel that fails too is logged beside the send's failure, which the caller gets */
    protected function cancelFailedUpload(int $driveBlobId, Throwable $sendFailure): void
    {
        if ($driveBlobId <= 0) {
            return;
        }
        try {
            $this->getAgentDriveServiceCallsService()->cancelUpload($driveBlobId);
        } catch (Throwable $cancelFailure) {
            DDDService::instance()->getLogger()->warning('[CloudDrive] agent file sink: a failed upload could not be cancelled (the service sweeps it later)', [
                'driveBlobId' => $driveBlobId,
                'sendFailure' => mb_substr($sendFailure->getMessage(), 0, 300),
                'cancelFailure' => mb_substr($cancelFailure->getMessage(), 0, 300),
            ]);
        }
    }

    /** The file's tags (beside the node's own) and description (C11) */
    protected function applyMetadata(DriveNode $driveNode, AgentFileToStore $agentFileToStore): void
    {
        $this->applyMetadataWithWriteAnswer($driveNode, $agentFileToStore);
    }

    /** {@see applyMetadata()} with the change's answer (the node and its list item); null when there was nothing to change */
    protected function applyMetadataWithWriteAnswer(DriveNode $driveNode, AgentFileToStore $agentFileToStore): ?DriveNodeWriteAnswer
    {
        $tags = array_values(array_unique(array_merge($driveNode->getTagList(), array_map(static fn(string $tag): string => strtolower(trim($tag)), $agentFileToStore->tags))));
        $tags = array_values(array_filter($tags, static fn(string $tag): bool => $tag !== ''));
        $description = $agentFileToStore->description !== null ? mb_substr($agentFileToStore->description, 0, static::MAX_DESCRIPTION_CHARACTERS) : null;
        if ($tags === $driveNode->getTagList() && $description === null) {
            return null;
        }
        return $this->getDriveNodesService()->updateMetadataWithWriteAnswer($driveNode, $tags, $description);
    }

    /** The blob facts of the node's newest version (D5); null when it has none */
    public function findLatestBlobOfNode(DriveNode $driveNode): ?DriveBlob
    {
        if ($driveNode->latestVersionId === null) {
            return null;
        }
        $versionState = $this->getAgentDriveServiceCallsService()->findVersionStates([(int)$driveNode->latestVersionId], (int)$driveNode->driveSpaceId)[(int)$driveNode->latestVersionId] ?? null;
        if (!$versionState instanceof stdClass) {
            return null;
        }
        // built here, not by the browser sink's helper: that class needs ddd-agent-browser, this sink does not
        $driveBlob = new DriveBlob();
        $driveBlob->id = (int)($versionState->driveFileVersion->driveBlobId ?? 0);
        $driveBlob->state = isset($versionState->blobState) ? (string)$versionState->blobState : null;
        $driveBlob->stateReasonCode = isset($versionState->blobStateReasonCode) ? (string)$versionState->blobStateReasonCode : null;
        $driveBlob->sizeBytes = isset($versionState->driveFileVersion->sizeBytes) ? (int)$versionState->driveFileVersion->sizeBytes : null;
        return $driveBlob;
    }

    /** The sink's state of a written file from its blob (released: stored; a malware finding: quarantined; blocked or failed: refused; else in its scan) */
    public function buildStateOfBlob(?DriveBlob $driveBlob): AgentStoredFile
    {
        $blobState = $driveBlob?->state ?? DriveBlob::STATE_RELEASED;
        if ($blobState === DriveBlob::STATE_BLOCKED) {
            return $driveBlob->findScanStatus() === DriveBlob::SCAN_STATUS_INFECTED
                ? AgentStoredFile::refused('quarantined: the malware scan found malware; nobody can read the file', AgentStoredFile::STATE_QUARANTINED)
                : AgentStoredFile::refused('the drive blocked the file: ' . mb_substr($driveBlob->findReadableStateReason() ?? 'blocked', 0, 300));
        }
        if (in_array($blobState, [DriveBlob::STATE_FAILED, DriveBlob::STATE_PURGING], true)) {
            return AgentStoredFile::refused('the drive could not keep the file: ' . mb_substr($driveBlob?->findReadableStateReason() ?? 'failed', 0, 300));
        }
        $agentStoredFile = new AgentStoredFile();
        $agentStoredFile->state = $blobState === DriveBlob::STATE_RELEASED ? AgentStoredFile::STATE_STORED : AgentStoredFile::STATE_SCAN_PENDING;
        return $agentStoredFile;
    }

    /** Whether the folder is plain visible segments (no leading dot, no `.`/`..`, no empty segment) */
    public function isSafeFolder(string $folderPath): bool
    {
        if ($folderPath === '' || mb_strlen($folderPath) > 512) {
            return false;
        }
        foreach (explode('/', $folderPath) as $segment) {
            if (preg_match(static::FOLDER_SEGMENT_PATTERN, $segment) !== 1) {
                return false;
            }
        }
        return true;
    }

    /** The name made safe: characters outside the pattern become a dash, no leading dot, at most 160 characters */
    public function buildSafeFileName(string $fileName): string
    {
        $fileName = trim($fileName);
        if (preg_match(static::FILE_NAME_PATTERN, $fileName) === 1) {
            return $fileName;
        }
        $safeFileName = trim(preg_replace('/[^\p{L}\p{N} ._()-]+/u', '-', ltrim($fileName, '.')) ?? '', ' .-');
        return $safeFileName !== '' ? mb_substr($safeFileName, 0, 160) : 'file';
    }

    /** The scratch drive of an eval case's workspace, else the own drive of the agent space (found or created) */
    public function findDriveSpaceOfContext(AgentFileSinkContext $agentFileSinkContext): ?DriveSpace
    {
        $scratchDriveSpace = $this->findScratchDriveSpaceOfContext($agentFileSinkContext);
        $agentSpaceId = (int)($agentFileSinkContext->agentSpaceId ?? 0);
        if ($scratchDriveSpace !== null || $agentSpaceId <= 0) {
            return $scratchDriveSpace;
        }
        // the agent space is read as the job's record (a worker may run without row rights)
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

    /**
     * The scratch drive of the context's eval workspace; null outside an eval case. The answer (also: none) is kept
     * {@see SCRATCH_SPACE_MEMO_SECONDS} in the process: every store asks it for each of its call contexts, and an eval
     * case's scratch drive exists before its first tool call.
     */
    public function findScratchDriveSpaceOfContext(AgentFileSinkContext $agentFileSinkContext): ?DriveSpace
    {
        $workspaceKey = trim((string)($agentFileSinkContext->workspaceKey ?? ''));
        if ($workspaceKey === '') {
            return null;
        }
        $memoizedScratchDriveSpace = $this->scratchDriveSpacesByWorkspaceKey[$workspaceKey] ?? null;
        if ($memoizedScratchDriveSpace !== null && microtime(true) - ($this->scratchDriveSpaceFoundAtByWorkspaceKey[$workspaceKey] ?? 0.0) < static::SCRATCH_SPACE_MEMO_SECONDS) {
            return $memoizedScratchDriveSpace instanceof DriveSpace ? $memoizedScratchDriveSpace : null;
        }
        $scratchDriveSpace = $this->getAgentDriveServiceCallsService()->findSpaceByKey(DriveSpaceMountResolverService::buildScratchSpaceKey($workspaceKey), static::SYSTEM_JOB);
        $this->scratchDriveSpacesByWorkspaceKey[$workspaceKey] = $scratchDriveSpace ?? false;
        $this->scratchDriveSpaceFoundAtByWorkspaceKey[$workspaceKey] = microtime(true);
        return $scratchDriveSpace;
    }

    /**
     * Runs `$callback` in the sink's context: SYSTEM for an eval case's scratch drive, else USER as the operator
     *
     * @template T
     * @param callable(mixed ...): T $callback
     * @return T
     */
    public function runInSinkContext(AgentFileSinkContext $agentFileSinkContext, callable $callback, mixed ...$arguments): mixed
    {
        $driveCallContextsService = $this->getDriveCallContextsService();
        if ($this->findScratchDriveSpaceOfContext($agentFileSinkContext) !== null) {
            return $driveCallContextsService->runWithContext(DriveCallContext::forSystem(static::SYSTEM_JOB), $callback, ...$arguments);
        }
        return $driveCallContextsService->runWithContext($this->buildOperatorContext($agentFileSinkContext), $callback, ...$arguments);
    }

    /**
     * The USER context of the operator, as the host's call context provider builds it; an operator that does not
     * resolve is refused (the sink never writes as nobody)
     *
     * @throws ForbiddenException
     */
    public function buildOperatorContext(AgentFileSinkContext $agentFileSinkContext): DriveCallContext
    {
        $operatorAccount = $this->findOperatorAccount((int)($agentFileSinkContext->accountId ?? 0));
        if (!$operatorAccount instanceof Account) {
            throw new ForbiddenException(sprintf('The operator of this call (account %d) does not exist; the file was not kept.', (int)($agentFileSinkContext->accountId ?? 0)));
        }
        $driveCallContextsService = $this->getDriveCallContextsService();
        $driveCallContext = $driveCallContextsService->getDriveCallContextProvider()->buildCallContext($operatorAccount);
        $driveCallContext->mode = DriveCallContext::MODE_USER;
        $authAccount = AuthService::instance()->getAccount();
        if ($authAccount !== null && isset($authAccount->id) && (int)$authAccount->id === (int)$operatorAccount->id) {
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

    protected function getDriveServiceSettingsService(): DriveServiceSettingsService
    {
        /** @var DriveServiceSettingsService $driveServiceSettingsService */
        $driveServiceSettingsService = DDDService::instance()->getService(DriveServiceSettingsService::class);
        return $driveServiceSettingsService;
    }

    protected function getDriveNodesService(): DriveNodesService
    {
        /** @var DriveNodesService $driveNodesService */
        $driveNodesService = DDDService::instance()->getService(DriveNodesService::class);
        return $driveNodesService;
    }
}
