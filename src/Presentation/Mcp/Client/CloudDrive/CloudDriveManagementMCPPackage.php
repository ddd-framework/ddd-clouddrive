<?php

declare(strict_types=1);

namespace DDD\Presentation\Mcp\Client\CloudDrive;

use DDD\Domain\CloudDrive\Services\Content\DriveHostUrlsService;
use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Conversations\Messages\Outcomes\ToolCallOutcome;
use DDD\Domain\AI\Entities\Conversations\Messages\Outcomes\ToolCallOutcomeFileReference;
use DDD\Domain\AI\Entities\Conversations\Messages\Outcomes\ToolCallOutcomeIssue;
use DDD\Domain\AI\Entities\Conversations\Messages\Outcomes\ToolCallOutcomeTarget;
use DDD\Domain\AI\Entities\Conversations\Agent\Decisions\OwnerConsent\OwnerConsentLine;
use DDD\Domain\AI\Entities\Conversations\Agent\Decisions\OwnerConsent\OwnerConsentRequest;
use DDD\Domain\AI\Entities\Conversations\Agent\Decisions\OwnerConsent\OwnerConsentReservation;
use DDD\Domain\AI\Entities\Drives\AgentDriveFiles;
use DDD\Domain\AI\Entities\Drives\AgentDriveMount;
use DDD\Domain\AI\Entities\Drives\AgentDriveMounts;
use DDD\Domain\AI\Entities\Drives\AgentDrivePath;
use DDD\Domain\AI\Entities\MCPPackages\MCPPackage;
use DDD\Domain\AI\Entities\MCPPackages\MCPRequiresAccountRights;
use DDD\Domain\CloudDrive\Entities\AI\Rights\CloudDriveAccountRights;
use DDD\Domain\AI\Entities\MCPPackages\MCPTool;
use DDD\Domain\AI\Entities\MCPPackages\MCPToolEffect;
use DDD\Domain\AI\Entities\MCPPackages\MCPToolParallelSafe;
use DDD\Domain\AI\Entities\MCPPackages\MCPToolRequiresOwnerConfirmation;
use DDD\Domain\AI\Entities\MCPPackages\MCPToolSummary;
use DDD\Domain\AI\Services\Conversations\Agent\OwnerConsentsService;
use DDD\Domain\AI\Services\Conversations\AIConversationMessagesService;
use DDD\Domain\AI\Services\Drives\AgentDriveStoresService;
use DDD\Domain\CloudDrive\Entities\AI\ConsentSteps\DriveOrganizeConsentStepTexts;
use DDD\Domain\CloudDrive\Entities\AI\Conversations\Widgets\DriveFolderConversationWidget;
use DDD\Domain\CloudDrive\Entities\AI\Conversations\Widgets\DriveLocationConversationWidget;
use DDD\Domain\CloudDrive\Entities\AI\Mounts\DriveChangedNode;
use DDD\Domain\CloudDrive\Entities\AI\Mounts\DriveChangedNodes;
use DDD\Domain\CloudDrive\Entities\AI\Mounts\DriveMountedNode;
use DDD\Domain\AI\Services\Conversations\Agent\AgentToolCallScopeService;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\AI\Entities\Drives\AgentDriveFile;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileVersionListItems;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileVersionListItem;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodes;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveCommitResolution;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveCommitResolutions;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveCommitResult;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveWorkingCopyEntry;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveWorkingCopy;
use DDD\Domain\CloudDrive\Entities\Contexts\DriveScopeGrant;
use DDD\Domain\CloudDrive\Services\AI\AgentDriveServiceCallsService;
use DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveStoreService;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveAgentStoreService;
use DDD\Domain\AI\Entities\Connections\AgentConnectionPermission;
use DDD\Domain\CloudDrive\Services\AI\FileChanges\CloudDriveAgentFileChangesService;
use DDD\Domain\CloudDrive\Services\DriveNodesService;
use DDD\Domain\CloudDrive\Services\DriveSpacesService;
use DDD\Domain\CloudDrive\Services\DriveVersionsService;
use DDD\Domain\CloudDrive\Services\DriveWorkingCopiesService;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Exceptions\ForbiddenException;
use DDD\Infrastructure\Exceptions\NotFoundException;
use DDD\Infrastructure\Services\DDDService;
use DDD\Presentation\Mcp\Client\CloudDrive\Dtos\DriveChangesCommitRequestDto;
use DDD\Presentation\Mcp\Client\CloudDrive\Dtos\DriveFileEventsListRequestDto;
use DDD\Presentation\Mcp\Client\CloudDrive\Dtos\DriveFileVersionRescanRequestDto;
use DDD\Presentation\Mcp\Client\CloudDrive\Dtos\DriveFolderCreateRequestDto;
use DDD\Presentation\Mcp\Client\CloudDrive\Dtos\DriveFileGetRequestDto;
use DDD\Presentation\Mcp\Client\CloudDrive\Dtos\DriveFilesOrganizeRequestDto;
use DDD\Presentation\Mcp\Client\CloudDrive\Dtos\DriveFilesRestoreRequestDto;
use DDD\Presentation\Mcp\Client\CloudDrive\Dtos\DriveFilesTrashRequestDto;
use DDD\Presentation\Mcp\Client\CloudDrive\Dtos\DriveFolderShowRequestDto;
use DDD\Presentation\Mcp\Client\CloudDrive\Dtos\DriveLocationShowRequestDto;
use DDD\Presentation\Mcp\Client\CloudDrive\Dtos\DriveMcpResponseDto;
use DDD\Presentation\Mcp\Client\CloudDrive\Dtos\DriveSpaceGetRequestDto;
use DDD\Presentation\Mcp\Client\CloudDrive\Dtos\DriveSpaceSettingsSetRequestDto;
use DDD\Presentation\Mcp\Client\CloudDrive\Dtos\DriveStatusRequestDto;

/**
 * The cloud drive's own agent tools: the working copy of the own drive (status, commit with conflict decisions), and
 * reading facts of, organising, trashing and restoring files in the mounted spaces (skill `CloudDrive.Management`).
 * In the own drive the agent uses the shell (mv, mkdir, rm) and commits; finding, browsing, reading and copying are
 * the `agent.files` tools of ddd-agents.
 */
#[MCPRequiresAccountRights(CloudDriveAccountRights::USE_DRIVE)]
class CloudDriveManagementMCPPackage extends MCPPackage
{
    public static ?string $name = 'cloudDrive.management';

    /** @var int The versions getDriveFile lists of a file, newest first */
    public const int LISTED_VERSIONS_OF_FILE = 20;

    /**
     * @var string The setting that holds back a `mine` resolution until the call confirms it (`confirmMine`): off by
     *     default, the conflict answer then only tells the model to look at the drive's version first
     */
    public const string SETTING_HOLD_MINE_UNTIL_CONFIRMED = 'CloudDrive.settings.agentCommits.holdMineUntilConfirmed';

    /** @var string The line of a held-back `mine`: the path (three times) */
    public const string MINE_HELD_BACK_LINE = 'not saved: %s — someone changed the drive\'s version after your copy, and mine replaces it: changes only that version holds would be lost (kept in its history only). Read the drive\'s version first (the side file `drive status` names, or the file in the drive), carry over what should stay, then call again with resolve %s=mine and confirmMine %s.';

    public static ?string $description = 'The cloud drive: driveStatus and commitDriveChanges for the own drive (the workspace), getDriveFile, listDriveFileEvents and getDriveSpace without a download, organizeDriveFiles, createDriveFolder, trashDriveFiles, restoreDriveFiles, rescanDriveFileVersion and setDriveSpaceSettings in mounted spaces, showDriveFolder to open a folder beside the chat, showDriveLocation as a link.';

    public const int MAX_TRASH_PATHS = 50;
    public const string OWN_SPACE_FILTER = 'own';
    public const int DEFAULT_EVENTS_LIMIT = 30;
    public const int MAX_EVENTS_LIMIT = 100;

    /** The kinds of change of an organize step (part of its target key, {@see findOrganizeChangeKind()}) */
    public const string ORGANIZE_CHANGE_MOVE = 'move';
    public const string ORGANIZE_CHANGE_RENAME = 'rename';
    public const string ORGANIZE_CHANGE_METADATA = 'metadata';

    /**
     * The state of the own drive and the mounts: uncommitted changes (with conflicts and their reason), every mount
     * with its write mode. Read it before a commit and when a commit reported a conflict.
     *
     * @example {}
     */
    #[MCPTool]
    #[MCPToolEffect(MCPToolEffect::READ)]
    #[MCPToolParallelSafe('reads of the drive service')]
    #[MCPToolSummary('The own drive\'s uncommitted changes and conflicts, and every mount with its write mode.')]
    public function driveStatus(
        DriveStatusRequestDto $requestDto,
        AgentDriveStoresService $agentDriveStoresService,
        DriveWorkingCopiesService $driveWorkingCopiesService,
        AgentToolCallProvenance $callProvenance
    ): DriveMcpResponseDto {
        $agentDriveMounts = $agentDriveStoresService->findMountsOfCall($callProvenance);
        $statusLines = $agentDriveMounts->count() > 0 ? explode("\n", $agentDriveMounts->buildStateLines()) : ['no drive mounted'];
        $driveWorkingCopy = $this->findOwnWorkingCopy($agentDriveMounts, $callProvenance);
        if ($driveWorkingCopy === null) {
            return DriveMcpResponseDto::withLines($statusLines, 'No working copy of the own drive in this conversation.');
        }
        $changeLines = [];
        foreach ($driveWorkingCopiesService->findCurrentEntries($driveWorkingCopy)->getElements() as $driveWorkingCopyEntry) {
            if (!$requestDto->all && str_starts_with((string)$driveWorkingCopyEntry->path, 'work/')) {
                continue;
            }
            $changeLines[] = '- ' . $driveWorkingCopyEntry->path . ' · ' . strtolower((string)$driveWorkingCopyEntry->changeKind)
                . ($driveWorkingCopyEntry->hasConflict() ? ' · CONFLICT: ' . $driveWorkingCopyEntry->conflictReason . ' (commitDriveChanges with resolve)' : ' · uncommitted');
        }
        return DriveMcpResponseDto::withLines([...$statusLines, ...($changeLines === [] ? ['nothing uncommitted'] : $changeLines)]);
    }

    /**
     * Commits the saved changes of the own drive as versions with the message as comment (the turn end commits what is
     * left automatically). A file someone changed meanwhile is a conflict and stays uncommitted: decide with
     * `resolve` — `path=mine`, `path=theirs` or `path=both:<new name>`. Before `mine`, read the drive's version (the side
     * file `drive status` names, or the file in the drive): mine replaces it, so carry its changes you keep into your
     * file first.
     *
     * @example {"message": "Zuordnung der Gewinncodes"}
     * @example {"message": "Plan revised", "paths": ["reports/Plan.md"], "resolve": ["reports/Plan.md=mine"]}
     */
    #[MCPTool]
    #[MCPToolEffect(MCPToolEffect::WORKSPACE)]
    #[MCPToolSummary('Commits the own drive\'s saved changes as versions with a message; conflicts stay uncommitted until resolved (mine, theirs, both).')]
    public function commitDriveChanges(
        DriveChangesCommitRequestDto $requestDto,
        AgentDriveStoresService $agentDriveStoresService,
        DriveWorkingCopiesService $driveWorkingCopiesService,
        AgentToolCallProvenance $callProvenance
    ): DriveMcpResponseDto {
        $message = trim($requestDto->message);
        if ($message === '') {
            throw new BadRequestException('commitDriveChanges needs a `message`: one line saying what changed.');
        }
        $driveWorkingCopy = $this->findOwnWorkingCopy($agentDriveStoresService->findMountsOfCall($callProvenance), $callProvenance);
        if ($driveWorkingCopy === null) {
            throw new BadRequestException('This conversation has no own drive to commit to.');
        }
        $driveCommitResolutions = $this->parseResolutions($requestDto->resolve);
        $heldBackMineResolutions = static::isMineHeldUntilConfirmed()
            ? static::findUnconfirmedMineResolutions($driveCommitResolutions, $requestDto->confirmMine)
            : new DriveCommitResolutions();
        foreach ($heldBackMineResolutions->getElements() as $heldBackMineResolution) {
            $driveCommitResolutions->remove($heldBackMineResolution);
        }
        $driveCommitResult = $driveWorkingCopiesService->commitChanges(
            $driveWorkingCopy,
            mb_substr($message, 0, 2000),
            $requestDto->paths !== [] ? array_values(array_map('strval', $requestDto->paths)) : null,
            $driveCommitResolutions,
            $requestDto->paths === [] && isset($callProvenance->conversation?->id) ? (string)$callProvenance->conversation->getTreeRootConversationId() : null
        );
        if (static::isOutcomeReportingAvailable()) {
            $callProvenance->reportOutcome(static::buildCommitOutcome($driveCommitResult));
        }
        return DriveMcpResponseDto::withLines(static::buildCommitAnswerLines($driveCommitResult, $heldBackMineResolutions));
    }

