<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\AI\FileChanges;

use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Conversations\AIConversation;
use DDD\Domain\AI\Entities\Conversations\FileChanges\AIConversationFileChange;
use DDD\Domain\AI\Entities\Conversations\FileChanges\AIConversationFileChangeDraft;
use DDD\Domain\AI\Entities\Drives\AgentDriveMount;
use DDD\Domain\AI\Services\Conversations\FileChanges\AIConversationFileChangesService;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileVersion;
use DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveStoreService;
use DDD\Domain\CloudDrive\Services\DriveNodesService;
use DDD\Domain\CloudDrive\Services\DriveVersionsService;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\ForbiddenException;
use DDD\Infrastructure\Exceptions\NotFoundException;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;
use DDD\Infrastructure\Untrusted\UntrustedContentHeaders;
use Throwable;

/**
 * The record of what the agent's drive tools changed (the file changes of `mgamadeus/ddd-agents`,
 * {@see AIConversationFileChangesService}): a file saved into a drive space as a version, and a file or folder moved,
 * renamed, trashed, restored or created. Registered only beside an agents package that keeps the record
 * ({@see \DDD\Modules\CloudDrive\CloudDriveModule::AGENT_FILE_CHANGES_CLASS}); a caller asks {@see isAvailable()} first.
 *
 * A saved file carries its drive ids at once (node, the version written, the version it replaced) and, for a text up
 * to the recorder's limit, the two texts to compare. They are read through the drive's checked read of a version
 * ({@see DriveVersionsService::readVersionContent()}): the rights of the account the call acts for, released content
 * only. A content the drive does not release leaves the record without a diff.
 *
 * Nothing here fails the tool that already changed the drive: building a record that fails is logged and skipped,
 * and the recorder itself never throws to a tool.
 */
class CloudDriveAgentFileChangesService extends Service
{
    /** @var string A file that is new at its path (the value of AIConversationFileChange::CHANGE_ADDED) */
    public const string CHANGE_ADDED = 'ADDED';

    /** @var string A file or folder moved to the trash (the value of AIConversationFileChange::CHANGE_DELETED) */
    public const string CHANGE_DELETED = 'DELETED';

    /** @var string A file or folder moved or renamed (the value of AIConversationFileChange::CHANGE_RENAMED) */
    public const string CHANGE_RENAMED = 'RENAMED';

    /** @var string A folder created (the value of AIConversationFileChange::CHANGE_DIRECTORY_CREATED) */
    public const string CHANGE_DIRECTORY_CREATED = 'DIRECTORY_CREATED';

    /** @var string A file the browser downloaded (the change type DOWNLOADED of the file changes of ddd-agents) */
    public const string CHANGE_DOWNLOADED = 'DOWNLOADED';

    /** @var string[] The changes that make a node material the conversation made itself */
    public const array OWN_MATERIAL_CHANGE_TYPES = [self::CHANGE_ADDED, self::CHANGE_DIRECTORY_CREATED, self::CHANGE_DOWNLOADED];

    /** @var string[] Content types beside `text/*` whose bytes are a text */
    public const array TEXT_CONTENT_TYPES = [
        'application/json',
        'application/x-ndjson',
        'application/xml',
        'application/javascript',
        'application/x-javascript',
        'application/x-yaml',
        'application/yaml',
        'application/toml',
        'application/sql',
        'application/x-sh',
        'application/x-httpd-php',
        'application/csv',
        'image/svg+xml',
    ];

    /**
     * @return bool Whether the installed agents package keeps the record of file changes
     */
    public static function isAvailable(): bool
    {
        return class_exists(AIConversationFileChangesService::class);
    }

    /**
     * Whether the conversation of the call (its whole delegation tree) made this node itself: a recorded change of the
     * tree added, downloaded or created it (the agent removes its own intermediate material without asking). False
     * without a conversation, without the record or for a node without an id.
     */
    public function isNodeMadeInConversationOfCall(AgentToolCallProvenance $callProvenance, DriveNode $driveNode): bool
    {
        if (!isset($driveNode->id)) {
            return false;
        }
        return array_key_exists((int)$driveNode->id, $this->findOwnMaterialSourcesOfConversationOfCall($callProvenance));
    }

