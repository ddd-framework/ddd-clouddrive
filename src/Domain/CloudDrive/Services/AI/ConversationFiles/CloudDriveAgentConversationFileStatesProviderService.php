<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\AI\ConversationFiles;

use DDD\Domain\CloudDrive\Entities\Contexts\DriveCallContext;
use DDD\Domain\AI\Entities\AgentSpaces\AgentSpace;
use DDD\Domain\AI\Entities\Conversations\AIConversation;
use DDD\Domain\AI\Entities\Conversations\FileChanges\AgentConversationFileReference;
use DDD\Domain\AI\Entities\Conversations\FileChanges\AgentConversationFileReferences;
use DDD\Domain\AI\Entities\Conversations\FileChanges\AgentConversationFileState;
use DDD\Domain\AI\Entities\Conversations\FileChanges\AgentConversationFileStates;
use DDD\Domain\AI\Entities\Conversations\FileChanges\AIConversationFileChange;
use DDD\Domain\AI\Services\AgentSpaces\AgentSpacesService;
use DDD\Domain\AI\Services\Conversations\FileChanges\AgentConversationFileStatesProvider;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\Contexts\DriveScopeGrant;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItem;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListQuery;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\AI\DriveSpaceMountResolverService;
use DDD\Domain\CloudDrive\Services\DriveCallContextsService;
use DDD\Domain\CloudDrive\Services\DriveNodesService;
use DDD\Domain\CloudDrive\Services\DriveSpacesService;
use DDD\Infrastructure\Services\AuthService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;
use Throwable;

/**
 * The scan states of a conversation's files for the signed-in reader: every drive call runs as the READER (the provider's USER context of the signed-in account), never
 * as the system and never with an oversight right, so a file outside the reader's drive rights is answered as not
 * visible and without state.
 *
 * Calls per page: the readable spaces in one call (B2), then one node list per readable space with the node ids
 * (C1, at most 500 per call, released and refused versions in one answer); a reference without a node id costs one
 * path lookup (C6), at most {@see MAX_PATH_LOOKUPS_PER_CALL}.
 *
 * Mapping of a file's newest version: released → RELEASED; uploading, waiting for or repeating its scan → PENDING_SCAN;
 * a finding of the scan → QUARANTINED; refused otherwise (type policy, above the scan limit) → BLOCKED; trashed, gone
 * or being purged → MISSING. Folders are RELEASED. A connected (external) drive's file keeps no state here.
 *
 * Never throws: a failure is logged and the files it left open are answered as not visible.
 */
class CloudDriveAgentConversationFileStatesProviderService extends Service implements AgentConversationFileStatesProvider
{
    /** @var int The most references without a node id one call looks up by path */
    public const int MAX_PATH_LOOKUPS_PER_CALL = 50;

    /** @var int The longest refusal reason handed on */
    public const int MAX_REFUSAL_REASON_CHARS = 300;

    public function findFileStates(AIConversation $conversation, AgentConversationFileReferences $agentConversationFileReferences, bool $withStateOutsideReaderRights = false): AgentConversationFileStates
    {
        $agentConversationFileStates = new AgentConversationFileStates();
        if ($agentConversationFileReferences->count() === 0) {
            return $agentConversationFileStates;
        }
        try {
            $readerContext = $this->buildReaderContext();
            if ($readerContext !== null) {
                $this->getDriveCallContextsService()->runWithContext(
                    $readerContext,
                    $this->collectFileStates(...),
                    $conversation,
                    $agentConversationFileReferences,
                    $agentConversationFileStates
                );
            }
        } catch (Throwable $statesFailure) {
            DDDService::instance()->getLogger()->warning('[CloudDrive] conversation file states not read', [
                'aiConversationId' => $conversation->id ?? null,
                'exception' => $statesFailure::class,
                'message' => mb_substr($statesFailure->getMessage(), 0, 500),
            ]);
        }
        if ($withStateOutsideReaderRights) {
            $this->collectStatesOutsideReaderRights($conversation, $agentConversationFileReferences, $agentConversationFileStates);
        }
        // every drive reference is answered: what was not read is not visible to the reader; a scratch file or a file of a
        // connected drive is no file of this drive and gets no answer
        foreach ($agentConversationFileReferences->getElements() as $agentConversationFileReference) {
            if (in_array($agentConversationFileReference->mountKind, [AIConversationFileChange::MOUNT_KIND_EXTERNAL_DRIVE, AIConversationFileChange::MOUNT_KIND_SCRATCH], true)) {
                continue;
            }
            if ($agentConversationFileStates->findOfReferenceKey($agentConversationFileReference->referenceKey) === null) {
                $unreadState = AgentConversationFileState::of($agentConversationFileReference->referenceKey, null, false);
                $agentConversationFileStates->add($unreadState);
            }
        }
        return $agentConversationFileStates;
    }