    /**
     * The answer of a commit: its summary, where a held-back `mine` of a path that is still a conflict replaces that
     * path's conflict line ({@see self::MINE_HELD_BACK_LINE}); a held-back `mine` of a path without conflict was committed
     * normally and gets no line
     *
     * @return string[]
     */
    public static function buildCommitAnswerLines(DriveCommitResult $driveCommitResult, DriveCommitResolutions $heldBackMineResolutions): array
    {
        $heldBackPaths = [];
        foreach ($heldBackMineResolutions->getElements() as $heldBackMineResolution) {
            $heldBackPaths[static::normalizeResolvePath($heldBackMineResolution->path)] = $heldBackMineResolution->path;
        }
        $heldBackLinesByPath = [];
        foreach (($driveCommitResult->conflictedFiles?->getElements() ?? []) as $conflictedFile) {
            $conflictedPath = static::normalizeResolvePath((string)$conflictedFile->path);
            if (isset($heldBackPaths[$conflictedPath])) {
                $heldBackLinesByPath[(string)$conflictedFile->path] = sprintf(static::MINE_HELD_BACK_LINE, $conflictedFile->path, $conflictedFile->path, $conflictedFile->path);
            }
        }
        $answerLines = [];
        foreach (explode("\n", $driveCommitResult->buildSummaryLine()) as $summaryLine) {
            foreach ($heldBackLinesByPath as $conflictedPath => $heldBackLine) {
                if (str_starts_with($summaryLine, DriveCommitResult::CONFLICT_LINE_PREFIX . $conflictedPath . ' ')) {
                    $summaryLine = $heldBackLine;
                    break;
                }
            }
            $answerLines[] = $summaryLine;
        }
        return $answerLines;
    }

    /** A path of `resolve` / `confirmMine` as the drive compares it: trimmed, without a leading slash */
    public static function normalizeResolvePath(string $path): string
    {
        return ltrim(trim($path), '/');
    }