    /**
     * The nodes the conversation of the call (its whole delegation tree) made itself, read from the record of its file
     * changes in ONE query ({@see OWN_MATERIAL_CHANGE_TYPES}): node id → the source of the first such change (`WEB` for
     * a web download, {@see AIConversationFileChange::SOURCE_WEB}). Empty without a conversation or without the record.
     *
     * @return array<int, string|null>
     */
    public function findOwnMaterialSourcesOfConversationOfCall(AgentToolCallProvenance $callProvenance): array
    {
        $aiConversationFileChangesService = $this->findRecorderOfCall($callProvenance);
        if ($aiConversationFileChangesService === null || !$callProvenance->conversation instanceof AIConversation) {
            return [];
        }
        $sourcesByNodeId = [];
        foreach ($aiConversationFileChangesService->findOfConversationTree($callProvenance->conversation)->getElements() as $aiConversationFileChange) {
            $driveNodeId = $aiConversationFileChange->driveNodeId ?? null;
            if ($driveNodeId === null || array_key_exists((int)$driveNodeId, $sourcesByNodeId)
                || !in_array($aiConversationFileChange->changeType ?? null, static::OWN_MATERIAL_CHANGE_TYPES, true)
            ) {
                continue;
            }
            $sourcesByNodeId[(int)$driveNodeId] = $aiConversationFileChange->source ?? null;
        }
        return $sourcesByNodeId;
    }

    /**
     * Records a file a drive tool saved as a version: ADDED for a new file, MODIFIED when it replaced a version, with
     * the drive ids and, where both sides are texts within the limit, the texts to compare. Nothing when no version
     * was written (the content was already the newest version) or the call keeps no record.
     *
     * @param AgentToolCallProvenance $callProvenance the call that saved the file
     * @param AgentDriveMount $agentDriveMount the mount the file lies in
     * @param DriveNode $savedNode the file as it is now
     * @param DriveFileVersion|null $writtenVersion the version the save wrote; null = none
     * @param int|null $previousVersionId the version it replaced as the newest; null for a new file
     * @param DriveNode|null $contentSourceNode a file whose released version holds the same bytes (the source of a copy)
     * @param DriveFileVersion|null $contentSourceVersion that version: read when the written one is not released yet
     * @return void
     */
    public function recordSavedFile(
        AgentToolCallProvenance $callProvenance,
        AgentDriveMount $agentDriveMount,
        DriveNode $savedNode,
        ?DriveFileVersion $writtenVersion,
        ?int $previousVersionId,
        ?DriveNode $contentSourceNode = null,
        ?DriveFileVersion $contentSourceVersion = null
    ): void {
        if ($writtenVersion === null) {
            return;
        }
        $aiConversationFileChangesService = $this->findRecorderOfCall($callProvenance);
        if ($aiConversationFileChangesService === null) {
            return;
        }
        try {
            $driveVersionsService = $this->getDriveVersionsService();
            // the ingest fills what the write did not know yet (sha256, the type read from the bytes)
            $currentVersion = $driveVersionsService->findVersionsByIds([(int)$writtenVersion->id])->first();
            $writtenVersion = $currentVersion instanceof DriveFileVersion ? $currentVersion : $writtenVersion;
            $previousVersion = $previousVersionId !== null ? $driveVersionsService->findVersionsByIds([$previousVersionId])->first() : null;
            $fileChangeDraft = $this->buildDraft(
                $callProvenance,
                $agentDriveMount,
                $savedNode,
                $previousVersionId === null ? AIConversationFileChange::CHANGE_ADDED : AIConversationFileChange::CHANGE_MODIFIED
            );
            $fileChangeDraft->driveFileVersionId = (int)$writtenVersion->id;
            $fileChangeDraft->previousDriveFileVersionId = $previousVersionId;
            $fileChangeDraft->sha256After = $writtenVersion->sha256 !== null ? strtolower($writtenVersion->sha256) : null;
            $fileChangeDraft->sizeAfter = $writtenVersion->sizeBytes !== null ? (int)$writtenVersion->sizeBytes : null;
            $fileChangeDraft->contentType = $writtenVersion->contentType ?? $savedNode->contentType;
            if ($previousVersion instanceof DriveFileVersion) {
                $fileChangeDraft->sha256Before = $previousVersion->sha256 !== null ? strtolower($previousVersion->sha256) : null;
                $fileChangeDraft->sizeBefore = $previousVersion->sizeBytes !== null ? (int)$previousVersion->sizeBytes : null;
            }
            $this->applyTextsOfVersions(
                $fileChangeDraft,
                $savedNode,
                $previousVersion instanceof DriveFileVersion ? $previousVersion : null,
                $writtenVersion,
                $aiConversationFileChangesService->getSettings()->textMaxBytesPerSide,
                $contentSourceNode,
                $contentSourceVersion
            );
        } catch (Throwable $buildFailure) {
            $this->logSkippedRecord($buildFailure, 'a saved file', $savedNode);
            return;
        }
        $aiConversationFileChangesService->recordFileChange($callProvenance, $fileChangeDraft);
    }