    /** The states of the references into `$agentConversationFileStates` (runs as the reader) */
    /** The job name of the state-only system read */
    public const string STATE_ONLY_SYSTEM_JOB = 'agent-conversation-file-states';

    /**
     * The scan state of the files the reader's own pass left unanswered, by a system read:
     * ONLY the state; the answer is not visible to the reader and carries no node, space or reason (no link, no
     * preview, no download). Fail-open: a failure leaves the files unanswered.
     */
    protected function collectStatesOutsideReaderRights(
        AIConversation $conversation,
        AgentConversationFileReferences $agentConversationFileReferences,
        AgentConversationFileStates $agentConversationFileStates
    ): void {
        $unansweredReferences = new AgentConversationFileReferences();
        foreach ($agentConversationFileReferences->getElements() as $agentConversationFileReference) {
            if (in_array($agentConversationFileReference->mountKind, [AIConversationFileChange::MOUNT_KIND_EXTERNAL_DRIVE, AIConversationFileChange::MOUNT_KIND_SCRATCH], true)
                || $agentConversationFileStates->findOfReferenceKey($agentConversationFileReference->referenceKey) !== null) {
                continue;
            }
            $unansweredReferences->add($agentConversationFileReference);
        }
        if ($unansweredReferences->count() === 0) {
            return;
        }
        $systemStates = new AgentConversationFileStates();
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            $this->getDriveCallContextsService()->runAsSystem(
                self::STATE_ONLY_SYSTEM_JOB,
                $this->collectFileStates(...),
                $conversation,
                $unansweredReferences,
                $systemStates,
                true
            );
        } catch (Throwable $systemReadFailure) {
            DDDService::instance()->getLogger()->warning('[CloudDrive] state-only read of conversation files failed', [
                'aiConversationId' => $conversation->id ?? null,
                'exception' => $systemReadFailure::class,
                'message' => mb_substr($systemReadFailure->getMessage(), 0, 500),
            ]);
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
        foreach ($systemStates->getElements() as $systemState) {
            $stateOnly = AgentConversationFileState::of($systemState->referenceKey, $systemState->state, false);
            $agentConversationFileStates->add($stateOnly);
        }
    }

    protected function collectFileStates(
        AIConversation $conversation,
        AgentConversationFileReferences $agentConversationFileReferences,
        AgentConversationFileStates $agentConversationFileStates,
        bool $isSystemRead = false
    ): void {
        $driveSpaceIdsByReferenceKey = $this->resolveDriveSpaceIds($conversation, $agentConversationFileReferences);
        if ($driveSpaceIdsByReferenceKey === []) {
            return;
        }
        // the system read (state only) reads every space; the reader's pass only the spaces the reader may read
        $readableSpaceIds = $isSystemRead
            ? array_flip(array_values(array_unique($driveSpaceIdsByReferenceKey)))
            : array_flip($this->findReadableSpaceIds(array_values(array_unique($driveSpaceIdsByReferenceKey))));
        /** @var array<int, array<string, int>> $nodeIdsByReferenceKeyBySpaceId */
        $nodeIdsByReferenceKeyBySpaceId = [];
        $pathLookups = 0;
        foreach ($agentConversationFileReferences->getElements() as $agentConversationFileReference) {
            $referenceKey = $agentConversationFileReference->referenceKey;
            $driveSpaceId = $driveSpaceIdsByReferenceKey[$referenceKey] ?? null;
            if ($driveSpaceId === null || !isset($readableSpaceIds[$driveSpaceId])) {
                continue;
            }
            $driveNodeId = $agentConversationFileReference->driveNodeId;
            if ($driveNodeId === null) {
                if ($pathLookups >= static::MAX_PATH_LOOKUPS_PER_CALL) {
                    continue;
                }
                $pathLookups++;
                $driveNodeId = $this->findNodeIdOfPath($driveSpaceId, $agentConversationFileReference->path);
                if ($driveNodeId === null) {
                    $missingState = static::buildState($referenceKey, AgentConversationFileState::STATE_MISSING, null, $driveSpaceId, null);
                    $agentConversationFileStates->add($missingState);
                    continue;
                }
            }
            $nodeIdsByReferenceKeyBySpaceId[$driveSpaceId][$referenceKey] = $driveNodeId;
        }
        foreach ($nodeIdsByReferenceKeyBySpaceId as $driveSpaceId => $nodeIdsByReferenceKey) {
            $listItemsByNodeId = $this->findListItemsByNodeId($driveSpaceId, array_values(array_unique($nodeIdsByReferenceKey)));
            foreach ($nodeIdsByReferenceKey as $referenceKey => $driveNodeId) {
                $driveNodeListItem = $listItemsByNodeId[$driveNodeId] ?? null;
                $agentConversationFileState = static::buildStateOfListItem((string)$referenceKey, $driveSpaceId, $driveNodeId, $driveNodeListItem);
                $agentConversationFileStates->add($agentConversationFileState);
            }
        }
    }