    /** Whether a `mine` resolution waits for its confirmation (`agentCommits.holdMineUntilConfirmed`, default false) */
    public static function isMineHeldUntilConfirmed(): bool
    {
        return filter_var(Config::getSetting(static::SETTING_HOLD_MINE_UNTIL_CONFIRMED), FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * The `mine` resolutions whose path the call does not confirm: they are held back (the path stays a conflict)
     *
     * @param string[] $confirmedMinePaths
     */
    public static function findUnconfirmedMineResolutions(DriveCommitResolutions $driveCommitResolutions, array $confirmedMinePaths): DriveCommitResolutions
    {
        $confirmedPaths = array_map(static fn (mixed $path): string => static::normalizeResolvePath((string)$path), $confirmedMinePaths);
        $unconfirmedMineResolutions = new DriveCommitResolutions();
        foreach ($driveCommitResolutions->getElements() as $driveCommitResolution) {
            if ($driveCommitResolution->resolution === DriveCommitResolution::RESOLUTION_MINE
                && !in_array(static::normalizeResolvePath($driveCommitResolution->path), $confirmedPaths, true)) {
                $unconfirmedMineResolutions->add($driveCommitResolution);
            }
        }
        return $unconfirmedMineResolutions;
    }

    /**
     * The facts of one file without a download: path, size, type, tags, description, origin and its versions
     * (number, date, comment, state).
     *
     * @example {"path": "reports/Plan.md"}
     * @example {"path": "drive/812"}
     */
    #[MCPTool]
    #[MCPToolEffect(MCPToolEffect::READ)]
    #[MCPToolParallelSafe('reads of the drive service')]
    #[MCPToolSummary('The facts and the versions of one drive file, without a download.')]
    public function getDriveFile(
        DriveFileGetRequestDto $requestDto,
        AgentDriveStoresService $agentDriveStoresService,
        DriveVersionsService $driveVersionsService,
        CloudDriveAgentDriveStoreService $cloudDriveAgentDriveStoreService,
        AgentToolCallProvenance $callProvenance
    ): DriveMcpResponseDto {
        $driveMountedNode = $this->requireNodeOfArgument($agentDriveStoresService, $cloudDriveAgentDriveStoreService, $callProvenance, $requestDto->path);
        $agentDriveMount = $driveMountedNode->agentDriveMount;
        $driveNode = $driveMountedNode->driveNode;
        $agentDriveFile = $cloudDriveAgentDriveStoreService->buildAgentDriveFile($agentDriveMount, $driveNode);
        $agentDriveFiles = new AgentDriveFiles();
        $agentDriveFiles->add($agentDriveFile);
        // the conversation's own download or copy reads as its own material, as in listFiles and findFiles
        $cloudDriveAgentDriveStoreService->markOwnMaterialOfCall($callProvenance, $agentDriveFiles);
        $fileLines = ['- ' . $agentDriveFile->buildLlmLine()];
        if ($driveNode->copiedFromNodeId !== null) {
            $fileLines[] = 'copied from drive/' . $driveNode->copiedFromNodeId . ' (no sync afterwards)';
        }
        if ($driveNode->isFile()) {
            // the newest version that is not released reads like the head line: one state, one wording
            $newestVersionStateText = $agentDriveFile->buildStateText();
            $listedVersions = 0;
            foreach ($driveVersionsService->findVersionListItems($driveNode)->getElements() as $driveFileVersionListItem) {
                if (++$listedVersions > static::LISTED_VERSIONS_OF_FILE) {
                    break;
                }
                $fileLines[] = sprintf(
                    '  v%d · %s · %s%s',
                    $driveFileVersionListItem->versionNumber,
                    $driveFileVersionListItem->createdAt?->format('Y-m-d H:i') ?? '',
                    $this->buildVersionStateText($driveFileVersionListItem, $newestVersionStateText),
                    $driveFileVersionListItem->comment !== null ? ' · ' . $driveFileVersionListItem->comment : ''
                );
            }
        }
        return DriveMcpResponseDto::withLines($fileLines);
    }

    /**
     * Moves, renames, tags or describes one file or folder of a mounted space. A read-only mount refuses; a space
     * people outside the staff see asks the owner first. In the own drive use mv in the shell and commit. To rename
     * AND move one file, give `rename` and `moveTo` in ONE call (one step); a second call for the same file and the same
     * kind of change replaces the first while the owner has not answered it. A writable connected drive
     * (`drivespaces/<name>/…`, `external/<id>`) takes one rename or one move into a folder of the same drive per call,
     * through its connection; no tags or description there. A file still waiting for its malware scan is organized like
     * any other: only its content waits, and the scan's result applies to it under its new name and place.
     *
     * @example {"path": "drivespaces/library/Brand/Logo alt.svg", "moveTo": "drivespaces/library/Brand/Archiv"}
     * @example {"path": "drive/812", "moveTo": "drivespaces/library/Brand/Archiv", "rename": "Logo 2025.svg"}
     * @example {"path": "drive/812", "tags": ["logo", "2026"], "description": "Logo der Sommeraktion"}
     */
    #[MCPTool]
    #[MCPToolEffect(MCPToolEffect::WRITE)]
    #[MCPToolRequiresOwnerConfirmation]
    #[MCPToolSummary('Moves, renames, tags or describes one file or folder of a mounted drive space.')]
    public function organizeDriveFiles(
        DriveFilesOrganizeRequestDto $requestDto,
        AgentDriveStoresService $agentDriveStoresService,
        DriveNodesService $driveNodesService,
        OwnerConsentsService $ownerConsentsService,
        CloudDriveAgentDriveStoreService $cloudDriveAgentDriveStoreService,
        AgentToolCallProvenance $callProvenance
    ): DriveMcpResponseDto {
        $newName = $requestDto->rename !== null && trim($requestDto->rename) !== '' ? trim($requestDto->rename) : null;
        // before the write gate: a spoofed name never reaches the owner's consent card
        if ($newName !== null) {
            static::requireValidNewNodeName('rename', $newName);
        }
        $externalPath = $this->findExternalPathOfArgument($agentDriveStoresService, $callProvenance, $requestDto->path);
        if ($externalPath !== null) {
            // a connected drive: the write goes through its connection, the FILES level of the place decides
            $driveMcpResponseDto = $this->organizeExternalItem($agentDriveStoresService, $callProvenance, $requestDto, $externalPath, $newName);
            if (static::isOutcomeReportingAvailable()) {
                $callProvenance->reportOutcome(static::buildExternalItemOutcome(static::findOrganizeActionKey($requestDto, $newName), $requestDto->path));
            }
            return $driveMcpResponseDto;
        }
        $driveMountedNode = $this->requireNodeOfArgument($agentDriveStoresService, $cloudDriveAgentDriveStoreService, $callProvenance, $requestDto->path);
        $agentDriveMount = $driveMountedNode->agentDriveMount;
        $driveNode = $driveMountedNode->driveNode;
        $targetFolderNode = null;
        if ($requestDto->moveTo !== null && trim($requestDto->moveTo) !== '') {
            $driveMountedNode = $this->requireNodeOfArgument($agentDriveStoresService, $cloudDriveAgentDriveStoreService, $callProvenance, $requestDto->moveTo);
        $targetMount = $driveMountedNode->agentDriveMount;
        $targetFolderNode = $driveMountedNode->driveNode;
            if ($targetMount->spaceKey !== $agentDriveMount->spaceKey || !$targetFolderNode->isFolder()) {
                throw new BadRequestException('`moveTo` must be a folder of the same space; to another space copy with copyFiles.');
            }
        }
        $destinationPath = $targetFolderNode !== null ? static::buildWorkspacePathOfNode($agentDriveMount, $driveNodesService->buildPath($targetFolderNode)) : null;
        $ownerConsentReservation = $this->requireWriteAllowed(
            $agentDriveMount,
            $ownerConsentsService,
            $callProvenance,
            'organizeDriveFiles',
            'organize a file in a shared drive space',
            // the node's path also when the call names it by reference: the owner sees which file
            static::buildWorkspacePathOfNode($agentDriveMount, $driveNodesService->buildPath($driveNode)),
            static::buildOrganizeConsentConsequenceLine($agentDriveMount, $destinationPath, $newName),
            static::buildNodeTargetKey('organizeDriveFiles', $driveNode, $requestDto->path, static::findOrganizeChangeKind($requestDto))
        );
        $previousPath = $driveNodesService->buildPath($driveNode);
        if ($targetFolderNode !== null || $newName !== null) {
            $driveNode = $driveNodesService->moveNode($driveNode, $targetFolderNode, $newName);
        }
        if ($requestDto->tags !== null || $requestDto->description !== null) {
            $driveNode = $driveNodesService->updateMetadata($driveNode, $requestDto->tags !== null ? array_map('strval', $requestDto->tags) : null, $requestDto->description);
        }
        if ($ownerConsentReservation !== null) {
            $ownerConsentsService->markConsentUsed($callProvenance, $ownerConsentReservation);
        }
        $pathNow = $driveNodesService->buildPath($driveNode);
        if ($pathNow !== $previousPath) {
            $this->recordNodeChange($callProvenance, $agentDriveMount, $driveNode, CloudDriveAgentFileChangesService::CHANGE_RENAMED, $pathNow, $previousPath);
        }
        if (static::isOutcomeReportingAvailable()) {
            $callProvenance->reportOutcome(static::buildNodesOutcome(static::findOrganizeActionKey($requestDto, $newName), DriveChangedNodes::of(DriveChangedNode::of($agentDriveMount, $driveNode, $pathNow))));
        }
        return DriveMcpResponseDto::withLines(
            ['- ' . $cloudDriveAgentDriveStoreService->buildAgentDriveFile($agentDriveMount, $driveNode)->buildLlmLine()],
            'Organized ' . $agentDriveMount->getPathPrefix() . $previousPath . '.'
        );
    }

    /**
     * Moves files or folders of a mounted space to its trash (restorable for 30 days with restoreDriveFiles; a file of a
     * writable connected drive into the provider's trash, through its connection). A file this conversation made itself
     * (added or downloaded, by the record of its file changes) is the agent's own material: trashed without the
     * owner's consent, also in a space that asks first, and named as such. Everything else only when the owner asked
     * for it; never empties the trash. In the own drive use rm in the shell and commit. Every path is checked first: an
     * unknown path or one in a read-only mount refuses the call before anything is trashed. In an evaluation only files
     * of the own (scratch) drive are trashed; a path in another drive refuses the call before anything is trashed.
     *
     * @example {"paths": ["drivespaces/library/Brand/Entwurf.svg"]}
     */
    #[MCPTool]
    #[MCPToolEffect(MCPToolEffect::DELETE)]
    #[MCPToolRequiresOwnerConfirmation]
    #[MCPToolSummary('Moves files or folders of a mounted drive space to its trash (restorable); files this conversation made itself freely, everything else only on the owner\'s request.')]
    public function trashDriveFiles(
        DriveFilesTrashRequestDto $requestDto,
        AgentDriveStoresService $agentDriveStoresService,
        DriveNodesService $driveNodesService,
        OwnerConsentsService $ownerConsentsService,
        CloudDriveAgentDriveStoreService $cloudDriveAgentDriveStoreService,
        AgentToolCallProvenance $callProvenance
    ): DriveMcpResponseDto {
        $paths = array_values(array_filter(array_map('trim', array_map('strval', $requestDto->paths)), 'strlen'));
        if ($paths === [] || count($paths) > self::MAX_TRASH_PATHS) {
            throw new BadRequestException(sprintf('trashDriveFiles needs 1 to %d `paths`.', self::MAX_TRASH_PATHS));
        }
        // every path is resolved, and checked against an evaluation's scratch drive and a read-only mount, before the first
        // one is trashed: an unknown path, one in another drive of an evaluation or one in a read-only mount leaves the
        // whole call undone instead of half of it. The owner's consent is asked per path in the trash pass below (a
        // reservation is taken only for the write that follows it)
        $scratchDriveSpace = static::isEvalHarnessCall($callProvenance) ? null : $cloudDriveAgentDriveStoreService->findScratchDriveSpaceOfCall($callProvenance);
        $externalStoresByIndex = [];
        $externalPathsByIndex = [];
        $mountedNodesByIndex = [];
        foreach ($paths as $pathIndex => $path) {
            $externalPath = $this->findExternalPathOfArgument($agentDriveStoresService, $callProvenance, $path);
            if ($externalPath !== null) {
                if ($scratchDriveSpace !== null) {
                    throw new ForbiddenException(static::buildEvalTrashRefusal($path, $externalPath->agentDriveMount));
                }
                $externalStoresByIndex[$pathIndex] = $this->requireWritableExternalPath($externalPath, $path, $callProvenance);
                $externalPathsByIndex[$pathIndex] = $externalPath;
                continue;
            }
            $driveMountedNode = $this->requireNodeOfArgument($agentDriveStoresService, $cloudDriveAgentDriveStoreService, $callProvenance, $path);
            if (!static::isTrashAllowedInEvalRun($scratchDriveSpace, $driveMountedNode->agentDriveMount)) {
                throw new ForbiddenException(static::buildEvalTrashRefusal($path, $driveMountedNode->agentDriveMount));
            }
            // a read-only mount refuses own material and files of others alike
            if ($driveMountedNode->agentDriveMount->getEffectiveWriteMode() === AgentDriveMount::MODE_READ_ONLY) {
                throw new ForbiddenException($this->buildReadOnlyRefusal($driveMountedNode->agentDriveMount, $callProvenance));
            }
            $mountedNodesByIndex[$pathIndex] = $driveMountedNode;
        }
        $resultLines = [];
        $trashedNodes = DriveChangedNodes::of();
        $trashedExternalPaths = [];
        foreach ($paths as $pathIndex => $path) {
            if (isset($externalPathsByIndex[$pathIndex])) {
                // a connected drive: into the provider's trash through its connection (the place's level decides)
                $resultLines[] = $externalStoresByIndex[$pathIndex]->trashItemInMount($callProvenance, $externalPathsByIndex[$pathIndex], 'trashDriveFiles');
                $trashedExternalPaths[] = $path;
                continue;
            }
            $agentDriveMount = $mountedNodesByIndex[$pathIndex]->agentDriveMount;
            $driveNode = $mountedNodesByIndex[$pathIndex]->driveNode;
            $isOwnMaterial = $this->isOwnMaterialOfConversation($callProvenance, $driveNode);
            // the conversation's own material asks nobody; anything else passes the mount's write gate
            $ownerConsentReservation = $isOwnMaterial ? null : $this->requireWriteAllowed(
                $agentDriveMount,
                $ownerConsentsService,
                $callProvenance,
                'trashDriveFiles',
                'trash a file of a shared drive space',
                static::buildWorkspacePathOfNode($agentDriveMount, $driveNodesService->buildPath($driveNode)),
                targetKey: static::buildNodeTargetKey('trashDriveFiles', $driveNode, $path)
            );
            $pathBeforeTrash = $driveNodesService->buildPath($driveNode);
            $driveNodesService->trashNode($driveNode);
            if ($ownerConsentReservation !== null) {
                $ownerConsentsService->markConsentUsed($callProvenance, $ownerConsentReservation);
            }
            $this->recordNodeChange($callProvenance, $agentDriveMount, $driveNode, CloudDriveAgentFileChangesService::CHANGE_DELETED, $pathBeforeTrash);
            $trashedNode = DriveChangedNode::of($agentDriveMount, $driveNode, $pathBeforeTrash);
            $trashedNodes->add($trashedNode);
            $resultLines[] = '- trashed ' . $path . ($isOwnMaterial ? ' (made in this conversation)' : '') . ' · restore with ' . $driveNode->buildReference();
        }
        // nothing is stored by a trash: no file references, the files stay restorable by their reference
        if (static::isOutcomeReportingAvailable()) {
            $callProvenance->reportOutcome(static::buildNodesOutcome('files.trashed', $trashedNodes, $trashedExternalPaths, false));
        }
        return DriveMcpResponseDto::withLines($resultLines);
    }

    /**
     * Restores trashed files or folders by reference to their folder (under a new name when the old one is taken). A
     * read-only mount refuses; a space people outside the staff see asks the owner first (the restored file is visible
     * to them again).
     *
     * @example {"references": ["drive/812"]}
     */
    #[MCPTool]
    #[MCPToolEffect(MCPToolEffect::WRITE)]
    #[MCPToolRequiresOwnerConfirmation]
    #[MCPToolSummary('Restores trashed drive files or folders by reference.')]
    public function restoreDriveFiles(
        DriveFilesRestoreRequestDto $requestDto,
        AgentDriveStoresService $agentDriveStoresService,
        DriveNodesService $driveNodesService,
        DriveSpacesService $driveSpacesService,
        AgentToolCallProvenance $callProvenance,
        ?OwnerConsentsService $ownerConsentsService = null
    ): DriveMcpResponseDto {
        // last and optional, so a caller of the method before 0.15.5 keeps working; never left without a consent check
        $ownerConsentsService ??= DDDService::instance()->getService(OwnerConsentsService::class);
        $agentDriveMounts = $agentDriveStoresService->findMountsOfCall($callProvenance);
        $resultLines = [];
        $restoredNodes = DriveChangedNodes::of();
        foreach ($requestDto->references as $reference) {
            if (preg_match('#^drive/(\d+)$#', trim((string)$reference), $referenceMatches) !== 1) {
                throw new BadRequestException(sprintf('"%s" is no reference drive/<id>.', $reference));
            }
            $driveNode = $driveNodesService->findNodeDetails((int)$referenceMatches[1])?->driveNode;
            $agentDriveMount = $driveNode instanceof DriveNode ? $this->findMountOfSpace($agentDriveMounts, (int)$driveNode->driveSpaceId) : null;
            if (!$driveNode instanceof DriveNode || $agentDriveMount === null) {
                throw new NotFoundException(sprintf('%s is not in a mounted drive.', $reference));
            }
            // the same gate as trash, organize and new folders: READ_ONLY refuses, a consent mount asks the owner
            $restoreTargetPath = static::buildRestoreTargetPath($driveNode, $reference);
            $ownerConsentReservation = $this->requireWriteAllowed(
                $agentDriveMount,
                $ownerConsentsService,
                $callProvenance,
                'restoreDriveFiles',
                'restore a trashed file of a shared drive space',
                $restoreTargetPath,
                targetKey: static::buildNodeTargetKey('restoreDriveFiles', $driveNode, $restoreTargetPath)
            );
            $driveNode = $driveNodesService->restoreNode($driveNode);
            if ($ownerConsentReservation !== null) {
                $ownerConsentsService->markConsentUsed($callProvenance, $ownerConsentReservation);
            }
            $restoredPath = $driveNodesService->buildPath($driveNode);
            $this->recordNodeChange($callProvenance, $agentDriveMount, $driveNode, CloudDriveAgentFileChangesService::CHANGE_ADDED, $restoredPath);
            $restoredNode = DriveChangedNode::of($agentDriveMount, $driveNode, $restoredPath);
            $restoredNodes->add($restoredNode);
            $resultLines[] = '- restored ' . $agentDriveMount->getPathPrefix() . $restoredPath;
        }
        if (static::isOutcomeReportingAvailable()) {
            $callProvenance->reportOutcome(static::buildNodesOutcome('files.restored', $restoredNodes));
        }
        return DriveMcpResponseDto::withLines($resultLines);
    }

    /**
     * The target of a restore's consent step: the trashed node's name with its reference (`Plan.md (drive/812)`); the
     * same for the held try and the owner's click, so the stored step's lines match.
     */
    public static function buildRestoreTargetPath(DriveNode $driveNode, string $reference): string
    {
        $nodeName = trim((string)($driveNode->name ?? ''));
        return $nodeName !== '' ? $nodeName . ' (' . trim($reference) . ')' : trim($reference);
    }

    /**
     * Shows the owner a link that opens a place in the drive screen: a folder, a space or a search. Use it whenever the
     * owner asks for a link to a place (single files as cards are `showFiles`); never write a URL.
     *
     * @example {"path": "reports"}
     * @example {"path": "drivespaces/library", "query": "Logo", "title": "Logos in the library"}
     */
    #[MCPTool]
    #[MCPToolEffect(MCPToolEffect::READ)]
    #[MCPToolSummary('Shows a link to a place in the drive (a folder, a space, a search); single files as cards are showFiles.')]
    public function showDriveLocation(
        DriveLocationShowRequestDto $requestDto,
        AgentDriveStoresService $agentDriveStoresService,
        DriveNodesService $driveNodesService,
        AIConversationMessagesService $aIConversationMessagesService,
        CloudDriveAgentDriveStoreService $cloudDriveAgentDriveStoreService,
        AgentToolCallProvenance $callProvenance
    ): DriveMcpResponseDto {
        $driveMountedNode = $this->requireNodeOfArgument($agentDriveStoresService, $cloudDriveAgentDriveStoreService, $callProvenance, (string)($requestDto->path ?? ''));
        $agentDriveMount = $driveMountedNode->agentDriveMount;
        $driveNode = $driveMountedNode->driveNode;
        if (!$driveNode->isFolder()) {
            throw new BadRequestException('showDriveLocation opens a folder; a file is shown with showFiles.');
        }
        $driveLocationWidget = new DriveLocationConversationWidget();
        $driveLocationWidget->driveSpaceId = (int)$driveNode->driveSpaceId;
        $driveLocationWidget->driveNodeId = $driveNode->isRoot() ? null : (int)$driveNode->id;
        $driveLocationWidget->path = $driveNodesService->buildPath($driveNode);
        // the link opens the folder; a search keeps the host's own route with `query`
        $driveLocationWidget->adminLink = static::buildAdminLinkOfNode($driveNode, $driveLocationWidget->path);
        $driveLocationWidget->query = $requestDto->query !== null && trim($requestDto->query) !== '' ? mb_substr(trim($requestDto->query), 0, 200) : null;
        $driveLocationWidget->title = $requestDto->title !== null && trim($requestDto->title) !== '' ? mb_substr(trim($requestDto->title), 0, 160) : null;
        $driveLocationWidget->widgetSelfHydrationKey = $callProvenance->agentSpace?->getWidgetSelfHydrationKey();
        $conversationWidgetDelivery = $aIConversationMessagesService->appendWidget($callProvenance, $driveLocationWidget);
        $dictationNote = $driveLocationWidget->buildDictationNote($conversationWidgetDelivery, 'Say where the files are in one short sentence.');
        return DriveMcpResponseDto::withLines([], $dictationNote ?? 'The link is shown. Write one short line about it; do not write a URL.');
    }

    /**
     * Opens a drive folder for the owner in the canvas beside the chat: a small file manager in which they walk into
     * folders, preview and download files and — by their own rights on the space — upload, rename, move and trash. Use
     * it when the owner should look through a folder, pick from it or tidy it; a few named files are `showFiles`.
     * A folder of a connected drive (`drivespaces/<name>/…`, `external/<id>`) opens the same way.
     *
     * @example {"path": "reports"}
     * @example {"path": "drivespaces/library/Brand", "title": "Logos and templates"}
     */
    #[MCPTool]
    #[MCPToolEffect(MCPToolEffect::READ)]
    #[MCPToolSummary('Opens a drive folder for the owner in the canvas beside the chat (browse, preview, download; upload, rename, move, trash by their rights).')]
    public function showDriveFolder(
        DriveFolderShowRequestDto $requestDto,
        AgentDriveStoresService $agentDriveStoresService,
        DriveNodesService $driveNodesService,
        AIConversationMessagesService $aIConversationMessagesService,
        CloudDriveAgentDriveStoreService $cloudDriveAgentDriveStoreService,
        AgentToolCallProvenance $callProvenance
    ): DriveMcpResponseDto {
        // the call is passed for ddd-agents' named mounts (an older ddd-agents ignores the argument)
        $agentDrivePath = $agentDriveStoresService->resolveDrivePath($agentDriveStoresService->findMountsOfCall($callProvenance), (string)($requestDto->path ?? ''), $callProvenance);
        if (ExternalDriveAgentStoreService::isExternalMount($agentDrivePath->agentDriveMount)) {
            // a folder of a connected drive (`drivespaces/<name>/…`, `external/<id>`): read under the call's reach
            /** @var ExternalDriveAgentStoreService $externalDriveAgentStoreService */
            $externalDriveAgentStoreService = DDDService::instance()->getService(ExternalDriveAgentStoreService::class);
            $driveFolderWidget = $externalDriveAgentStoreService->buildFolderWidgetOfPath($callProvenance, $agentDrivePath);
        } else {
            $driveFolderWidget = $this->buildFolderWidgetOfNode($agentDriveStoresService, $driveNodesService, $cloudDriveAgentDriveStoreService, $callProvenance, (string)($requestDto->path ?? ''));
        }
        $driveFolderWidget->title = $requestDto->title !== null && trim($requestDto->title) !== '' ? mb_substr(trim($requestDto->title), 0, 160) : null;
        $driveFolderWidget->widgetSelfHydrationKey = $callProvenance->agentSpace?->getWidgetSelfHydrationKey();
        $conversationWidgetDelivery = $aIConversationMessagesService->appendWidget($callProvenance, $driveFolderWidget);
        $dictationNote = $driveFolderWidget->buildDictationNote($conversationWidgetDelivery, 'Say in one short sentence which folder is open.');
        return DriveMcpResponseDto::withLines([], $dictationNote ?? 'The folder is open beside the chat. Write one short line about it; do not list its files and do not write a URL.');
    }

    /**
     * The `DriveFolder` block of a folder of our drive: the node under the call's rights, its space's display name, the
     * admin link and the card's facts from the first listing page (at most
     * {@see DriveFolderConversationWidget::MAX_LISTED_ENTRIES} entries and one more to know there are more)
     *
     * @throws BadRequestException|NotFoundException
     */
    protected function buildFolderWidgetOfNode(
        AgentDriveStoresService $agentDriveStoresService,
        DriveNodesService $driveNodesService,
        CloudDriveAgentDriveStoreService $cloudDriveAgentDriveStoreService,
        AgentToolCallProvenance $callProvenance,
        string $argument
    ): DriveFolderConversationWidget {
        $driveMountedNode = $this->requireNodeOfArgument($agentDriveStoresService, $cloudDriveAgentDriveStoreService, $callProvenance, $argument);
        $driveNode = $driveMountedNode->driveNode;
        if (!$driveNode->isFolder()) {
            throw new BadRequestException('showDriveFolder opens a folder; a file is shown with showFiles.');
        }
        /** @var DriveSpacesService $driveSpacesService */
        $driveSpacesService = DDDService::instance()->getService(DriveSpacesService::class);
        $driveSpace = $driveSpacesService->requireSpaceWithRight((int)$driveNode->driveSpaceId, DriveScopeGrant::RIGHT_READ);
        $driveFolderWidget = new DriveFolderConversationWidget();
        $driveFolderWidget->driveSpaceId = (int)$driveNode->driveSpaceId;
        $driveFolderWidget->driveNodeId = (int)$driveNode->id;
        $driveFolderWidget->reference = $driveNode->buildReference();
        $driveFolderWidget->name = $driveNode->isRoot() ? null : mb_substr((string)$driveNode->name, 0, 160);
        $driveFolderWidget->path = $driveNodesService->buildPath($driveNode);
        // the name the pickers show for the space (the host's label of what it belongs to), not its stored title
        $driveFolderWidget->spaceTitle = mb_substr($driveSpacesService->buildSpaceDisplayName($driveSpace), 0, 160);
        $driveFolderWidget->adminLink = static::buildAdminLinkOfNode($driveNode, $driveFolderWidget->path);
        try {
            $driveFolderWidget->applyFolderContentsOfDriveNodes($driveNodesService->findChildren($driveNode, null, DriveFolderConversationWidget::MAX_LISTED_ENTRIES + 1));
        } catch (NotFoundException|BadRequestException|ForbiddenException $listingRefusal) {
            // the card still opens the folder; its facts are left out
            DDDService::instance()->getLogger()->info('[CloudDrive] the facts of a folder card were not read', ['reason' => $listingRefusal->getMessage()]);
        }
        return $driveFolderWidget;
    }

    /**
     * The facts of one mounted space: title, who sees it, the audience's write lock, quota and use (current
     * versions, older versions, trash), largest file, counts and the top-level folders. For a space's file area.
     *
     * @example {"space": "own"}
     * @example {"space": "space-12"}
     */
    #[MCPTool]
    #[MCPToolEffect(MCPToolEffect::READ)]
    #[MCPToolParallelSafe('reads of the drive service')]
    #[MCPToolSummary('The facts of one mounted drive space: write lock, quota, use, counts, top-level folders.')]
    public function getDriveSpace(
        DriveSpaceGetRequestDto $requestDto,
        AgentDriveStoresService $agentDriveStoresService,
        DriveSpacesService $driveSpacesService,
        DriveNodesService $driveNodesService,
        AgentToolCallProvenance $callProvenance
    ): DriveMcpResponseDto {
        $agentDriveMount = $this->requireMountOfSpaceArgument($agentDriveStoresService, $callProvenance, $requestDto->space);
        $driveSpace = $driveSpacesService->requireSpaceWithRight((int)$agentDriveMount->spaceKey, DriveScopeGrant::RIGHT_READ);
        // B2: the space with its counters; the split of the use (older versions, trash, pending) is the service's usage
        $driveSpaceQuota = $driveSpacesService->buildSpaceQuota($driveSpace);
        $megabyte = 1024 * 1024;
        $spaceLines = [
            sprintf('- %s · %s · %s', $agentDriveMount->getPathPrefix() ?: 'own drive', $driveSpacesService->buildSpaceDisplayName($driveSpace), $driveSpace->isShared() ? 'shared with ' . ($agentDriveMount->audienceDescription ?? 'people outside the staff') : 'staff only'),
            $driveSpace->isShared() ? ('- audience writes: ' . ($driveSpace->isAudienceWriteLocked ? 'locked (they only read)' : 'allowed')) : '- audience writes: no audience',
            sprintf('- used %d MB of %d MB (current %d MB, older versions %d MB, trash %d MB, pending %d MB) · largest file %d MB',
                intdiv($driveSpaceQuota->usedBytes, $megabyte), intdiv($driveSpaceQuota->effectiveQuotaBytes, $megabyte),
                intdiv($driveSpaceQuota->currentVersionBytes, $megabyte), intdiv($driveSpaceQuota->olderVersionBytes, $megabyte),
                intdiv($driveSpaceQuota->trashedBytes, $megabyte), intdiv($driveSpaceQuota->pendingBytes, $megabyte),
                intdiv($driveSpaceQuota->maxFileSizeBytes, $megabyte)),
            sprintf('- %d files, %d folders · trash kept %d days', $driveSpaceQuota->fileCount, $driveSpaceQuota->folderCount, $driveSpaceQuota->trashRetentionDays),
        ];
        $rootNode = $driveNodesService->findRootNode($driveSpace);
        if ($rootNode !== null) {
            foreach ($driveNodesService->findChildren($rootNode, null, 50, false)->getElements() as $childNode) {
                if ($childNode->isFolder()) {
                    $spaceLines[] = '  folder ' . $agentDriveMount->getPathPrefix() . $childNode->name . '/ · ' . $childNode->buildReference();
                }
            }
        }
        return DriveMcpResponseDto::withLines($spaceLines);
    }

    /**
     * Who did what with one file or folder, newest first: writes, moves, renames, trash and restore, scan results
     * and (eventGroup `accesses`) views and downloads, with the person and for whom they acted.
     *
     * @example {"path": "drive/812"}
     * @example {"path": "drivespaces/library/Brand/Logo.svg", "eventGroup": "changes", "limit": 10}
     */
    #[MCPTool]
    #[MCPToolEffect(MCPToolEffect::READ)]
    #[MCPToolParallelSafe('reads of the drive service')]
    #[MCPToolSummary('The history of one drive file or folder: who changed, moved, trashed or opened it, newest first.')]
    public function listDriveFileEvents(
        DriveFileEventsListRequestDto $requestDto,
        AgentDriveStoresService $agentDriveStoresService,
        AgentDriveServiceCallsService $agentDriveServiceCallsService,
        CloudDriveAgentDriveStoreService $cloudDriveAgentDriveStoreService,
        AgentToolCallProvenance $callProvenance
    ): DriveMcpResponseDto {
        $driveMountedNode = $this->requireNodeOfArgument($agentDriveStoresService, $cloudDriveAgentDriveStoreService, $callProvenance, $requestDto->path);
        $eventGroup = $requestDto->eventGroup !== null && trim($requestDto->eventGroup) !== '' ? strtolower(trim($requestDto->eventGroup)) : null;
        $limit = max(1, min(self::MAX_EVENTS_LIMIT, $requestDto->limit ?? self::DEFAULT_EVENTS_LIMIT));
        $eventLines = [];
        // C14: the node's history, newest first; names the service leaves empty are the principal keys
        foreach ($agentDriveServiceCallsService->findNodeHistory((int)$driveMountedNode->driveNode->id, $limit, $eventGroup) as $historyItem) {
            $occurredAt = isset($historyItem->occurredAt) && is_string($historyItem->occurredAt) ? strtotime($historyItem->occurredAt) : false;
            $actorName = static::findTextField($historyItem, 'actorName') ?? static::findTextField($historyItem, 'actorPrincipalKey');
            $onBehalfOfName = static::findTextField($historyItem, 'onBehalfOfName') ?? static::findTextField($historyItem, 'onBehalfOfPrincipalKey');
            $path = static::findTextField($historyItem, 'path');
            $previousPath = static::findTextField($historyItem, 'previousPath');
            $detail = static::findTextField($historyItem, 'detail');
            $eventLines[] = sprintf(
                '- %s · %s%s%s%s%s',
                $occurredAt !== false ? date('Y-m-d H:i', $occurredAt) : '',
                strtolower((string)($historyItem->eventType ?? '')),
                $actorName !== null ? ' · by ' . $actorName : ' · by the system',
                $onBehalfOfName !== null ? ' for ' . $onBehalfOfName : '',
                $previousPath !== null && $previousPath !== $path ? ' · from ' . $previousPath : '',
                $detail !== null ? ' · ' . $detail : ''
            );
        }
        return DriveMcpResponseDto::withLines($eventLines === [] ? ['no events'] : $eventLines);
    }

    /**
     * Creates a folder in a mounted space (also in a writable connected drive, through its connection). A read-only mount refuses; a space people outside the staff see asks the
     * owner first. In the own drive use mkdir in the shell and commit.
     *
     * @example {"parentPath": "drivespaces/space-12/Rechnungen", "name": "2026"}
     */
    #[MCPTool]
    #[MCPToolEffect(MCPToolEffect::WRITE)]
    #[MCPToolRequiresOwnerConfirmation]
    #[MCPToolSummary('Creates a folder in a mounted drive space.')]
    public function createDriveFolder(
        DriveFolderCreateRequestDto $requestDto,
        AgentDriveStoresService $agentDriveStoresService,
        DriveNodesService $driveNodesService,
        DriveSpacesService $driveSpacesService,
        OwnerConsentsService $ownerConsentsService,
        CloudDriveAgentDriveStoreService $cloudDriveAgentDriveStoreService,
        AgentToolCallProvenance $callProvenance
    ): DriveMcpResponseDto {
        $folderName = trim($requestDto->name);
        if ($folderName === '' || str_contains($folderName, '/')) {
            throw new BadRequestException('`name` is one folder name without a slash.');
        }
        // before the write gate: a spoofed name never reaches the owner's consent card
        static::requireValidNewNodeName('name', $folderName);
        $externalPath = $this->findExternalPathOfArgument($agentDriveStoresService, $callProvenance, $requestDto->parentPath);
        if ($externalPath !== null) {
            // a connected drive: the folder is made through its connection (the place's level decides)
            $driveMcpResponseDto = DriveMcpResponseDto::withLines(
                [$this->requireWritableExternalPath($externalPath, $requestDto->parentPath, $callProvenance)->createFolderInMount($callProvenance, $externalPath, $folderName, 'createDriveFolder')],
                'Created the folder.'
            );
            if (static::isOutcomeReportingAvailable()) {
                $callProvenance->reportOutcome(static::buildExternalItemOutcome('files.folderCreated', rtrim($requestDto->parentPath, '/') . '/' . $folderName, ToolCallOutcomeTarget::KIND_FOLDER));
            }
            return $driveMcpResponseDto;
        }
        $driveMountedNode = $this->requireNodeOfArgument($agentDriveStoresService, $cloudDriveAgentDriveStoreService, $callProvenance, $requestDto->parentPath);
        $agentDriveMount = $driveMountedNode->agentDriveMount;
        $parentNode = $driveMountedNode->driveNode;
        if ($agentDriveMount->isOwnDrive) {
            throw new BadRequestException('In the own drive create folders with mkdir in the shell and commit.');
        }
        if (!$parentNode->isFolder()) {
            throw new BadRequestException('`parentPath` must be a folder.');
        }
        $ownerConsentReservation = $this->requireWriteAllowed($agentDriveMount, $ownerConsentsService, $callProvenance, 'createDriveFolder', 'create a folder in a shared drive space', $requestDto->parentPath . '/' . $folderName);
        $driveSpace = $driveSpacesService->requireSpaceWithRight((int)$agentDriveMount->spaceKey, DriveScopeGrant::RIGHT_WRITE);
        if ($cloudDriveAgentDriveStoreService->findTargetChild($driveSpace, $parentNode, $folderName) !== null) {
            throw new BadRequestException(sprintf('"%s" exists already in that folder: nothing was created.', $folderName));
        }
        $folderNode = $driveNodesService->createFolder($driveSpace, $parentNode, $folderName);
        if ($ownerConsentReservation !== null) {
            $ownerConsentsService->markConsentUsed($callProvenance, $ownerConsentReservation);
        }
        $this->recordNodeChange($callProvenance, $agentDriveMount, $folderNode, CloudDriveAgentFileChangesService::CHANGE_DIRECTORY_CREATED);
        if (static::isOutcomeReportingAvailable()) {
            $callProvenance->reportOutcome(static::buildNodesOutcome('files.folderCreated', DriveChangedNodes::of(DriveChangedNode::of($agentDriveMount, $folderNode, $driveNodesService->buildPath($folderNode))), [], false));
        }
        return DriveMcpResponseDto::withLines(
            ['- ' . $cloudDriveAgentDriveStoreService->buildAgentDriveFile($agentDriveMount, $folderNode)->buildLlmLine()],
            'Created the folder.'
        );
    }

    /**
     * Runs the malware scan of one version of a file again whose scan failed (`scan failed` in getDriveFile): a clean
     * result releases it, a finding blocks it. Name the file (`path` or `drive/<id>`) and the version NUMBER as
     * getDriveFile lists it (`v3` → 3); without a number the file's newest version.
     *
     * Asks no owner consent on purpose: it changes neither content, name, place nor audience. The version was written
     * by someone with the write right (through a write tool's own gate where the agent wrote it); a clean result only
     * ends the wait for its scan, a finding blocks it. The version is looked up only among the versions of the named
     * file (under the caller's read right); the service checks the write right of the call. The call's mounts come
     * from the running tool call ({@see findRunningToolCallProvenance()}); outside a tool call the tool refuses.
     *
     * @example {"path": "drivespaces/team/Reports/plan.pdf", "versionNumber": 3}
     * @example {"path": "drive/812"}
     */
    #[MCPTool]
    #[MCPToolEffect(MCPToolEffect::WRITE)]
    #[MCPToolSummary('Runs the malware scan of a drive file version whose scan failed again.')]
    public function rescanDriveFileVersion(
        DriveFileVersionRescanRequestDto $requestDto,
        AgentDriveServiceCallsService $agentDriveServiceCallsService
    ): DriveMcpResponseDto {
        if (trim($requestDto->path) === '') {
            throw new BadRequestException('Name the file in `path` (a workspace path or `drive/<id>`) and the version number as getDriveFile lists it (`versionNumber`, v3 → 3).');
        }
        // fail closed: without the running tool call there are no mounts to resolve the file in
        $callProvenance = $this->findRunningToolCallProvenance();
        if ($callProvenance === null) {
            throw new BadRequestException('rescanDriveFileVersion runs only as a tool call of an agent conversation.');
        }
        /** @var AgentDriveStoresService $agentDriveStoresService */
        $agentDriveStoresService = DDDService::instance()->getService(AgentDriveStoresService::class);
        /** @var DriveVersionsService $driveVersionsService */
        $driveVersionsService = DDDService::instance()->getService(DriveVersionsService::class);
        /** @var CloudDriveAgentDriveStoreService $cloudDriveAgentDriveStoreService */
        $cloudDriveAgentDriveStoreService = DDDService::instance()->getService(CloudDriveAgentDriveStoreService::class);
        $driveMountedNode = $this->requireNodeOfArgument($agentDriveStoresService, $cloudDriveAgentDriveStoreService, $callProvenance, $requestDto->path);
        $driveNode = $driveMountedNode->driveNode;
        if (!$driveNode->isFile()) {
            throw new BadRequestException('`path` names a folder; name a file.');
        }
        $fileLabel = static::buildFileLabel($driveNode);
        // D1: only the versions of this file, under the caller's read right
        $driveFileVersionListItem = $this->findVersionOfFile($driveVersionsService->findVersionListItems($driveNode), $driveNode, $requestDto, $fileLabel);
        $versionLabel = $fileLabel . ' v' . $driveFileVersionListItem->versionNumber;
        if ($driveFileVersionListItem->scanStatus !== DriveBlob::SCAN_STATUS_FAILED) {
            return DriveMcpResponseDto::withLines([], sprintf('No change: %s is %s; only a failed scan runs again.', $versionLabel, $this->buildVersionStateText($driveFileVersionListItem, null)));
        }
        $blobState = $agentDriveServiceCallsService->rescanVersion($driveFileVersionListItem->id);
        if ($blobState === DriveBlob::STATE_PENDING) {
            // a multi-tenant drive service scans in its queue: the result comes later, not in this answer
            return DriveMcpResponseDto::withLines([], sprintf('The scan of %s runs again: the drive queued it and releases or blocks the version when it ran; look again later (getDriveFile).', $versionLabel));
        }
        return DriveMcpResponseDto::withLines([], sprintf('Scanned %s again: %s.', $versionLabel, strtolower($blobState)));
    }

    /**
     * The agent tool call running now (its mounts and rights), entered by ddd-agents' tool executor before the tool body;
     * null outside a tool call. A subclass may supply it otherwise.
     */
    protected function findRunningToolCallProvenance(): ?AgentToolCallProvenance
    {
        /** @var AgentToolCallScopeService $agentToolCallScopeService */
        $agentToolCallScopeService = DDDService::instance()->getService(AgentToolCallScopeService::class);
        return $agentToolCallScopeService->findRunningToolCallProvenance();
    }

    /**
     * The version of `$driveNode` the request names, found ONLY among the file's own versions: by `versionNumber`, by
     * an earlier `versionId` when it is one of them, else the newest. Any other number or id is refused without a
     * word about the version it may name elsewhere.
     *
     * @throws BadRequestException
     */
    protected function findVersionOfFile(DriveFileVersionListItems $driveFileVersionListItems, DriveNode $driveNode, DriveFileVersionRescanRequestDto $requestDto, string $fileLabel): DriveFileVersionListItem
    {
        $newestVersionListItem = null;
        $versionNumbers = [];
        foreach ($driveFileVersionListItems->getElements() as $driveFileVersionListItem) {
            if ($driveFileVersionListItem->driveNodeId !== 0 && $driveFileVersionListItem->driveNodeId !== (int)$driveNode->id) {
                continue;
            }
            $versionNumbers[] = $driveFileVersionListItem->versionNumber;
            if ($requestDto->versionNumber !== null && $driveFileVersionListItem->versionNumber === $requestDto->versionNumber) {
                return $driveFileVersionListItem;
            }
            if ($requestDto->versionNumber === null && $requestDto->versionId !== null && $driveFileVersionListItem->id === $requestDto->versionId) {
                return $driveFileVersionListItem;
            }
            if ($newestVersionListItem === null || $driveFileVersionListItem->versionNumber > $newestVersionListItem->versionNumber) {
                $newestVersionListItem = $driveFileVersionListItem;
            }
        }
        sort($versionNumbers);
        $knownVersions = $versionNumbers === [] ? 'none' : 'v' . implode(', v', $versionNumbers);
        if ($requestDto->versionNumber !== null) {
            throw new BadRequestException(sprintf('%s has no version number %d (its versions: %s).', $fileLabel, $requestDto->versionNumber, $knownVersions));
        }
        if ($requestDto->versionId !== null) {
            throw new BadRequestException(sprintf('That versionId is no version of %s. Give `versionNumber` as getDriveFile lists it (its versions: %s).', $fileLabel, $knownVersions));
        }
        if ($newestVersionListItem === null) {
            throw new BadRequestException(sprintf('%s has no version to scan.', $fileLabel));
        }
        return $newestVersionListItem;
    }

    /** The file as an answer names it: its name (escaped, written by people) and its reference */
    protected static function buildFileLabel(DriveNode $driveNode): string
    {
        return sprintf('"%s" (%s)', DriveNode::escapeUnsafeNameCharacters((string)$driveNode->name), $driveNode->buildReference());
    }

    /**
     * A version's state in ONE wording for getDriveFile's version lines and the rescan answer: `current`, `older`, and
     * for a version that is not released the file's own state text when it is the newest (`$newestVersionStateText`,
     * the head line's: `pending scan, still being checked`, `blocked by the scan, will not be available`, the scan-limit
     * sentence), else the scan's outcome in the same words; a failed scan says rescanDriveFileVersion runs it again.
     */
    protected function buildVersionStateText(DriveFileVersionListItem $driveFileVersionListItem, ?string $newestVersionStateText): string
    {
        if ($driveFileVersionListItem->isCurrent) {
            return 'current';
        }
        if ($driveFileVersionListItem->scanStatus === DriveBlob::SCAN_STATUS_FAILED) {
            return 'scan failed: rescanDriveFileVersion runs it again';
        }
        if ($driveFileVersionListItem->isLatest && $newestVersionStateText !== null) {
            return $newestVersionStateText;
        }
        return match ($driveFileVersionListItem->scanStatus) {
            DriveBlob::SCAN_STATUS_UPLOADING, DriveBlob::SCAN_STATUS_PENDING => AgentDriveFile::PENDING_SCAN_STATE_TEXT,
            DriveBlob::SCAN_STATUS_INFECTED => sprintf(AgentDriveFile::REFUSED_BY_SCAN_STATE_TEXT, AgentDriveFile::STATE_QUARANTINED),
            DriveBlob::SCAN_STATUS_BLOCKED => sprintf(AgentDriveFile::REFUSED_BY_SCAN_STATE_TEXT, AgentDriveFile::STATE_BLOCKED),
            DriveBlob::SCAN_STATUS_PURGING => 'being removed',
            default => 'older',
        };
    }

    /**
     * Sets what a manager of a mounted space sets: whether the people it is shared with may write
     * (`isAudienceWriteLocked`), its quota and its largest file in megabytes (1 GB = 1024; 0 returns to the default).
     * Only what the owner named. Needs the manage right; asks the owner first.
     *
     * @example {"space": "space-12", "isAudienceWriteLocked": true}
     * @example {"space": "space-12", "quotaMegabytes": 2048, "maxFileSizeMegabytes": 100}
     */
    #[MCPTool]
    #[MCPToolEffect(MCPToolEffect::WRITE)]
    #[MCPToolRequiresOwnerConfirmation]
    #[MCPToolSummary('Sets the audience write lock, the quota or the largest file of a mounted drive space.')]
    public function setDriveSpaceSettings(
        DriveSpaceSettingsSetRequestDto $requestDto,
        AgentDriveStoresService $agentDriveStoresService,
        DriveSpacesService $driveSpacesService,
        OwnerConsentsService $ownerConsentsService,
        AgentToolCallProvenance $callProvenance
    ): DriveMcpResponseDto {
        if ($requestDto->isAudienceWriteLocked === null && $requestDto->quotaMegabytes === null && $requestDto->maxFileSizeMegabytes === null) {
            throw new BadRequestException('Name at least one of `isAudienceWriteLocked`, `quotaMegabytes`, `maxFileSizeMegabytes`.');
        }
        $agentDriveMount = $this->requireMountOfSpaceArgument($agentDriveStoresService, $callProvenance, $requestDto->space);
        $driveSpace = $driveSpacesService->requireSpaceWithRight((int)$agentDriveMount->spaceKey, DriveScopeGrant::RIGHT_MANAGE);
        // no bundle key on purpose: a settings change of the space (who may write, quota) is its own card, never one
        // step among the file writes of a turn (applyWriteConsentBundleKey())
        $ownerConsentReservation = $ownerConsentsService->requireOwnerConsentForStep($callProvenance, OwnerConsentRequest::forAction(
            'setDriveSpaceSettings',
            'change the settings of a drive space',
            DriveNode::escapeUnsafeNameCharacters((string)$agentDriveMount->title),
            $driveSpace->isShared() ? 'people of that space (' . ($agentDriveMount->audienceDescription ?? 'outside the staff') . ') are affected' : 'the staff of that space are affected',
            'setDriveSpaceSettings|' . $agentDriveMount->spaceKey
        ));
        $megabyte = 1024 * 1024;
        $driveSpace = $driveSpacesService->updateSpaceSettings(
            $driveSpace,
            $requestDto->isAudienceWriteLocked,
            $requestDto->quotaMegabytes !== null ? $requestDto->quotaMegabytes * $megabyte : null,
            $requestDto->maxFileSizeMegabytes !== null ? $requestDto->maxFileSizeMegabytes * $megabyte : null
        );
        if ($ownerConsentReservation !== null) {
            $ownerConsentsService->markConsentUsed($callProvenance, $ownerConsentReservation);
        }
        return DriveMcpResponseDto::withLines([sprintf(
            '- %s · audience writes %s · quota %d MB · largest file %d MB',
            $agentDriveMount->title,
            $driveSpace->isAudienceWriteLocked ? 'locked' : 'allowed',
            intdiv($driveSpace->getEffectiveQuotaBytes(), $megabyte),
            intdiv($driveSpace->getEffectiveMaxFileSizeBytes(), $megabyte)
        )], 'Saved.');
    }

    /**
     * The mount a space argument names: `own` or a mount name.
     *
     * @throws BadRequestException
     */
    protected function requireMountOfSpaceArgument(AgentDriveStoresService $agentDriveStoresService, AgentToolCallProvenance $callProvenance, string $spaceArgument): AgentDriveMount
    {
        $spaceArgument = trim($spaceArgument);
        $agentDriveMounts = $spaceArgument !== '' ? $agentDriveStoresService->findMountsOfCall($callProvenance) : null;
        $agentDriveMount = $agentDriveMounts !== null ? $this->findCloudDriveMounts($agentDriveMounts, $spaceArgument)->first() : null;
        if (!$agentDriveMount instanceof AgentDriveMount && $agentDriveMounts !== null && $spaceArgument !== self::OWN_SPACE_FILTER
            && method_exists($agentDriveStoresService, 'findNamedMountOfCall')
        ) {
            // a space the call did not mount, opened by name where the host allows it (ddd-agents with named mounts)
            $namedMount = $agentDriveStoresService->findNamedMountOfCall($agentDriveMounts, $callProvenance, $spaceArgument);
            $agentDriveMount = $namedMount !== null ? $this->findCloudDriveMounts($agentDriveMounts, $namedMount->mountName)->first() : null;
        }
        if (!$agentDriveMount instanceof AgentDriveMount) {
            throw new BadRequestException(sprintf('"%s" is no mounted drive space: use `own` or a mount name driveStatus lists.', $spaceArgument));
        }
        return $agentDriveMount;
    }

    /** @var string The unit of the files a drive tool changed (the conversation view counts stored files by it) */
    public const string OUTCOME_UNIT_FILES = 'files';

    /** @var string The unit of the folders a drive tool changed */
    public const string OUTCOME_UNIT_FOLDERS = 'folders';

    /**
     * The action key of organizeDriveFiles: `files.moved` with a target folder, `files.renamed` with a new name only,
     * `files.described` for tags or a description only
     */
    public static function findOrganizeActionKey(DriveFilesOrganizeRequestDto $requestDto, ?string $newName): string
    {
        if ($requestDto->moveTo !== null && trim($requestDto->moveTo) !== '') {
            return 'files.moved';
        }
        return $newName !== null ? 'files.renamed' : 'files.described';
    }

    /**
     * Whether ddd-agents can take a call's outcome (`ToolCallOutcome`, `AgentToolCallProvenance::reportOutcome()`): an
     * older ddd-agents gets no outcome and the tools work as before.
     */
    public static function isOutcomeReportingAvailable(): bool
    {
        return class_exists(ToolCallOutcome::class) && method_exists(AgentToolCallProvenance::class, 'reportOutcome');
    }

    /**
     * The outcome of a write tool over drive nodes, for the conversation view ("what the agent does in the workspace"):
     * the action, one target when one node changed (FILE or FOLDER with its workspace path and reference), the counts
     * in `files` and `folders` and, where the tool leaves files in place (`$withFileReferences`), the references of the
     * files. The model's answer stays as it is.
     *
     * @param string $actionKey `files.<verb>`
     * @param DriveChangedNodes $changedNodes the nodes with their mount and path in the space
     * @param string[] $externalPaths the paths of a connected drive the call changed (counted, no reference)
     * @param bool $withFileReferences false where nothing stays at the path (trash)
     */
    public static function buildNodesOutcome(string $actionKey, DriveChangedNodes $changedNodes, array $externalPaths = [], bool $withFileReferences = true): ToolCallOutcome
    {
        $target = null;
        if ($changedNodes->count() === 1 && $externalPaths === []) {
            $driveChangedNode = $changedNodes->first();
            $agentDriveMount = $driveChangedNode->agentDriveMount;
            $driveNode = $driveChangedNode->driveNode;
            $nodePath = $driveChangedNode->nodePath;
            $target = ToolCallOutcomeTarget::of(
                $driveNode->isFolder() ? ToolCallOutcomeTarget::KIND_FOLDER : ToolCallOutcomeTarget::KIND_FILE,
                static::buildWorkspacePathOfNode($agentDriveMount, $nodePath),
                isset($driveNode->id) ? $driveNode->buildReference() : null
            );
        } elseif ($changedNodes->count() === 0 && count($externalPaths) === 1) {
            $target = ToolCallOutcomeTarget::of(ToolCallOutcomeTarget::KIND_FILE, $externalPaths[0]);
        }
        $toolCallOutcome = ToolCallOutcome::of($actionKey, $changedNodes->count() === 0 && $externalPaths === [] ? ToolCallOutcome::STATUS_NOTHING : ToolCallOutcome::STATUS_DONE, $target);
        $fileCount = count($externalPaths);
        $folderCount = 0;
        foreach ($changedNodes->getElements() as $driveChangedNode) {
            $agentDriveMount = $driveChangedNode->agentDriveMount;
            $driveNode = $driveChangedNode->driveNode;
            $nodePath = $driveChangedNode->nodePath;
            if ($driveNode->isFolder()) {
                $folderCount++;
                continue;
            }
            $fileCount++;
            if ($withFileReferences) {
                $toolCallOutcome->addFileReference(ToolCallOutcomeFileReference::of(
                    $nodePath,
                    null,
                    $driveNode->sizeBytes !== null ? (int)$driveNode->sizeBytes : null,
                    $driveNode->contentType ?? null,
                    isset($driveNode->id) ? (int)$driveNode->id : null,
                    $agentDriveMount->isOwnDrive || $agentDriveMount->mountName === '' ? null : $agentDriveMount->mountName
                ));
            }
        }
        if ($fileCount > 0) {
            $toolCallOutcome->addCount(static::OUTCOME_UNIT_FILES, $fileCount);
        }
        if ($folderCount > 0) {
            $toolCallOutcome->addCount(static::OUTCOME_UNIT_FOLDERS, $folderCount);
        }
        return $toolCallOutcome;
    }

    /** The outcome of a write in a connected drive: the action with the item's path as target, one item counted */
    public static function buildExternalItemOutcome(string $actionKey, string $path, string $targetKind = ToolCallOutcomeTarget::KIND_FILE): ToolCallOutcome
    {
        return ToolCallOutcome::of($actionKey, ToolCallOutcome::STATUS_DONE, ToolCallOutcomeTarget::of($targetKind, trim($path)))
            ->addCount($targetKind === ToolCallOutcomeTarget::KIND_FOLDER ? static::OUTCOME_UNIT_FOLDERS : static::OUTCOME_UNIT_FILES, 1);
    }

    /**
     * The outcome of commitDriveChanges (`files.saved`): the committed files counted and referenced; every conflict
     * (`CONFLICT`), refused path (`REFUSED`) and committed version the drive does not release (the blob's reason code,
     * e.g. `SCAN_INFECTED`) an issue. DONE when everything was committed, PARTIAL with issues beside committed files,
     * FAILED when only issues are left, NOTHING when there was nothing to commit.
     */
    public static function buildCommitOutcome(DriveCommitResult $driveCommitResult): ToolCallOutcome
    {
        $committedFiles = $driveCommitResult->committedFiles?->getElements() ?? [];
        $conflictedFiles = $driveCommitResult->conflictedFiles?->getElements() ?? [];
        $toolCallOutcome = ToolCallOutcome::of('files.saved');
        $committedFileCount = 0;
        $issueCount = 0;
        foreach ($committedFiles as $committedFile) {
            $committedFileCount++;
            if ($committedFile->isRemoved || $committedFile->changeKind === DriveWorkingCopyEntry::CHANGE_DELETED) {
                // a trashed file is counted, it stays at no path
                continue;
            }
            $toolCallOutcome->addFileReference(ToolCallOutcomeFileReference::of(
                $committedFile->path,
                null,
                $committedFile->sizeBytes,
                $committedFile->contentType,
                $committedFile->driveNodeId
            ));
            $blobStateReasonCode = $committedFile->blobStateReasonCode ?? null;
            if ($blobStateReasonCode !== null && $blobStateReasonCode !== '' && ($committedFile->blobState ?? null) !== DriveBlob::STATE_RELEASED) {
                $toolCallOutcome->addIssue(null, $committedFile->path, $blobStateReasonCode);
                $issueCount++;
            }
        }
        foreach ($conflictedFiles as $conflictedFile) {
            $toolCallOutcome->addIssue(null, $conflictedFile->path, 'CONFLICT');
            $issueCount++;
        }
        foreach ($driveCommitResult->refusedLines as $refusedLine) {
            // `path: reason`: the path is the subject
            $toolCallOutcome->addIssue(null, trim(explode(': ', (string)$refusedLine, 2)[0]), 'REFUSED', ToolCallOutcomeIssue::SEVERITY_ERROR);
            $issueCount++;
        }
        if ($committedFileCount > 0) {
            $toolCallOutcome->addCount(static::OUTCOME_UNIT_FILES, $committedFileCount);
        }
        $toolCallOutcome->setStatus(match (true) {
            $committedFileCount > 0 && $issueCount > 0 => ToolCallOutcome::STATUS_PARTIAL,
            $committedFileCount > 0 => ToolCallOutcome::STATUS_DONE,
            $issueCount > 0 => ToolCallOutcome::STATUS_FAILED,
            default => ToolCallOutcome::STATUS_NOTHING,
        });
        return $toolCallOutcome;
    }

    /**
     * Records a change one of the write tools made to a file or folder (moved or renamed, trashed, restored, a folder
     * created) in the agent's record of file changes ({@see CloudDriveAgentFileChangesService::recordNodeChange()});
     * nothing where the installed agents package keeps no such record. Never fails the tool and never changes its
     * answer. A host that keeps no record of drive changes overrides this with an empty method.
     *
     * @param AgentToolCallProvenance $callProvenance
     * @param AgentDriveMount $agentDriveMount the mount the node lies in
     * @param DriveNode $driveNode
     * @param string $changeType one of the CloudDriveAgentFileChangesService::CHANGE_* constants
     * @param string|null $path the path of the node in its space; null = read from the node
     * @param string|null $previousPath the path before a move or rename
     * @return void
     */
    protected function recordNodeChange(
        AgentToolCallProvenance $callProvenance,
        AgentDriveMount $agentDriveMount,
        DriveNode $driveNode,
        string $changeType,
        ?string $path = null,
        ?string $previousPath = null
    ): void {
        if (!CloudDriveAgentFileChangesService::isAvailable()) {
            return;
        }
        /** @var CloudDriveAgentFileChangesService $cloudDriveAgentFileChangesService */
        $cloudDriveAgentFileChangesService = DDDService::instance()->getService(CloudDriveAgentFileChangesService::class);
        $cloudDriveAgentFileChangesService->recordNodeChange($callProvenance, $agentDriveMount, $driveNode, $changeType, $path, $previousPath);
    }

    /**
     * Whether a node is the conversation's own material: a FILE this conversation (its delegation tree) added or
     * downloaded, by the record of its file changes. A folder never is (it may hold files of others).
     */
    protected function isOwnMaterialOfConversation(AgentToolCallProvenance $callProvenance, DriveNode $driveNode): bool
    {
        if (!$driveNode->isFile() || !CloudDriveAgentFileChangesService::isAvailable()) {
            return false;
        }
        /** @var CloudDriveAgentFileChangesService $cloudDriveAgentFileChangesService */
        $cloudDriveAgentFileChangesService = DDDService::instance()->getService(CloudDriveAgentFileChangesService::class);
        return $cloudDriveAgentFileChangesService->isNodeMadeInConversationOfCall($callProvenance, $driveNode);
    }

    /**
     * The mount and the node a path or reference names.
     *
     * @throws BadRequestException
     * @throws NotFoundException
     */
    protected function requireNodeOfArgument(
        AgentDriveStoresService $agentDriveStoresService,
        CloudDriveAgentDriveStoreService $cloudDriveAgentDriveStoreService,
        AgentToolCallProvenance $callProvenance,
        string $argument
    ): DriveMountedNode {
        $agentDriveMounts = $agentDriveStoresService->findMountsOfCall($callProvenance);
        $agentDrivePath = $agentDriveStoresService->resolveDrivePath($agentDriveMounts, $argument, $callProvenance);
        $agentDriveMount = $agentDrivePath->agentDriveMount;
        if ($agentDriveMount === null || $agentDriveMount->storeName !== CloudDriveAgentDriveStoreService::STORE_NAME) {
            throw new BadRequestException(sprintf('"%s" is no path of the drive.', $argument));
        }
        if (ExternalDriveAgentStoreService::isExternalMount($agentDriveMount)) {
            /** @var ExternalDriveAgentStoreService $externalDriveAgentStoreService */
            $externalDriveAgentStoreService = DDDService::instance()->getService(ExternalDriveAgentStoreService::class);
            throw new BadRequestException(static::buildExternalItemRefusal(
                $argument,
                $agentDrivePath->getWorkspacePath(),
                $externalDriveAgentStoreService->findFilesLevelOfMount($callProvenance, $agentDriveMount)
            ));
        }
        /** @var DriveSpacesService $driveSpacesService */
        $driveSpacesService = DDDService::instance()->getService(DriveSpacesService::class);
        $driveSpace = $driveSpacesService->requireSpaceWithRight((int)$agentDriveMount->spaceKey, DriveScopeGrant::RIGHT_READ);
        $driveNode = $cloudDriveAgentDriveStoreService->findNodeOfPath($driveSpace, $agentDrivePath);
        if ($driveNode === null) {
            throw new NotFoundException(CloudDriveAgentDriveStoreService::appendNumberedFileHint(sprintf('"%s" does not exist in the drive (commit a new file first, or check the path with listFiles).', $argument), $argument));
        }
        // a reference names a node of any space: the mount of that node's space decides the write mode, never the own drive
        $agentDriveMount = $cloudDriveAgentDriveStoreService->requireMountOfNode($agentDriveMounts, $agentDrivePath, $driveNode);
        $driveMountedNode = new DriveMountedNode();
        $driveMountedNode->agentDriveMount = $agentDriveMount;
        $driveMountedNode->driveNode = $driveNode;
        return $driveMountedNode;
    }

    /**
     * The path of a connected drive an argument names (a path below its mount or `external/<id>`); null for every
     * other argument, which the tool handles as a path of our drive
     */
    protected function findExternalPathOfArgument(AgentDriveStoresService $agentDriveStoresService, AgentToolCallProvenance $callProvenance, string $argument): ?AgentDrivePath
    {
        $agentDrivePath = $agentDriveStoresService->resolveDrivePath($agentDriveStoresService->findMountsOfCall($callProvenance), $argument, $callProvenance);
        return ExternalDriveAgentStoreService::isExternalMount($agentDrivePath->agentDriveMount) ? $agentDrivePath : null;
    }

    /**
     * The store of connected drives for a write into `$externalPath`: a read-only mount (the place or the connection
     * reads only, or ddd-agents keeps no place levels yet) refuses with the refusal of before
     * ({@see buildExternalItemRefusal()}), naming what its level allows
     *
     * @throws BadRequestException
     */
    protected function requireWritableExternalPath(AgentDrivePath $externalPath, string $argument, AgentToolCallProvenance $callProvenance): ExternalDriveAgentStoreService
    {
        /** @var ExternalDriveAgentStoreService $externalDriveAgentStoreService */
        $externalDriveAgentStoreService = DDDService::instance()->getService(ExternalDriveAgentStoreService::class);
        if ($externalPath->agentDriveMount->getEffectiveWriteMode() === AgentDriveMount::MODE_READ_ONLY) {
            throw new BadRequestException(static::buildExternalItemRefusal(
                $argument,
                $externalPath->getWorkspacePath(),
                $externalDriveAgentStoreService->findFilesLevelOfMount($callProvenance, $externalPath->agentDriveMount)
            ));
        }
        return $externalDriveAgentStoreService;
    }

    /**
     * `organizeDriveFiles` on an item of a writable connected drive: one rename or one move into a folder of the same
     * drive per call (each its own outward step); tags and descriptions are not kept for a connected drive
     *
     * @throws BadRequestException|NotFoundException|ForbiddenException
     */
    protected function organizeExternalItem(
        AgentDriveStoresService $agentDriveStoresService,
        AgentToolCallProvenance $callProvenance,
        DriveFilesOrganizeRequestDto $requestDto,
        AgentDrivePath $externalPath,
        ?string $newName
    ): DriveMcpResponseDto {
        $externalDriveAgentStoreService = $this->requireWritableExternalPath($externalPath, $requestDto->path, $callProvenance);
        if ($requestDto->tags !== null || $requestDto->description !== null) {
            throw new BadRequestException('Tags and descriptions are kept for our drive only; a connected drive takes a rename or a move.');
        }
        $moveTo = $requestDto->moveTo !== null && trim($requestDto->moveTo) !== '' ? trim($requestDto->moveTo) : null;
        if ($moveTo !== null && $newName !== null) {
            throw new BadRequestException('In a connected drive rename and move are two calls: first one, then the other.');
        }
        if ($newName !== null) {
            $resultLine = $externalDriveAgentStoreService->renameItemInMount($callProvenance, $externalPath, $newName, 'organizeDriveFiles');
            return DriveMcpResponseDto::withLines([$resultLine], 'Renamed in the connected drive.');
        }
        if ($moveTo === null) {
            throw new BadRequestException('Name `rename` or `moveTo`.');
        }
        $targetFolderPath = $this->findExternalPathOfArgument($agentDriveStoresService, $callProvenance, $moveTo);
        if ($targetFolderPath === null) {
            throw new BadRequestException('`moveTo` must be a folder of the same connected drive; into our drive copy with copyFiles.');
        }
        $resultLine = $externalDriveAgentStoreService->moveItemInMount($callProvenance, $externalPath, $targetFolderPath, 'organizeDriveFiles');
        return DriveMcpResponseDto::withLines([$resultLine], 'Moved in the connected drive.');
    }

    /**
     * The refusal for an item of a connected external drive. It names only the connection's write tools that its FILES
     * level allows (`$filesLevel`, AgentConnectionPermission::LEVEL_*): below the write level it says the drive is
     * read-only here instead of offering tools the call cannot use. A null level (not known) names them all.
     */
    public static function buildExternalItemRefusal(string $argument, string $workspacePath, ?string $filesLevel = null): string
    {
        $refusal = sprintf(
            '"%s" (%s) lies in a connected external drive: the drive management tools work on our drive only. Read or show it with readDocument / showFiles (Agent.Files)',
            $argument,
            $workspacePath
        );
        $writeTools = [];
        if ($filesLevel === null || AgentConnectionPermission::rankOfLevel($filesLevel) >= AgentConnectionPermission::rankOfLevel(AgentConnectionPermission::LEVEL_WRITE_WITH_APPROVAL)) {
            $writeTools = ['renameFile', 'moveItem (into another folder of the same drive)'];
            if ($filesLevel === null || AgentConnectionPermission::rankOfLevel($filesLevel) >= AgentConnectionPermission::rankOfLevel(AgentConnectionPermission::LEVEL_DELETE_WITH_APPROVAL)) {
                $writeTools[] = 'trashDriveItem';
            }
            $writeTools[] = 'createFile (a new text file)';
        }
        if ($writeTools === []) {
            return $refusal . '. The connection allows reading only here: changing it needs a higher file level of the connection, which its owner sets in the connection settings.';
        }
        return $refusal . sprintf('; change it with the tools of its connection (Agent.Connections.Files): %s; a copy into it with copyFiles (Agent.Files).', implode(', ', $writeTools));
    }

    /**
     * The mode check of a write tool: READ_ONLY refuses, WRITE_WITH_CONSENT asks the owner (the reservation to mark
     * used), READ_WRITE writes.
     *
     * @param string|OwnerConsentLine|null $consequenceLine the step's consequence; null = the mount's write line
     *     ({@see buildWriteConsentConsequenceLine()})
     * @param string|null $targetKey the step's target key (ddd-agents replaces an open step of the same tool and key);
     *     null = `<tool>|<target path>`
     * @throws ForbiddenException
     */
    protected function requireWriteAllowed(
        AgentDriveMount $agentDriveMount,
        OwnerConsentsService $ownerConsentsService,
        AgentToolCallProvenance $callProvenance,
        string $toolName,
        string $actionKind,
        string $targetPath,
        string|OwnerConsentLine|null $consequenceLine = null,
        ?string $targetKey = null
    ): ?OwnerConsentReservation {
        $writeMode = $agentDriveMount->getEffectiveWriteMode();
        if ($writeMode === AgentDriveMount::MODE_READ_ONLY) {
            throw new ForbiddenException($this->buildReadOnlyRefusal($agentDriveMount, $callProvenance));
        }
        if ($writeMode !== AgentDriveMount::MODE_WRITE_WITH_CONSENT) {
            return null;
        }
        $ownerConsentRequest = OwnerConsentRequest::forAction(
            $toolName,
            $actionKind,
            DriveNode::escapeUnsafeNameCharacters($targetPath . ' in ' . $agentDriveMount->title),
            static::buildDisplaySafeConsentLine($consequenceLine ?? static::buildWriteConsentConsequenceLine($agentDriveMount)),
            $targetKey ?? $toolName . '|' . $targetPath
        );
        return $ownerConsentsService->requireOwnerConsentForStep($callProvenance, static::applyWriteConsentBundleKey($ownerConsentRequest, $agentDriveMount));
    }

    /**
     * Refuses a name the agent gives (`rename`, a new folder's `name`) by the drive service's name rule: a control,
     * text-direction or invisible character ({@see DriveNode::findUnsafeNameCharactersReason()}, the service's
     * `NAME_UNSAFE_CHARACTERS`), then empty, `.`, `..`, a slash or more than 255 characters
     * ({@see DriveNode::findInvalidNameReason()}). Runs before the write gate, so the tool answers with the refusal and
     * the owner never sees a spoofed or invalid name on a card.
     *
     * @throws BadRequestException
     */
    public static function requireValidNewNodeName(string $argumentName, string $name): void
    {
        $nameRefusalReason = DriveNode::findUnsafeNameCharactersReason($name) ?? DriveNode::findInvalidNameReason($name);
        if ($nameRefusalReason !== null) {
            throw new BadRequestException(sprintf('`%s` refused, nothing was changed: %s.', $argumentName, $nameRefusalReason));
        }
    }

    /**
     * A consent line safe to show: control, text-direction and invisible characters of names in it (stored names that
     * hold them) written visibly as `<U+202E>` ({@see DriveNode::escapeUnsafeNameCharacters()}); a text key keeps its
     * template and escapes its values. A line without such characters stays exactly as it was, so its lines hash does
     * not change; a step stored before 0.15.8 on a name that holds one no longer matches and is asked again.
     */
    public static function buildDisplaySafeConsentLine(string|OwnerConsentLine $consentLine): string|OwnerConsentLine
    {
        if (is_string($consentLine)) {
            return DriveNode::escapeUnsafeNameCharacters($consentLine);
        }
        $escapedReplacements = array_map(static fn (string $value): string => DriveNode::escapeUnsafeNameCharacters($value), $consentLine->replacements);
        return $escapedReplacements === $consentLine->replacements ? $consentLine : OwnerConsentLine::of($consentLine->template, $escapedReplacements);
    }

    /**
     * Puts the bundle key of the mount's space on a drive write's consent request (ddd-agents 0.28.0:
     * `AgentDriveMount::buildWriteBundleKey()`, `drive-write|<store>|<space key>`), so the gated writes of one turn into
     * one space share one owner card. The key is not part of a step's lines hash: every step keeps its own target and
     * consequence line, and the owner's click runs each stored step as it was shown. With an older ddd-agents the
     * request stays without a key (one card per step, as before).
     *
     * Only the file writes `organizeDriveFiles`, `createDriveFolder`, `trashDriveFiles` and `restoreDriveFiles` take
     * the key; `setDriveSpaceSettings` changes the space's settings and stays a card of its own.
     */
    public static function applyWriteConsentBundleKey(OwnerConsentRequest $ownerConsentRequest, AgentDriveMount $agentDriveMount): OwnerConsentRequest
    {
        $bundleKey = static::buildWriteConsentBundleKey($agentDriveMount);
        if ($bundleKey === null || !static::canRequestCarryBundleKey($ownerConsentRequest)) {
            return $ownerConsentRequest;
        }
        return $ownerConsentRequest->withBundleKey($bundleKey);
    }

    /** The bundle key of the writes into the mount's space, null when the installed ddd-agents bundles no steps */
    public static function buildWriteConsentBundleKey(AgentDriveMount $agentDriveMount): ?string
    {
        return static::canMountBuildBundleKey($agentDriveMount) ? $agentDriveMount->buildWriteBundleKey() : null;
    }

    /** Whether the installed ddd-agents builds a mount's bundle key (0.28.0) */
    protected static function canMountBuildBundleKey(AgentDriveMount $agentDriveMount): bool
    {
        return method_exists($agentDriveMount, 'buildWriteBundleKey');
    }

    /** Whether the installed ddd-agents takes a bundle key on a consent request (0.28.0) */
    protected static function canRequestCarryBundleKey(OwnerConsentRequest $ownerConsentRequest): bool
    {
        return method_exists($ownerConsentRequest, 'withBundleKey');
    }

    /**
     * The consequence line of a write's consent step: the text key of ddd-agents 0.27.2
     * (`AgentDriveMount::buildWriteConsentConsequenceLine()`, translated on the owner's screen), else the same English
     * line as a fixed text. The rendered English is equal for a described audience, so steps stored before still run.
     */
    public static function buildWriteConsentConsequenceLine(AgentDriveMount $agentDriveMount): string|OwnerConsentLine
    {
        if (method_exists($agentDriveMount, 'buildWriteConsentConsequenceLine')) {
            return $agentDriveMount->buildWriteConsentConsequenceLine();
        }
        return 'people of that space (' . ($agentDriveMount->audienceDescription ?? 'outside the staff') . ') see the change';
    }

    /**
     * The target key of a consent step on one file or folder: `<tool>|<space id>:<node id>`, so every spelling of the
     * same node (a workspace path, `drive/<id>`, another case) is one target and a newer step replaces the open one
     * (ddd-agents 0.28.1 inside a bundle). `$changeKind` is appended (`|move`, `|rename`, …): steps of other kinds on the
     * same node stay apart. A node without ids keeps the old form `<tool>|<argument>`.
     */
    public static function buildNodeTargetKey(string $toolName, DriveNode $driveNode, string $argument, ?string $changeKind = null): string
    {
        $driveNodeId = (int)($driveNode->id ?? 0);
        $driveSpaceId = (int)($driveNode->driveSpaceId ?? 0);
        $target = $driveNodeId > 0 && $driveSpaceId > 0 ? $driveSpaceId . ':' . $driveNodeId : $argument;
        return $toolName . '|' . $target . ($changeKind !== null && $changeKind !== '' ? '|' . $changeKind : '');
    }

    /**
     * The kind of change of an organize call: `move`, `rename`, `metadata` (tags or description), joined by `+` when one
     * call does several (`move+rename` is one step). Part of the step's target key, so a rename and a move of one file
     * in two calls are two steps the owner sees, while a second move replaces the first.
     */
    public static function findOrganizeChangeKind(DriveFilesOrganizeRequestDto $requestDto): string
    {
        $changeKinds = [];
        if ($requestDto->moveTo !== null && trim($requestDto->moveTo) !== '') {
            $changeKinds[] = self::ORGANIZE_CHANGE_MOVE;
        }
        if ($requestDto->rename !== null && trim($requestDto->rename) !== '') {
            $changeKinds[] = self::ORGANIZE_CHANGE_RENAME;
        }
        if ($requestDto->tags !== null || $requestDto->description !== null || $changeKinds === []) {
            $changeKinds[] = self::ORGANIZE_CHANGE_METADATA;
        }
        return implode('+', $changeKinds);
    }

    /**
     * The consequence line of an organize step: where the file goes (`$destinationPath`) and its new name (`$newName`),
     * then who sees the change ({@see DriveOrganizeConsentStepTexts}); without either the mount's write line.
     */
    public static function buildOrganizeConsentConsequenceLine(AgentDriveMount $agentDriveMount, ?string $destinationPath, ?string $newName): string|OwnerConsentLine
    {
        if ($destinationPath === null && $newName === null) {
            return static::buildWriteConsentConsequenceLine($agentDriveMount);
        }
        $audience = trim((string)($agentDriveMount->audienceDescription ?? ''));
        $replacements = [];
        if ($destinationPath !== null && $newName !== null) {
            $template = $audience !== '' ? DriveOrganizeConsentStepTexts::ORGANIZE_MOVE_AND_RENAME_AUDIENCE_CONSEQUENCE_LINE_MESSAGE : DriveOrganizeConsentStepTexts::ORGANIZE_MOVE_AND_RENAME_CONSEQUENCE_LINE_MESSAGE;
            $replacements = ['destination' => $destinationPath, 'newName' => $newName];
        } elseif ($destinationPath !== null) {
            $template = $audience !== '' ? DriveOrganizeConsentStepTexts::ORGANIZE_MOVE_AUDIENCE_CONSEQUENCE_LINE_MESSAGE : DriveOrganizeConsentStepTexts::ORGANIZE_MOVE_CONSEQUENCE_LINE_MESSAGE;
            $replacements = ['destination' => $destinationPath];
        } else {
            $template = $audience !== '' ? DriveOrganizeConsentStepTexts::ORGANIZE_RENAME_AUDIENCE_CONSEQUENCE_LINE_MESSAGE : DriveOrganizeConsentStepTexts::ORGANIZE_RENAME_CONSEQUENCE_LINE_MESSAGE;
            $replacements = ['newName' => (string)$newName];
        }
        if ($audience !== '') {
            $replacements['audience'] = $audience;
        }
        return OwnerConsentLine::of($template, $replacements);
    }

    /** The workspace path of a node of a mount (`drivespaces/library/Brand/Archiv`; a space's root without the slash) */
    public static function buildWorkspacePathOfNode(AgentDriveMount $agentDriveMount, string $nodePath): string
    {
        $workspacePath = rtrim($agentDriveMount->getPathPrefix() . $nodePath, '/');
        return $workspacePath !== '' ? $workspacePath : '/';
    }

    /** The refusal of a write into a read-only mount, naming why when the call runs on a scratch drive (an evaluation) */
    protected function buildReadOnlyRefusal(AgentDriveMount $agentDriveMount, AgentToolCallProvenance $callProvenance): string
    {
        $refusal = sprintf('%s is read-only for you: nothing was changed.', rtrim($agentDriveMount->getPathPrefix(), '/') ?: 'The own drive');
        /** @var CloudDriveAgentDriveStoreService $cloudDriveAgentDriveStoreService */
        $cloudDriveAgentDriveStoreService = DDDService::instance()->getService(CloudDriveAgentDriveStoreService::class);
        if (!$agentDriveMount->isOwnDrive && $cloudDriveAgentDriveStoreService->isScratchDriveCall($callProvenance)) {
            $refusal .= ' This run uses a scratch drive (an evaluation): shared spaces are read-only and only the own drive takes writes. Copy the file into the own drive with copyFiles and work there.';
        }
        return $refusal;
    }

    /**
     * Whether `trashDriveFiles` may trash in a mount during an agent's evaluation run: only in the case's scratch drive
     * (`evalScratch:<workspaceKey>`, the own drive of the run), never in another drive, also not in one the case keeps
     * writable with `writableMounts`. Outside an evaluation (`$scratchDriveSpace` null) the mount's mode decides as
     * before.
     *
     * @param DriveSpace|null $scratchDriveSpace the scratch drive of the call
     *     ({@see CloudDriveAgentDriveStoreService::findScratchDriveSpaceOfCall()}); null outside an evaluation
     * @param AgentDriveMount|null $agentDriveMount the mount the path lies in
     */
    public static function isTrashAllowedInEvalRun(?DriveSpace $scratchDriveSpace, ?AgentDriveMount $agentDriveMount): bool
    {
        if ($scratchDriveSpace === null) {
            return true;
        }
        return $agentDriveMount !== null
            && $agentDriveMount->storeName === CloudDriveAgentDriveStoreService::STORE_NAME
            && (string)$agentDriveMount->spaceKey === (string)$scratchDriveSpace->id;
    }

    /** The refusal of `trashDriveFiles` for a path outside the scratch drive in an evaluation run ({@see isTrashAllowedInEvalRun()}) */
    public static function buildEvalTrashRefusal(string $path, ?AgentDriveMount $agentDriveMount): string
    {
        $mountName = $agentDriveMount !== null ? rtrim($agentDriveMount->getPathPrefix(), '/') : '';
        return sprintf(
            '"%s"%s is not in the scratch drive of this evaluation: in an evaluation trashDriveFiles trashes files of the own (scratch) drive only. Nothing was trashed.',
            $path,
            $mountName !== '' ? ' (' . $mountName . ')' : ''
        );
    }

    /**
     * Whether the call is one the eval harness makes itself (a case's setup, capture, restore and after steps;
     * `AgentToolCallProvenance::$isEvalHarnessCall`, ddd-agents): the harness is no agent, the agent's evaluation rules
     * do not apply to it
     */
    protected static function isEvalHarnessCall(AgentToolCallProvenance $callProvenance): bool
    {
        return property_exists($callProvenance, 'isEvalHarnessCall') && $callProvenance->isEvalHarnessCall;
    }

    /** The working copy of the own drive for the call's sandbox (the resolver's key, else the newest one); null without own drive */
    protected function findOwnWorkingCopy(AgentDriveMounts $agentDriveMounts, AgentToolCallProvenance $callProvenance): ?DriveWorkingCopy
    {
        $ownDriveMount = $agentDriveMounts->findOwnDrive();
        if ($ownDriveMount === null || $ownDriveMount->storeName !== CloudDriveAgentDriveStoreService::STORE_NAME) {
            return null;
        }
        /** @var DriveSpacesService $driveSpacesService */
        $driveSpacesService = DDDService::instance()->getService(DriveSpacesService::class);
        $driveSpace = $driveSpacesService->findSpaceWithRight((int)$ownDriveMount->spaceKey, DriveScopeGrant::RIGHT_WRITE);
        if (!$driveSpace instanceof DriveSpace) {
            return null;
        }
        /** @var CloudDriveAgentDriveStoreService $cloudDriveAgentDriveStoreService */
        $cloudDriveAgentDriveStoreService = DDDService::instance()->getService(CloudDriveAgentDriveStoreService::class);
        return $cloudDriveAgentDriveStoreService->findOwnWorkingCopyOfCall($callProvenance, $driveSpace);
    }

    /**
     * @param string[] $resolveArguments
     * @throws BadRequestException
     */
    protected function parseResolutions(array $resolveArguments): DriveCommitResolutions
    {
        $driveCommitResolutions = new DriveCommitResolutions();
        foreach ($resolveArguments as $resolveArgument) {
            $resolveParts = explode('=', (string)$resolveArgument, 2);
            $resolutionParts = explode(':', trim($resolveParts[1] ?? ''), 2);
            $resolution = strtolower(trim($resolutionParts[0]));
            if (count($resolveParts) !== 2 || !in_array($resolution, DriveCommitResolution::RESOLUTIONS, true)) {
                throw new BadRequestException(sprintf('"%s": resolve as `<path>=mine`, `<path>=theirs` or `<path>=both:<new name>`.', $resolveArgument));
            }
            $driveCommitResolution = new DriveCommitResolution();
            $driveCommitResolution->path = trim($resolveParts[0]);
            $driveCommitResolution->resolution = $resolution;
            $driveCommitResolution->bothName = isset($resolutionParts[1]) ? trim($resolutionParts[1]) : null;
            $driveCommitResolutions->add($driveCommitResolution);
        }
        return $driveCommitResolutions;
    }

    /** A non-empty text field of an answer object of the service, else null */
    protected static function findTextField(object $answerObject, string $fieldName): ?string
    {
        $value = $answerObject->$fieldName ?? null;
        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    /**
     * The mounts of this store, narrowed to one space (`own` or a mount name).
     */
    protected function findCloudDriveMounts(AgentDriveMounts $agentDriveMounts, ?string $spaceFilter): AgentDriveMounts
    {
        $cloudDriveMounts = new AgentDriveMounts();
        foreach ($agentDriveMounts->getElements() as $agentDriveMount) {
            // an external drive is searched with the document tools of its connection (the provider's search, the roots)
            if ($agentDriveMount->storeName !== CloudDriveAgentDriveStoreService::STORE_NAME || ExternalDriveAgentStoreService::isExternalMount($agentDriveMount)) {
                continue;
            }
            if ($spaceFilter !== null && $spaceFilter !== '' && !($spaceFilter === self::OWN_SPACE_FILTER ? $agentDriveMount->isOwnDrive : $agentDriveMount->mountName === $spaceFilter)) {
                continue;
            }
            $cloudDriveMounts->add($agentDriveMount);
        }
        return $cloudDriveMounts;
    }

    protected function findMountOfSpace(AgentDriveMounts $agentDriveMounts, int $driveSpaceId): ?AgentDriveMount
    {
        foreach ($agentDriveMounts->getElements() as $agentDriveMount) {
            if ($agentDriveMount->storeName === CloudDriveAgentDriveStoreService::STORE_NAME && (int)$agentDriveMount->spaceKey === $driveSpaceId) {
                return $agentDriveMount;
            }
        }
        return null;
    }

    /** The host's deep link of a node into its drive screen ({@see DriveHostUrlsService::buildAdminLinkOfNode()}) */
    protected static function buildAdminLinkOfNode(DriveNode $driveNode, string $path): ?string
    {
        return static::getDriveHostUrlsService()->buildAdminLinkOfNode($driveNode, $path);
    }

    protected static function getDriveHostUrlsService(): DriveHostUrlsService
    {
        /** @var DriveHostUrlsService $driveHostUrlsService */
        $driveHostUrlsService = DDDService::instance()->getService(DriveHostUrlsService::class);
        return $driveHostUrlsService;
    }
}