    /**
     * Records a change of a file or folder that wrote no content: a move or rename (RENAMED with the path before),
     * a node moved to the trash (DELETED), a restored node (ADDED; a folder DIRECTORY_CREATED) or a created folder
     * (DIRECTORY_CREATED). Never a diff. Nothing when the call keeps no record.
     *
     * @param AgentToolCallProvenance $callProvenance the call that changed the node
     * @param AgentDriveMount $agentDriveMount the mount the node lies in
     * @param DriveNode $driveNode the node after the change (before it for a trashed node)
     * @param string $changeType one of the CHANGE_* constants of this class
     * @param string|null $path the path of the node in its space; null = read from the node
     * @param string|null $previousPath the path before a move or rename
     * @return void
     */
    public function recordNodeChange(
        AgentToolCallProvenance $callProvenance,
        AgentDriveMount $agentDriveMount,
        DriveNode $driveNode,
        string $changeType,
        ?string $path = null,
        ?string $previousPath = null
    ): void {
        $aiConversationFileChangesService = $this->findRecorderOfCall($callProvenance);
        if ($aiConversationFileChangesService === null) {
            return;
        }
        try {
            if ($driveNode->isFolder() && $changeType === AIConversationFileChange::CHANGE_ADDED) {
                $changeType = AIConversationFileChange::CHANGE_DIRECTORY_CREATED;
            }
            $fileChangeDraft = $this->buildDraft($callProvenance, $agentDriveMount, $driveNode, $changeType, $path);
            $fileChangeDraft->previousPath = $previousPath;
            $fileChangeDraft->diffState = AIConversationFileChange::DIFF_STATE_NONE;
            if ($driveNode->isFile()) {
                $fileChangeDraft->contentType = $driveNode->contentType;
                $latestVersionId = $driveNode->latestVersionId !== null ? (int)$driveNode->latestVersionId : null;
                $sha256 = $driveNode->sha256 !== null ? strtolower($driveNode->sha256) : null;
                $sizeBytes = $driveNode->sizeBytes !== null ? (int)$driveNode->sizeBytes : null;
                if ($changeType === AIConversationFileChange::CHANGE_DELETED) {
                    $fileChangeDraft->previousDriveFileVersionId = $latestVersionId;
                    $fileChangeDraft->sha256Before = $sha256;
                    $fileChangeDraft->sizeBefore = $sizeBytes;
                } else {
                    $fileChangeDraft->driveFileVersionId = $latestVersionId;
                    $fileChangeDraft->sha256After = $sha256;
                    $fileChangeDraft->sizeAfter = $sizeBytes;
                    if ($changeType === AIConversationFileChange::CHANGE_RENAMED) {
                        // the content stayed what it was
                        $fileChangeDraft->sha256Before = $sha256;
                        $fileChangeDraft->sizeBefore = $sizeBytes;
                    }
                }
            }
        } catch (Throwable $buildFailure) {
            $this->logSkippedRecord($buildFailure, 'a changed file or folder', $driveNode);
            return;
        }
        $aiConversationFileChangesService->recordFileChange($callProvenance, $fileChangeDraft);
    }