    /**
     * The space of each reference, keyed by reference key: its own space id, else the space of its mount (no name or
     * the own drive: the conversation's own drive; a name: the space the reader reads under it). A connected drive
     * and a scratch drive have none here.
     *
     * @return array<string, int>
     */
    protected function resolveDriveSpaceIds(AIConversation $conversation, AgentConversationFileReferences $agentConversationFileReferences): array
    {
        $driveSpaceIdsByReferenceKey = [];
        /** @var array<string, int|null> $driveSpaceIdsByMountKey */
        $driveSpaceIdsByMountKey = [];
        foreach ($agentConversationFileReferences->getElements() as $agentConversationFileReference) {
            if (in_array($agentConversationFileReference->mountKind, [AIConversationFileChange::MOUNT_KIND_EXTERNAL_DRIVE, AIConversationFileChange::MOUNT_KIND_SCRATCH], true)) {
                continue;
            }
            $driveSpaceId = $agentConversationFileReference->driveSpaceId;
            if ($driveSpaceId === null) {
                $mountName = CloudDriveAgentConversationFilesRecorderService::normalizeMountName($agentConversationFileReference->mountName);
                $mountKey = $mountName ?? '';
                if (!array_key_exists($mountKey, $driveSpaceIdsByMountKey)) {
                    $driveSpace = $mountName === null ? $this->findOwnDriveSpaceOfConversation($conversation) : $this->getDriveSpacesService()->findReadableSpaceByMountName($mountName);
                    $driveSpaceIdsByMountKey[$mountKey] = $driveSpace !== null && isset($driveSpace->id) ? (int)$driveSpace->id : null;
                }
                $driveSpaceId = $driveSpaceIdsByMountKey[$mountKey];
            }
            if ($driveSpaceId !== null && $driveSpaceId > 0) {
                $driveSpaceIdsByReferenceKey[$agentConversationFileReference->referenceKey] = $driveSpaceId;
            }
        }
        return $driveSpaceIdsByReferenceKey;
    }

    /**
     * The spaces of the ids the reader may read (B2, one call per 5000 ids)
     *
     * @param int[] $driveSpaceIds
     * @return int[]
     */
    protected function findReadableSpaceIds(array $driveSpaceIds): array
    {
        return $this->getDriveSpacesService()->findSpaceIdsWithRight($driveSpaceIds, DriveScopeGrant::RIGHT_READ);
    }

    /**
     * The list items of the live nodes of one space by id (C1 with `driveNodeIds`, one call per 500): a node the
     * reader cannot read or a trashed one is left out
     *
     * @param int[] $driveNodeIds
     * @return array<int, DriveNodeListItem>
     */
    protected function findListItemsByNodeId(int $driveSpaceId, array $driveNodeIds): array
    {
        $driveSpace = new DriveSpace();
        $driveSpace->id = $driveSpaceId;
        $listItemsByNodeId = [];
        foreach (array_chunk($driveNodeIds, DriveNodeListQuery::MAX_NODE_IDS) as $driveNodeIdsChunk) {
            $driveNodeListQuery = new DriveNodeListQuery();
            $driveNodeListQuery->driveNodeIds = $driveNodeIdsChunk;
            $driveNodeListQuery->isRecursive = true;
            $driveNodeListQuery->includeSystem = true;
            $driveNodeListQuery->limit = count($driveNodeIdsChunk);
            $driveNodeListPage = $this->getDriveNodesService()->findNodeListPage($driveSpace, $driveNodeListQuery);
            foreach ($driveNodeListPage->items->getElements() as $driveNodeListItem) {
                $listItemsByNodeId[$driveNodeListItem->id] = $driveNodeListItem;
            }
        }
        return $listItemsByNodeId;
    }

    /** The id of the live node at the path of the space as the reader reads it; null when there is none */
    protected function findNodeIdOfPath(int $driveSpaceId, string $path): ?int
    {
        $path = trim(trim($path), '/');
        if ($path === '') {
            return null;
        }
        $driveSpace = new DriveSpace();
        $driveSpace->id = $driveSpaceId;
        $driveNode = $this->getDriveNodesService()->findNodeByPath($driveSpace, $path);
        return $driveNode instanceof DriveNode && $driveNode->id !== null && !$driveNode->isTrashed() ? (int)$driveNode->id : null;
    }