    /**
     * The draft every record of a drive tool starts from: source CLOUDDRIVE, the mount (the own drive, a scratch
     * drive of an isolated run, else a shared space with its mount name), the space, the node and its path in the
     * space.
     *
     * @param AgentToolCallProvenance $callProvenance
     * @param AgentDriveMount $agentDriveMount
     * @param DriveNode $driveNode
     * @param string $changeType
     * @param string|null $path null = read from the node
     * @return AIConversationFileChangeDraft
     */
    public function buildDraft(AgentToolCallProvenance $callProvenance, AgentDriveMount $agentDriveMount, DriveNode $driveNode, string $changeType, ?string $path = null): AIConversationFileChangeDraft
    {
        $fileChangeDraft = AIConversationFileChangeDraft::forChange(
            AIConversationFileChange::SOURCE_CLOUDDRIVE,
            $changeType,
            $path ?? $this->getDriveNodesService()->buildPath($driveNode),
            $this->findMountKind($callProvenance, $agentDriveMount)
        );
        $fileChangeDraft->mountName = $agentDriveMount->isOwnDrive || $agentDriveMount->mountName === '' ? null : $agentDriveMount->mountName;
        $fileChangeDraft->driveSpaceId = (int)$agentDriveMount->spaceKey > 0 ? (int)$agentDriveMount->spaceKey : ($driveNode->driveSpaceId !== null ? (int)$driveNode->driveSpaceId : null);
        $fileChangeDraft->driveNodeId = $driveNode->id !== null ? (int)$driveNode->id : null;
        return $fileChangeDraft;
    }

    /**
     * Fills the texts of a saved file where both sides can be texts within the limit; otherwise the draft says why it
     * has no diff: BINARY for a content type that is no text, TOO_LARGE for a side above the limit, UNAVAILABLE when
     * the drive releases no content of a side to the caller. A new file has no text before.
     *
     * @param AIConversationFileChangeDraft $fileChangeDraft filled here
     * @param DriveNode $savedNode
     * @param DriveFileVersion|null $previousVersion null for a new file
     * @param DriveFileVersion $writtenVersion
     * @param int $textMaxBytesPerSide
     * @param DriveNode|null $contentSourceNode
     * @param DriveFileVersion|null $contentSourceVersion
     * @return void
     */
    protected function applyTextsOfVersions(
        AIConversationFileChangeDraft $fileChangeDraft,
        DriveNode $savedNode,
        ?DriveFileVersion $previousVersion,
        DriveFileVersion $writtenVersion,
        int $textMaxBytesPerSide,
        ?DriveNode $contentSourceNode,
        ?DriveFileVersion $contentSourceVersion
    ): void {
        if (!static::isPossiblyTextContentType($writtenVersion->contentType ?? $savedNode->contentType)
            || ($previousVersion !== null && !static::isPossiblyTextContentType($previousVersion->contentType))) {
            $fileChangeDraft->isBinary = true;
            $fileChangeDraft->diffState = AIConversationFileChange::DIFF_STATE_BINARY;
            return;
        }
        if ((int)($writtenVersion->sizeBytes ?? 0) > $textMaxBytesPerSide || ($previousVersion !== null && (int)($previousVersion->sizeBytes ?? 0) > $textMaxBytesPerSide)) {
            $fileChangeDraft->diffState = AIConversationFileChange::DIFF_STATE_TOO_LARGE;
            return;
        }
        $textAfter = $this->readVersionTextOrNull($savedNode, $writtenVersion, $textMaxBytesPerSide);
        if ($textAfter === null && $contentSourceNode !== null && $contentSourceVersion !== null) {
            // the written version waits for its ingest: the version it was copied from holds the same bytes
            $textAfter = $this->readVersionTextOrNull($contentSourceNode, $contentSourceVersion, $textMaxBytesPerSide);
        }
        $textBefore = $previousVersion !== null ? $this->readVersionTextOrNull($savedNode, $previousVersion, $textMaxBytesPerSide) : null;
        if ($textAfter === null || ($previousVersion !== null && $textBefore === null)) {
            $fileChangeDraft->diffState = AIConversationFileChange::DIFF_STATE_UNAVAILABLE;
            return;
        }
        $fileChangeDraft->textBefore = $textBefore;
        $fileChangeDraft->textAfter = $textAfter;
    }