    /** The state of a node by its list item; no item (gone, trashed, not readable on its own) is MISSING */
    public static function buildStateOfListItem(string $referenceKey, int $driveSpaceId, int $driveNodeId, ?DriveNodeListItem $driveNodeListItem): AgentConversationFileState
    {
        if ($driveNodeListItem === null || $driveNodeListItem->trashedAt !== null) {
            return static::buildState($referenceKey, AgentConversationFileState::STATE_MISSING, null, $driveSpaceId, $driveNodeId);
        }
        if ($driveNodeListItem->nodeType === DriveNode::NODE_TYPE_FOLDER) {
            return static::buildState($referenceKey, AgentConversationFileState::STATE_RELEASED, null, $driveSpaceId, $driveNodeId);
        }
        // the newest version decides (the one the agent wrote); a released older one does not release it
        $scanStatus = $driveNodeListItem->latestVersionScanStatus ?? $driveNodeListItem->scanStatus;
        if ($driveNodeListItem->latestVersionScanStatus === DriveBlob::SCAN_STATUS_PURGING) {
            $scanStatus = $driveNodeListItem->scanStatus;
        }
        $state = static::mapScanStatus($scanStatus);
        $refusalReason = $state !== AgentConversationFileState::STATE_RELEASED ? $driveNodeListItem->latestVersionStateReason : null;
        return static::buildState($referenceKey, $state, $refusalReason, $driveSpaceId, $driveNodeId);
    }

    /** The conversation file state of a drive scan status ({@see DriveBlob::SCAN_STATUSES}); null (no version) is RELEASED */
    public static function mapScanStatus(?string $scanStatus): string
    {
        return match ($scanStatus) {
            null, DriveBlob::SCAN_STATUS_CLEAN => AgentConversationFileState::STATE_RELEASED,
            DriveBlob::SCAN_STATUS_INFECTED => AgentConversationFileState::STATE_QUARANTINED,
            DriveBlob::SCAN_STATUS_BLOCKED => AgentConversationFileState::STATE_BLOCKED,
            DriveBlob::SCAN_STATUS_PURGING => AgentConversationFileState::STATE_MISSING,
            // uploading, waiting, or a failed scan the drive's maintenance repeats: not released yet
            default => AgentConversationFileState::STATE_PENDING_SCAN,
        };
    }

    public static function buildState(string $referenceKey, string $state, ?string $refusalReason, ?int $driveSpaceId, ?int $driveNodeId): AgentConversationFileState
    {
        $agentConversationFileState = AgentConversationFileState::of($referenceKey, $state, true);
        $refusalReason = $refusalReason !== null ? trim($refusalReason) : null;
        $agentConversationFileState->refusalReason = $refusalReason !== null && $refusalReason !== '' ? mb_substr($refusalReason, 0, static::MAX_REFUSAL_REASON_CHARS) : null;
        $agentConversationFileState->driveSpaceId = $driveSpaceId;
        $agentConversationFileState->driveNodeId = $driveNodeId;
        return $agentConversationFileState;
    }

    /**
     * The USER context of the signed-in reader as the host's provider builds it (also when the row rights are lifted
     * around this call); null without a signed-in reader: nothing is visible then
     */
    protected function buildReaderContext(): ?DriveCallContext
    {
        if (AuthService::instance()->getAccount() === null) {
            return null;
        }
        $readerContext = $this->getDriveCallContextsService()->buildProviderContextOfSignedInAccount();
        $readerContext->mode = DriveCallContext::MODE_USER;
        return $readerContext;
    }

    /** The own drive of the conversation's agent space as the reader reads the agent space; never created here */
    protected function findOwnDriveSpaceOfConversation(AIConversation $conversation): ?DriveSpace
    {
        $agentSpaceId = (int)($conversation->agentSpaceId ?? 0);
        if ($agentSpaceId <= 0) {
            return null;
        }
        /** @var AgentSpacesService $agentSpacesService */
        $agentSpacesService = DDDService::instance()->getService(AgentSpacesService::class);
        $agentSpace = $agentSpacesService->find($agentSpaceId);
        if (!$agentSpace instanceof AgentSpace) {
            return null;
        }
        /** @var DriveSpaceMountResolverService $driveSpaceMountResolverService */
        $driveSpaceMountResolverService = DDDService::instance()->getService(DriveSpaceMountResolverService::class);
        return $driveSpaceMountResolverService->findOwnDriveSpace($agentSpace);
    }

    protected function getDriveCallContextsService(): DriveCallContextsService
    {
        /** @var DriveCallContextsService $driveCallContextsService */
        $driveCallContextsService = DDDService::instance()->getService(DriveCallContextsService::class);
        return $driveCallContextsService;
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