    /**
     * The bytes of a version through the drive's checked read; null when the drive releases none to the caller (no
     * right, a content waiting for or refused by its scan, a trashed file), the content is larger than the limit or
     * it is missing in the store.
     *
     * @param DriveNode $driveNode
     * @param DriveFileVersion $driveFileVersion
     * @param int $maxBytes
     * @return string|null
     */
    protected function readVersionTextOrNull(DriveNode $driveNode, DriveFileVersion $driveFileVersion, int $maxBytes): ?string
    {
        try {
            return $this->getDriveVersionsService()->readVersionContent($driveNode, $driveFileVersion, $maxBytes);
        } catch (NotFoundException|ForbiddenException|BadRequestException) {
            // the drive releases no content of that version to this caller: the record has no diff
            return null;
        }
    }

    /**
     * @param string|null $contentType
     * @return bool Whether bytes of that type can be a text: `text/*`, the text types of {@see TEXT_CONTENT_TYPES},
     *     or a type that says nothing about the bytes (the comparison then decides)
     */
    public static function isPossiblyTextContentType(?string $contentType): bool
    {
        $normalizedContentType = UntrustedContentHeaders::normalizeContentType($contentType);
        if ($normalizedContentType === '' || $normalizedContentType === UntrustedContentHeaders::OPAQUE_CONTENT_TYPE) {
            return true;
        }
        return str_starts_with($normalizedContentType, 'text/') || in_array($normalizedContentType, static::TEXT_CONTENT_TYPES, true);
    }

    /**
     * @param AgentToolCallProvenance $callProvenance
     * @param AgentDriveMount $agentDriveMount
     * @return string one of the AIConversationFileChange::MOUNT_KIND_* constants
     */
    protected function findMountKind(AgentToolCallProvenance $callProvenance, AgentDriveMount $agentDriveMount): string
    {
        if (!$agentDriveMount->isOwnDrive) {
            return AIConversationFileChange::MOUNT_KIND_SHARED_DRIVE;
        }
        /** @var CloudDriveAgentDriveStoreService $cloudDriveAgentDriveStoreService */
        $cloudDriveAgentDriveStoreService = DDDService::instance()->getService(CloudDriveAgentDriveStoreService::class);
        return $cloudDriveAgentDriveStoreService->isScratchDriveCall($callProvenance)
            ? AIConversationFileChange::MOUNT_KIND_SCRATCH
            : AIConversationFileChange::MOUNT_KIND_OWN_DRIVE;
    }

    /**
     * The recorder, when it keeps a record for the call (a conversation's tool call, the record switched on, its
     * table there); null otherwise.
     *
     * @param AgentToolCallProvenance $callProvenance
     * @return AIConversationFileChangesService|null
     */
    protected function findRecorderOfCall(AgentToolCallProvenance $callProvenance): ?AIConversationFileChangesService
    {
        if (!static::isAvailable()) {
            return null;
        }
        /** @var AIConversationFileChangesService $aiConversationFileChangesService */
        $aiConversationFileChangesService = DDDService::instance()->getService(AIConversationFileChangesService::class);
        return $aiConversationFileChangesService->isRecordedForCall($callProvenance) ? $aiConversationFileChangesService : null;
    }

    /**
     * @param Throwable $buildFailure
     * @param string $what
     * @param DriveNode $driveNode
     * @return void
     */
    protected function logSkippedRecord(Throwable $buildFailure, string $what, DriveNode $driveNode): void
    {
        DDDService::instance()->getLogger()->warning('[CloudDrive] file change not recorded', [
            'what' => $what,
            'driveNodeId' => $driveNode->id ?? null,
            'driveSpaceId' => $driveNode->driveSpaceId ?? null,
            'exception' => get_class($buildFailure),
            'message' => mb_substr($buildFailure->getMessage(), 0, 500),
        ]);
    }

    protected function getDriveVersionsService(): DriveVersionsService
    {
        /** @var DriveVersionsService $driveVersionsService */
        $driveVersionsService = DDDService::instance()->getService(DriveVersionsService::class);
        return $driveVersionsService;
    }

    protected function getDriveNodesService(): DriveNodesService
    {
        /** @var DriveNodesService $driveNodesService */
        $driveNodesService = DDDService::instance()->getService(DriveNodesService::class);
        return $driveNodesService;
    }
}
