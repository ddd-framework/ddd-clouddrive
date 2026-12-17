<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\AI;

use DDD\Domain\CloudDrive\Entities\Settings\DriveScanLimitBreach;
use DDD\Domain\CloudDrive\Services\DriveServiceSettingsService;
use DDD\Domain\CloudDrive\Entities\AI\Mounts\DriveSpaceMount;
use DDD\Domain\CloudDrive\Services\Content\DriveHostUrlsService;
use DDD\Domain\AI\Entities\AgentSpaces\AgentSpace;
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
use DDD\Domain\AI\Services\Drives\AgentDriveFolderTarget;
use DDD\Domain\AI\Services\Drives\AgentDriveStore;
use DDD\Domain\AI\Services\Drives\AgentDriveTransferTarget;
use DDD\Domain\AI\Entities\Drives\AgentFileTransferPlan;
use DDD\Domain\CloudDrive\Entities\AI\Transfers\DriveTransferSource;
use DDD\Domain\CloudDrive\Services\AI\FileSink\CloudDriveAgentFileSinkService;
use DDD\Domain\CloudDrive\Entities\Remote\DriveServiceCalls;
use DDD\Domain\CloudDrive\Entities\AI\Transfers\DriveCopyOfSource;
use DDD\Domain\CloudDrive\Entities\AI\Transfers\DriveCopiesOfSources;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\Content\DriveFileCard;
use DDD\Domain\CloudDrive\Entities\Content\DriveFileCards;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveAdminService;
use DDD\Infrastructure\Services\AuthService;
use DDD\Domain\CloudDrive\Entities\Contexts\DriveScopeGrant;
use DDD\Domain\CloudDrive\Entities\Imports\DriveImportOptions;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileVersion;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\Imports\DriveImportResult;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveCommitResult;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveWorkingCopy;
use DDD\Domain\CloudDrive\Services\DriveCallContextsService;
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
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;
use Exception;
use Throwable;
use DDD\Domain\Base\Repo\DB\Doctrine\Scopes\ScopeBoundServiceStateInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The cloud drive behind the agent's drive mounts (`ddd-agents`' {@see AgentDriveStore}): the agent space's own drive
 * and the spaces {@see DriveSpaceMountResolverService} mounts. Paths of a mount are paths below its space's root;
 * references are `drive/<node id>`. Everything runs under the rights of the account the call acts for (USER call
 * contexts); the own drive and a scratch drive are found by their space keys in SYSTEM (K1/K2, through the resolver).
 *
 * Routes (docs/api.md of the server): mounts K1/K2 + B4 + B2; listing C6/C7 + C1; files C6/C7; cards C16;
 * Drive → Drive saves F7 with the stale-base check over D1 + D5; saves from other sources through the host's import
 * (C9 + F1/F3/F5); content D4 (`recordsAgentRead`); the transfer source D5.
 */
class CloudDriveAgentDriveStoreService extends Service implements AgentDriveStore, AgentDriveFileContentReader, AgentDriveTransferTarget, AgentDriveFolderTarget, ScopeBoundServiceStateInterface, ResetInterface
{
    /** @var string The state of content of a third party ({@see AgentDriveFile::STATE_WRITTEN_BY_THIRD_PARTY}, also before 0.40.0) */
    public const string WRITTEN_BY_THIRD_PARTY_STATE = 'written by a third party';

    /** @var string The own web download's state where the agents package names none ({@see markOwnMaterialOfCall()}) */
    public const string OWN_WEB_DOWNLOAD_STATE = 'your web download of this conversation (content from the web)';

    /** @var string Other own material with content of a third party, where the agents package names no state */
    public const string OWN_THIRD_PARTY_CONTENT_STATE = 'yours, made in this conversation (content written by a third party)';

    /** @var string The source of a recorded web download ({@see \DDD\Domain\AI\Entities\Conversations\FileChanges\AIConversationFileChange::SOURCE_WEB}) */
    public const string WEB_CHANGE_SOURCE = 'WEB';

    public const string STORE_NAME = 'clouddrive';

    /**
     * @var string Added to the refusal of a path that does not resolve when its last segment is a number
     *     (`drivespaces/team/1310`): the model meant a file by its number, which is a reference, never a path
     *     ({@see appendNumberedFileHint()}; `%number%` is the number)
     */
    /** @var string The reason a copy names when its source path is no stored file of the drive */
    public const string MESSAGE_NO_FILE_OF_THE_DRIVE = 'no file of the drive (commit it first, or check the path)';

    public const string MESSAGE_NUMBERED_FILE_HINT = 'A file known by its number is `drive/%number%`.';

    /**
     * @var array<int, string|null> The scan status of a newest version that is not the current one, by version id, read
     *      in one call for a listed page ({@see prefetchScanStatusesOfNewestVersions()}); emptied after the page
     */
    protected array $prefetchedScanStatusesByVersionId = [];

    /** @var AgentToolCallProvenance|null The call {@see $mountsOfLastCall} belongs to (compared by identity) */
    protected ?AgentToolCallProvenance $lastMountsCallProvenance = null;

    /** @var AgentDriveMounts|null The mounts {@see findMountsOfCall()} answered last, for {@see findRememberedMountsOfCall()} */
    protected ?AgentDriveMounts $mountsOfLastCall = null;

    public function getStoreName(): string
    {
        return self::STORE_NAME;
    }

    public function findMountsOfCall(AgentToolCallProvenance $callProvenance): AgentDriveMounts
    {
        $agentDriveMounts = new AgentDriveMounts();
        $agentSpace = $callProvenance->agentSpace;
        // without an agent space (an old conversation, a run without a space) there is no own drive and no mounted
        // space; the external drives of the acting account still mount below
        if ($agentSpace !== null) {
            $this->addSpaceMountsOfCall($callProvenance, $agentSpace, $agentDriveMounts);
        }
        // the external drives the acting account reaches through its drive connections: by the level of their place, checked per call
        // (only beside AgentConnections of ddd-agents)
        if (class_exists(CloudDriveModule::AGENT_CONNECTIONS_CLASS)) {
            foreach ($this->getExternalDriveAgentStoreService()->buildMountsOfCall($callProvenance)->getElements() as $externalDriveMount) {
                $agentDriveMounts->add($externalDriveMount);
            }
        }
        $this->lastMountsCallProvenance = $callProvenance;
        $this->mountsOfLastCall = $agentDriveMounts;
        return $agentDriveMounts;
    }

    /**
     * The mounts {@see findMountsOfCall()} answered for this very call (the same provenance object), without asking
     * again; null when it was not asked for this call. `findFiles` reads them to search every space of ours of the call
     * at once ({@see CloudDriveAgentDriveFileFinderService::findPrefetchedSearchPage()}).
     */
    public function findRememberedMountsOfCall(AgentToolCallProvenance $callProvenance): ?AgentDriveMounts
    {
        return $this->lastMountsCallProvenance === $callProvenance ? $this->mountsOfLastCall : null;
    }

    /**
     * A refusal of a path that does not resolve, with {@see MESSAGE_NUMBERED_FILE_HINT} when the path's last segment is
     * only digits (`drivespaces/team/1310`). The digits are never resolved to a node here: the tool keeps acting on
     * exactly what it was given.
     */
    public static function appendNumberedFileHint(string $refusal, string $path): string
    {
        $pathSegments = explode('/', trim(str_replace('\\', '/', $path), '/'));
        $lastSegment = (string)end($pathSegments);
        if ($lastSegment === '' || !ctype_digit($lastSegment)) {
            return $refusal;
        }
        return rtrim($refusal) . ' ' . str_replace('%number%', $lastSegment, static::MESSAGE_NUMBERED_FILE_HINT);
    }

    /**
     * The own drive (or an eval case's scratch drive) and the drive spaces the agent space mounts. One of two seams for
     * a further drive a host mounts for the call (e.g. the acting person's own drive, read-only): an override calls the
     * parent and adds each further mount built with {@see buildSpaceMountOfCall()}; the mount is then listed and
     * searched without `in` (ddd-agents' `findFiles`, `listFiles` at `drivespaces`), and references resolve into it.
     * The other seam, {@see findMountsOfReference()}, keeps a drive readable only when it is named.
     */
    protected function addSpaceMountsOfCall(AgentToolCallProvenance $callProvenance, AgentSpace $agentSpace, AgentDriveMounts $agentDriveMounts): void
    {
        $driveSpaceMountResolverService = $this->getDriveSpaceMountResolverService();
        // the agent acts as the audience the host names for the call (the staff by default) for the rest of the job
        // or request: its rights, the type policy and the variant rule of that audience apply to every drive tool
        $this->getDriveCallContextsService()->setCurrentAudience($driveSpaceMountResolverService->findAgentAudienceOfCall($callProvenance));
        // an eval case with a scratch drive: that space is the own drive and every further mount is read-only, except
        // the ones the case names in `writableMounts`
        $scratchDriveSpace = $this->findScratchDriveSpaceOfCall($callProvenance);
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
            // ObjectSet::add() takes its elements by reference: a call result passed directly is a notice (an exception in debug)
            $agentDriveMount = $this->buildSpaceMountOfCall($callProvenance, $driveSpaceMount, $scratchDriveSpace);
            $agentDriveMounts->add($agentDriveMount);
        }
    }

    /**
     * The agent's mount of a further drive space, with the mode rules of the call: in an eval case with a scratch drive
     * read-only unless the case's `writableMounts` name it, read-only where the agent's audience may not write (the
     * audience write lock), and a shared space outward-visible, written with consent unless ddd-agents' setting says
     * otherwise ({@see buildMount()}). Every further space mount runs
     * through here: the spaces of {@see addSpaceMountsOfCall()} and the space a call names ({@see findNamedMountOfCall()}).
     */
    protected function buildSpaceMountOfCall(AgentToolCallProvenance $callProvenance, DriveSpaceMount $driveSpaceMount, ?DriveSpace $scratchDriveSpace): AgentDriveMount
    {
        $mountMode = $driveSpaceMount->mode;
        if ($scratchDriveSpace !== null && !$this->isMountWritableInEvalCase($callProvenance, $driveSpaceMount)) {
            $mountMode = AgentDriveMount::MODE_READ_ONLY;
        }
        // a space the agent's audience may not write (write-locked for it) is mounted read-only
        if ($mountMode !== AgentDriveMount::MODE_READ_ONLY
            && !$this->getDriveSpacesService()->isWriteAllowedForAudience($driveSpaceMount->driveSpace, $this->getDriveCallContextsService()->getCurrentAudience())
        ) {
            $mountMode = AgentDriveMount::MODE_READ_ONLY;
        }
        return $this->buildMount(
            $driveSpaceMount->driveSpace,
            $driveSpaceMount->mountName,
            $mountMode,
            $driveSpaceMount->audienceDescription
        );
    }

    /**
     * The mount of a space the call names by `drivespaces/<mountName>/` although {@see findMountsOfCall()} did not
     * mount it (ddd-agents' `AgentDriveNamedMountFinder`, asked before a mount name is refused; ddd-agents without it
     * never calls this): the space {@see findNamedDriveSpaceMountOfCall()} answers, built like every other space mount
     * ({@see buildSpaceMountOfCall()}). A connected drive is never opened by name
     * ({@see ExternalDriveAgentStoreService::findNamedMountOfCall()}). Null by default.
     */
    public function findNamedMountOfCall(AgentToolCallProvenance $callProvenance, string $mountName): ?AgentDriveMount
    {
        $agentSpace = $callProvenance->agentSpace;
        if ($agentSpace !== null) {
            $driveSpaceMountResolverService = $this->getDriveSpaceMountResolverService();
            // the audience of the call, as for its other mounts (the rights, the write lock and the policy of that audience)
            $this->getDriveCallContextsService()->setCurrentAudience($driveSpaceMountResolverService->findAgentAudienceOfCall($callProvenance));
            $driveSpaceMount = $this->findNamedDriveSpaceMountOfCall($callProvenance, $agentSpace, $mountName);
            $driveSpace = $driveSpaceMount?->driveSpace;
            // an own drive or a scratch drive is never a further mount
            if ($driveSpace !== null
                && DriveSpaceMountResolverService::parseAgentSpaceIdOfSpaceKey($driveSpace->spaceKey ?? null) === null
                && !str_starts_with((string)($driveSpace->spaceKey ?? ''), DriveSpaceMountResolverService::SCRATCH_SPACE_KEY_PREFIX)
            ) {
                if (trim($driveSpaceMount->mountName) === '') {
                    $driveSpaceMount->mountName = $mountName;
                }
                return $this->buildSpaceMountOfCall($callProvenance, $driveSpaceMount, $this->findScratchDriveSpaceOfCall($callProvenance));
            }
        }
        if (class_exists(CloudDriveModule::AGENT_CONNECTIONS_CLASS)) {
            return $this->getExternalDriveAgentStoreService()->findNamedMountOfCall($callProvenance, $mountName);
        }
        return null;
    }

    /**
     * Host hook: the drive space a call names by `drivespaces/<mountName>/` although the agent space does not mount it
     * (a record's space that was never opened, one beyond the spaces the host mounts wholesale). Null by default:
     * nothing opens by name. A host decides rights and opening, e.g. it checks that the acting account is offered the
     * record's space and opens it with {@see DriveSpacesService::openOfferedSpace()} (created on first use, the audience
     * of the call applies), and answers the space with the mount name (the name asked for when left empty), the mode it
     * grants and who sees the space. The mode rules of every space mount apply on top ({@see buildSpaceMountOfCall()}).
     */
    protected function findNamedDriveSpaceMountOfCall(AgentToolCallProvenance $callProvenance, AgentSpace $agentSpace, string $mountName): ?DriveSpaceMount
    {
        return null;
    }

    /**
     * Whether an eval case keeps a further mount writable in its workspace: its `writableMounts` name the mount or the
     * space key (`AgentToolCallProvenance::isMountWritableInEvalWorkspace()`, ddd-agents 0.21.2); read-only otherwise
     */
    protected function isMountWritableInEvalCase(AgentToolCallProvenance $callProvenance, DriveSpaceMount $driveSpaceMount): bool
    {
        if (!method_exists($callProvenance, 'isMountWritableInEvalWorkspace')) {
            return false;
        }
        return $callProvenance->isMountWritableInEvalWorkspace($driveSpaceMount->mountName, (string)($driveSpaceMount->driveSpace?->spaceKey ?? ''));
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
            throw new NotFoundException(static::appendNumberedFileHint(sprintf('"%s" does not exist (or you may not read it).', $agentDrivePath->argument), $agentDrivePath->argument));
        }
        $agentDriveMount = $this->requireMountOfNodeOfCall($callProvenance, $agentDrivePath, $driveNode);
        $agentDriveListing = new AgentDriveListing();
        $agentDriveListing->agentDriveMount = $agentDriveMount;
        $agentDriveListing->agentDriveFiles = new AgentDriveFiles();
        $listedPathInSpace = $this->getDriveNodesService()->buildPath($driveNode);
        $agentDriveListing->path = $agentDriveMount->getPathPrefix() . $listedPathInSpace;
        if (!$driveNode->isFolder()) {
            $agentDriveFile = $this->buildAgentDriveFile($agentDriveMount, $driveNode);
            $agentDriveListing->agentDriveFiles->add($agentDriveFile);
            $this->markOwnMaterialOfCall($callProvenance, $agentDriveListing->agentDriveFiles);
            return $agentDriveListing;
        }
        // C1: one page of the folder with the service's cursor; system folders only inside one the agent lists by name
        // (`work/<key>`, `.agent`), the root of every mount hides them: the rule of findFiles
        $includesSystemNodes = CloudDriveAgentDriveFileFinderService::includesSystemNodesBelow($driveNode);
        $driveNodeListPage = $this->getAgentDriveServiceCallsService()->findChildrenPage(
            (int)$driveNode->driveSpaceId,
            (int)$driveNode->id,
            $cursor,
            $limit,
            $includesSystemNodes
        );
        $childNodes = $driveNodeListPage->driveNodes;
        $nextCursor = $driveNodeListPage->nextCursor;
        // the scan states of the page's unreleased newest versions in one call, not one per file
        $this->prefetchScanStatusesOfNewestVersions((int)$driveNode->driveSpaceId, $childNodes->getElements());
        try {
            foreach ($childNodes->getElements() as $childNode) {
                // the entry's path from the folder's: no read of each entry for its card's link
                $agentDriveFile = $this->buildAgentDriveFileAtPathInSpace($agentDriveMount, $childNode, ($listedPathInSpace !== '' ? trim($listedPathInSpace, '/') . '/' : '') . $childNode->name);
                $agentDriveListing->agentDriveFiles->add($agentDriveFile);
            }
        } finally {
            $this->prefetchedScanStatusesByVersionId = [];
        }
        $this->markOwnMaterialOfCall($callProvenance, $agentDriveListing->agentDriveFiles);
        $agentDriveListing->nextCursor = $nextCursor;
        $agentDriveListing->totalCount = static::buildListingTotalCount($driveNode, $includesSystemNodes, $cursor, $nextCursor, $childNodes->count());
        return $agentDriveListing;
    }

    /**
     * The entry count of a listed folder: the folder's `childCount`, except at a space's root that hides its system
     * folders (`work`, `.agent` are root folders only), where `childCount` counts them too and the service answers no
     * count without them: the entries of the page when it is the only one, else null (unknown; the cursor still says
     * that more follow). A count that includes hidden folders would promise entries ("+N more") no page answers.
     */
    public static function buildListingTotalCount(DriveNode $folderNode, bool $includesSystemNodes, ?string $cursor, ?string $nextCursor, int $pageEntryCount): ?int
    {
        if ($includesSystemNodes || !$folderNode->isRoot()) {
            return (int)$folderNode->childCount;
        }
        return $cursor === null && $nextCursor === null ? $pageEntryCount : null;
    }

    /** @var int The most Drive→Drive copies of one `copyFiles` sent side by side by default (`agentCopies.maxSideBySideCopies`) */
    public const int DEFAULT_SIDE_BY_SIDE_COPIES = 4;

    /** @var int The upper bound of `agentCopies.maxSideBySideCopies` */
    public const int MAX_SIDE_BY_SIDE_COPIES = 8;

    public function findDriveFiles(AgentToolCallProvenance $callProvenance, array $agentDrivePaths): AgentDriveFiles
    {
        $agentDriveFiles = new AgentDriveFiles();
        // files of the own drive the sandbox just wrote or changed are committed first, so the cards show them: one
        // flush of the sandbox and one commit for all of them, not one of each per file
        $this->commitUncommittedSources($callProvenance, $agentDrivePaths);
        $driveSpacesBySpaceKey = [];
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
                $driveSpace = $driveSpacesBySpaceKey[(string)$agentDriveMount->spaceKey] ??= $this->requireSpaceOfMount($agentDriveMount);
                $driveNode = $this->findNodeOfPath($driveSpace, $agentDrivePath);
                if ($driveNode !== null) {
                    $agentDriveMount = $this->requireMountOfNodeOfCall($callProvenance, $agentDrivePath, $driveNode);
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
            throw new BadRequestException('A file goes into a connected drive with copyFiles (one step through its connection, under the level of its place); change its native documents with the document tools of the connection.');
        }
        $targetSpace = $this->getDriveSpacesService()->requireSpaceWithRight((int)$targetMount->spaceKey, DriveScopeGrant::RIGHT_WRITE);
        $targetFolderNode = $this->getDriveNodesService()->findOrCreateFolderPath($targetSpace, $targetFolderPath);
        $agentDriveSaveResult = new AgentDriveSaveResult();
        $agentDriveSaveResult->savedFiles = new AgentDriveFiles();
        $importedFileReferences = new FileReferences();
        // saved, uncommitted changes of own-drive sources are committed first, so each copy carries what the sandbox
        // holds now: one flush and one commit for all sources
        $commitRefusalsByArgument = $this->commitUncommittedSources($callProvenance, $sourcePaths);
        $sourceSpacesBySpaceKey = [];
        $pendingCopies = new DriveCopiesOfSources();
        $pendingTargetNames = [];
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
                    $driveImportResult = $this->copyExternalItemIntoDriveInWriteSlot($callProvenance, $sourcePath, $targetSpace, $targetFolderPath, $targetMount);
                    foreach ($driveImportResult->importedFiles->getElements() as $driveImportedFile) {
                        $agentDriveFile = $this->buildAgentDriveFile($targetMount, $driveImportedFile->driveNode);
                        $agentDriveSaveResult->savedFiles->add($agentDriveFile);
                    }
                    foreach ($driveImportResult->refusedLines as $refusedLine) {
                        $agentDriveSaveResult->refusedLines[] = $sourcePath->argument . ': ' . $refusedLine;
                    }
                    continue;
                }
                $sourceSpace = $sourceSpacesBySpaceKey[(string)$sourceMount->spaceKey] ??= $this->requireSpaceOfMount($sourceMount);
                $commitRefusal = $commitRefusalsByArgument[$sourcePath->argument] ?? null;
                if ($commitRefusal !== null) {
                    $agentDriveSaveResult->refusedLines[] = $sourcePath->argument . ': ' . $commitRefusal;
                    continue;
                }
                $sourceNode = $this->findNodeOfPath($sourceSpace, $sourcePath);
                if ($sourceNode === null || !$sourceNode->isFile() || $sourceNode->latestVersionId === null) {
                    $agentDriveSaveResult->refusedLines[] = $sourcePath->argument . ': ' . static::appendNumberedFileHint(static::MESSAGE_NO_FILE_OF_THE_DRIVE, $sourcePath->argument);
                    continue;
                }
                if ($sourcePath->reference !== null) {
                    // a reference names a node of any space: its own space decides whether the copy counts as third-party content
                    $sourceMount = $this->requireMountOfNodeOfCall($callProvenance, $sourcePath, $sourceNode);
                    $sourceSpace = $this->requireSpaceOfMount($sourceMount);
                }
                if ($sourceNode->currentVersionId === null) {
                    // F7 copies a released version only: one waiting for its virus check (or refused by it) is not copied
                    $agentDriveSaveResult->refusedLines[] = $sourcePath->argument . ': its content is not released (its virus check is still running, or it was blocked): copy it again in a minute';
                    continue;
                }
                if (isset($pendingTargetNames[(string)$sourceNode->name])) {
                    // a second source of the same name: the first copy is written first, so this one sees it as the
                    // target's newest version (and its stale-base check), as one after the other did
                    $this->copySourcesSideBySide($callProvenance, $pendingCopies, $targetMount, $targetSpace, $agentDriveSaveResult);
                    $pendingCopies = new DriveCopiesOfSources();
                    $pendingTargetNames = [];
                }
                // the base of the write: the target's newest version as it is now; a copy made from an older version of
                // the target is refused instead of written on top of what someone saved meanwhile
                $existingTargetNode = $this->findTargetChild($targetSpace, $targetFolderNode, (string)$sourceNode->name);
                if ($existingTargetNode !== null && $existingTargetNode->isFile()) {
                    $staleBaseRefusal = $this->findStaleBaseRefusal($sourceNode, $existingTargetNode);
                    if ($staleBaseRefusal !== null) {
                        $agentDriveSaveResult->refusedLines[] = $sourcePath->argument . ': ' . $staleBaseRefusal;
                        continue;
                    }
                }
                // F7: the copy in one call (source read right, target write right, quota, scan on the service);
                // compare and swap on the newest version read above: a version written between the read and this
                // write is a conflict (a refused line), never silently replaced; `copiedFrom*` set by the service.
                // The copies are sent side by side after the checks ({@see copySourcesSideBySide()})
                $driveCopyOfSource = new DriveCopyOfSource();
                $driveCopyOfSource->sourcePath = $sourcePath;
                $driveCopyOfSource->sourceNode = $sourceNode;
                $driveCopyOfSource->previousVersionId = $existingTargetNode?->latestVersionId !== null ? (int)$existingTargetNode->latestVersionId : null;
                $driveCopyOfSource->driveServiceCall = AgentDriveServiceCallsService::buildCopyFileCall(
                    (int)$targetSpace->id,
                    (int)$sourceNode->id,
                    (int)$sourceNode->currentVersionId,
                    '',
                    (string)$sourceNode->name,
                    'copied from ' . $sourcePath->getWorkspacePath(),
                    $driveCopyOfSource->previousVersionId,
                    static::buildCopyWriteFields((bool)$sourceNode->isContentUntrusted || $sourceSpace->isShared(), null),
                    (int)$targetFolderNode->id
                );
                $pendingCopies->add($driveCopyOfSource);
                $pendingTargetNames[(string)$sourceNode->name] = true;
            } catch (NotFoundException|BadRequestException $refusal) {
                $agentDriveSaveResult->refusedLines[] = $sourcePath->argument . ': ' . $refusal->getMessage();
            }
        }
        $this->copySourcesSideBySide($callProvenance, $pendingCopies, $targetMount, $targetSpace, $agentDriveSaveResult);
        if ($importedFileReferences->count() > 0) {
            $this->importFilesOfOtherSources($callProvenance, $importedFileReferences, $targetMount, $targetSpace, $targetFolderPath, $agentDriveSaveResult);
        }
        // the copies this call made are recorded above: their lines read as own material, as listFiles shows them later
        $this->markOwnMaterialOfCall($callProvenance, $agentDriveSaveResult->savedFiles);
        if ($targetMount->isOwnDrive && $agentDriveSaveResult->savedFiles->count() > 0) {
            $this->requestPullOfOwnWorkingCopyOfCall($callProvenance, $targetSpace);
        }
        return $agentDriveSaveResult;
    }

    /**
     * One file of a connected drive copied into our drive ({@see ExternalDriveAgentStoreService::copyItemIntoDrive()}:
     * the provider's download, the import; no intake of the connected drive's space) inside one of the host's write slots
     * ({@see CloudDriveAgentFileSinkService::acquireWriteSlot()}, `CloudDrive.settings.agentFileSink.maxConcurrentWrites`):
     * a background copy of ddd-agents runs several slices of files side by side, each in a process of its own, and the
     * slots keep all of them together within the drive service's write budget. Without a slot limit the copy runs
     * without a slot; nothing waits for the scan (our scan after the call, or the provider's verdict).
     *
     * @throws NotFoundException|BadRequestException
     */
    protected function copyExternalItemIntoDriveInWriteSlot(
        AgentToolCallProvenance $callProvenance,
        AgentDrivePath $sourcePath,
        DriveSpace $targetSpace,
        string $targetFolderPath,
        AgentDriveMount $targetMount
    ): DriveImportResult {
        $cloudDriveAgentFileSinkService = $this->getCloudDriveAgentFileSinkService();
        $driveAgentFileSinkWriteSlot = $cloudDriveAgentFileSinkService->acquireWriteSlot();
        try {
            return $this->getExternalDriveAgentStoreService()->copyItemIntoDrive(
                $callProvenance,
                $sourcePath,
                $targetSpace,
                $targetFolderPath,
                $targetMount->getEffectiveWriteMode() === AgentDriveMount::MODE_WRITE_WITH_CONSENT
            );
        } finally {
            $cloudDriveAgentFileSinkService->releaseWriteSlot($driveAgentFileSinkWriteSlot);
        }
    }

    /**
     * Sends the checked Drive→Drive copies of a batch side by side and adds their results: a saved file and its
     * record of file changes for each written copy, a refused line for a conflict or a refusal of the service. At most
     * as many copies run at once as {@see getMaxSideBySideCopies()} and the host's write slots allow
     * ({@see CloudDriveAgentFileSinkService::acquireWriteSlot()}: one slot waited for, further free ones taken without
     * waiting); without a slot limit {@see getMaxSideBySideCopies()}. The versions of the records are read in one call. A failure that is no
     * refusal (the service unavailable) is thrown after the copies that went through are recorded.
     *
     * @throws Throwable the first failure of a copy that is no refusal
     */
    protected function copySourcesSideBySide(
        AgentToolCallProvenance $callProvenance,
        DriveCopiesOfSources $driveCopiesOfSources,
        AgentDriveMount $targetMount,
        DriveSpace $targetSpace,
        AgentDriveSaveResult $agentDriveSaveResult
    ): void {
        if ($driveCopiesOfSources->count() === 0) {
            return;
        }
        $driveServiceCalls = new DriveServiceCalls();
        foreach ($driveCopiesOfSources->getElements() as $driveCopyOfSource) {
            $driveServiceCalls->add($driveCopyOfSource->driveServiceCall);
        }
        $cloudDriveAgentFileSinkService = $this->getCloudDriveAgentFileSinkService();
        $heldWriteSlots = [];
        try {
            $firstWriteSlot = $cloudDriveAgentFileSinkService->acquireWriteSlot();
            if ($firstWriteSlot !== null) {
                $heldWriteSlots[] = $firstWriteSlot;
                $wantedSlotCount = min($this->getMaxSideBySideCopies(), $driveCopiesOfSources->count());
                while (count($heldWriteSlots) < $wantedSlotCount && ($freeWriteSlot = $cloudDriveAgentFileSinkService->acquireFreeWriteSlot()) !== null) {
                    $heldWriteSlots[] = $freeWriteSlot;
                }
            }
            $maxConcurrentCopies = $heldWriteSlots !== [] || $cloudDriveAgentFileSinkService->isWriteSlotLimitActive()
                ? max(1, count($heldWriteSlots))
                : $this->getMaxSideBySideCopies();
            $this->getAgentDriveServiceCallsService()->getDriveServiceClient()->requestJsonSideBySide($driveServiceCalls, $maxConcurrentCopies);
        } finally {
            foreach ($heldWriteSlots as $heldWriteSlot) {
                $cloudDriveAgentFileSinkService->releaseWriteSlot($heldWriteSlot);
            }
        }

        $versionIds = [];
        foreach ($driveCopiesOfSources->getElements() as $driveCopyOfSource) {
            $versionIds[] = (int)$driveCopyOfSource->sourceNode->currentVersionId;
            $writtenNode = $driveCopyOfSource->driveServiceCall->response !== null ? AgentDriveServiceCallsService::readWriteAnswer($driveCopyOfSource->driveServiceCall->response)->driveNode : null;
            if ($writtenNode?->latestVersionId !== null) {
                $versionIds[] = (int)$writtenNode->latestVersionId;
            }
        }
        $versionsById = [];
        foreach ($this->getDriveVersionsService()->findVersionsByIds(array_values(array_unique($versionIds)))->getElements() as $driveFileVersion) {
            $versionsById[(int)$driveFileVersion->id] = $driveFileVersion;
        }

        $firstUnexpectedFailure = null;
        foreach ($driveCopiesOfSources->getElements() as $driveCopyOfSource) {
            $sourcePath = $driveCopyOfSource->sourcePath;
            $driveServiceCall = $driveCopyOfSource->driveServiceCall;
            if ($driveServiceCall->failure !== null) {
                if ($driveServiceCall->failure instanceof NotFoundException || $driveServiceCall->failure instanceof BadRequestException) {
                    $agentDriveSaveResult->refusedLines[] = $sourcePath->argument . ': ' . $driveServiceCall->failure->getMessage();
                } else {
                    $firstUnexpectedFailure ??= $driveServiceCall->failure;
                }
                continue;
            }
            $driveNodeWriteAnswer = AgentDriveServiceCallsService::readWriteAnswer($driveServiceCall->response);
            $savedNode = $driveNodeWriteAnswer->driveNode;
            if ($driveNodeWriteAnswer->isConflict || $savedNode === null) {
                $agentDriveSaveResult->refusedLines[] = $sourcePath->argument . ': ' . ($driveNodeWriteAnswer->conflictReason ?? 'not written');
                continue;
            }
            $agentDriveFile = $this->buildAgentDriveFile($targetMount, $savedNode);
            $agentDriveSaveResult->savedFiles->add($agentDriveFile);
            $writtenVersionId = $savedNode->latestVersionId !== null ? (int)$savedNode->latestVersionId : null;
            $writtenVersion = $writtenVersionId !== null && $writtenVersionId !== $driveCopyOfSource->previousVersionId ? ($versionsById[$writtenVersionId] ?? null) : null;
            $this->recordSavedFile(
                $callProvenance,
                $targetMount,
                $savedNode,
                $writtenVersion,
                $driveCopyOfSource->previousVersionId,
                $driveCopyOfSource->sourceNode,
                $versionsById[(int)$driveCopyOfSource->sourceNode->currentVersionId] ?? null
            );
        }
        if ($firstUnexpectedFailure !== null) {
            throw $firstUnexpectedFailure;
        }
    }

    /**
     * The most Drive→Drive copies of one `copyFiles` sent side by side (`CloudDrive.settings.agentCopies.maxSideBySideCopies`,
     * default {@see DEFAULT_SIDE_BY_SIDE_COPIES}, 1 to {@see MAX_SIDE_BY_SIDE_COPIES})
     */
    public function getMaxSideBySideCopies(): int
    {
        $agentCopiesSettings = Config::get('CloudDrive.settings.agentCopies');
        $maxSideBySideCopies = is_array($agentCopiesSettings) ? ($agentCopiesSettings['maxSideBySideCopies'] ?? null) : null;
        return max(1, min(static::MAX_SIDE_BY_SIDE_COPIES, (int)($maxSideBySideCopies ?? static::DEFAULT_SIDE_BY_SIDE_COPIES)));
    }

    protected function getCloudDriveAgentFileSinkService(): CloudDriveAgentFileSinkService
    {
        /** @var CloudDriveAgentFileSinkService $cloudDriveAgentFileSinkService */
        $cloudDriveAgentFileSinkService = DDDService::instance()->getService(CloudDriveAgentFileSinkService::class);
        return $cloudDriveAgentFileSinkService;
    }

    /**
     * Marks the working copy of the call's sandbox (its key, else the own drive's newest) for a pull
     * ({@see DriveWorkingCopiesService::requestPull()}), so the shell sees the files this call wrote into the own drive
     * in the same turn. Creates no working copy; a failure is logged, never fails the copy (the next turn pulls).
     */
    protected function requestPullOfOwnWorkingCopyOfCall(AgentToolCallProvenance $callProvenance, DriveSpace $ownDriveSpace): void
    {
        $driveWorkingCopiesService = $this->getDriveWorkingCopiesService();
        try {
            $workingCopyKey = $this->getDriveSpaceMountResolverService()->findWorkingCopyKeyOfCall($callProvenance);
            $driveWorkingCopy = $workingCopyKey !== null ? $driveWorkingCopiesService->findWorkingCopy($ownDriveSpace, $workingCopyKey) : null;
            $driveWorkingCopy ??= $driveWorkingCopiesService->findNewestWorkingCopy($ownDriveSpace);
            if ($driveWorkingCopy instanceof DriveWorkingCopy) {
                $driveWorkingCopiesService->requestPull($driveWorkingCopy);
            }
        } catch (Throwable $throwable) {
            DDDService::instance()->getLogger()->warning('[CloudDrive] pull mark after a copy not set', ['driveSpaceId' => $ownDriveSpace->id ?? null, 'reason' => $throwable->getMessage()]);
        }
    }

    /**
     * The file reference of a source argument that names a file of another file source (`media/901`): resolved by
     * the agent's file source adapter, so its mount is not one of this store.
     */
    /** @var float Seconds between two looks at a blob that waits for its virus check */
    public const float RELEASE_POLL_SECONDS = 0.5;

    /** @var float Seconds a transfer waits for the virus check of a file saved just now (as an upload does) */
    public const float TRANSFER_SCAN_WAIT_SECONDS = 20.0;

    public function handlesTransferInto(AgentDriveMount $agentDriveMount): bool
    {
        return ExternalDriveAgentStoreService::isExternalMount($agentDriveMount);
    }

    public function transferIntoMount(AgentToolCallProvenance $callProvenance, AgentFileTransferPlan $agentFileTransferPlan): AgentDriveSaveResult
    {
        return $this->getExternalDriveAgentStoreService()->transferIntoMount($callProvenance, $agentFileTransferPlan, $this);
    }

    /**
     * An empty folder of a copied folder in one of OUR spaces (the copy's write right on the space, as
     * {@see saveDriveFiles()}); an external mount makes its empty folders in its own gated step
     * ({@see ExternalDriveAgentStoreService::transferIntoMount()})
     */
    public function ensureDriveFolder(AgentToolCallProvenance $callProvenance, AgentDriveMount $targetMount, string $folderPath): string
    {
        if (ExternalDriveAgentStoreService::isExternalMount($targetMount)) {
            throw new BadRequestException('An external drive makes its folders in its own copy step.');
        }
        $targetSpace = $this->getDriveSpacesService()->requireSpaceWithRight((int)$targetMount->spaceKey, DriveScopeGrant::RIGHT_WRITE);
        $folderNode = $this->getDriveNodesService()->findOrCreateFolderPath($targetSpace, $folderPath);
        return $targetMount->getPathPrefix() . $this->getDriveNodesService()->buildPath($folderNode);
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
            throw new NotFoundException(static::appendNumberedFileHint(static::MESSAGE_NO_FILE_OF_THE_DRIVE, $sourcePath->argument));
        }
        // a file saved just now waits for its virus check: the copy waits as long as an upload does, then says so
        // (D5: the blob facts of the newest version, polled)
        $latestVersionId = (int)$sourceNode->latestVersionId;
        $agentDriveServiceCallsService = $this->getAgentDriveServiceCallsService();
        $scanWaitEndsAt = microtime(true) + static::TRANSFER_SCAN_WAIT_SECONDS;
        $versionState = $agentDriveServiceCallsService->findVersionStates([$latestVersionId], (int)$sourceNode->driveSpaceId)[$latestVersionId] ?? null;
        while ($versionState !== null
            && !in_array((string)$versionState->blobState, [DriveBlob::STATE_RELEASED, DriveBlob::STATE_BLOCKED], true)
            && microtime(true) + static::RELEASE_POLL_SECONDS < $scanWaitEndsAt
        ) {
            usleep((int)(static::RELEASE_POLL_SECONDS * 1000000));
            $versionState = $agentDriveServiceCallsService->findVersionStates([$latestVersionId], (int)$sourceNode->driveSpaceId)[$latestVersionId] ?? null;
        }
        if ($versionState === null || (string)$versionState->blobState === DriveBlob::STATE_BLOCKED) {
            throw new BadRequestException('its content is blocked or missing');
        }
        if ((string)$versionState->blobState !== DriveBlob::STATE_RELEASED) {
            throw new BadRequestException('its virus check is still running: copy it again in a minute');
        }
        return DriveTransferSource::ofVersionState((string)$sourceNode->name, (int)$sourceNode->id, $versionState);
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
            // D1: the newest two versions of the node (newest first): the written one and the one before it
            $newestVersions = array_values($driveVersionsService->findVersionsOfNode($importedNode, 2)->getElements());
            $writtenVersion = $newestVersions[0] ?? null;
            $previousVersion = $newestVersions[1] ?? null;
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
        // a saved, uncommitted change of the own drive is committed first: one flush and one read of the entries
        $this->commitUncommittedSources($callProvenance, [$agentDrivePath]);
        $driveNode = $this->findNodeOfPath($driveSpace, $agentDrivePath);
        if ($driveNode === null) {
            throw new NotFoundException(static::appendNumberedFileHint(sprintf('%s does not exist. Check the path with listFiles.', $agentDrivePath->getWorkspacePath()), $agentDrivePath->argument));
        }
        $agentDriveMount = $this->requireMountOfNodeOfCall($callProvenance, $agentDrivePath, $driveNode);
        if (!$driveNode->isFile()) {
            throw new NotFoundException(sprintf('%s is a folder; name a file in it (listFiles shows them).', $agentDrivePath->getWorkspacePath()));
        }
        $workspacePath = $agentDriveMount->getPathPrefix() . $this->getDriveNodesService()->buildPath($driveNode);
        if ($driveNode->currentVersionId === null) {
            throw new NotFoundException(sprintf('%s has no released content yet (its virus check is still running, or it was blocked).', $workspacePath));
        }
        $isCurrentTheNewest = (int)$driveNode->currentVersionId === (int)($driveNode->latestVersionId ?? $driveNode->currentVersionId);
        if ($isCurrentTheNewest && $driveNode->sizeBytes !== null && (int)$driveNode->sizeBytes > $maxBytes) {
            throw new BadRequestException(sprintf(
                '%s has %d MB; the agent reads documents up to %d MB.',
                $workspacePath,
                (int)ceil((int)$driveNode->sizeBytes / 1_048_576),
                intdiv($maxBytes, 1_048_576)
            ));
        }
        // D4: the released bytes under the caller's read right, recorded as read by the agent
        $contentBytes = $this->getAgentDriveServiceCallsService()->readNodeBytes((int)$driveNode->id, (int)$driveNode->currentVersionId, $maxBytes, true);
        if (strlen($contentBytes) > $maxBytes) {
            throw new BadRequestException(sprintf('%s is larger than the agent reads (%d MB).', $workspacePath, intdiv($maxBytes, 1_048_576)));
        }
        $agentDriveFileContent = AgentDriveFileContent::fromBytes($contentBytes, (string)$driveNode->name, $driveNode->contentType);
        $agentDriveFileContent->reference = $driveNode->buildReference();
        $agentDriveFileContent->workspacePath = $workspacePath;
        return $agentDriveFileContent;
    }

    /**
     * The cards of drive references (`drive/<id>`) in one call (C16 through
     * {@see DriveContentGrantsService::findFileCards()}): readable, live nodes only, at most 100. A connected drive's
     * references (`external/<id>`) are answered by {@see ExternalDriveAdminService::findFileCards()} for the signed-in
     * account, in the agent space `$widgetSelfHydrationKey` names: the same cards the owner's chat reads, so a caller
     * (`showFiles`) learns before it writes a card whether the owner will see its files. In the order asked.
     */
    public function findFileCards(array $references, ?int $widgetSelfHydrationKey): AgentDriveFiles
    {
        $agentDriveFiles = new AgentDriveFiles();
        $references = array_values(array_unique(array_map(static fn (mixed $reference): string => trim((string)$reference), $references)));
        $driveReferences = array_values(preg_grep('#^drive/\d+$#', $references) ?: []);
        $driveFileCards = $driveReferences !== []
            ? $this->getDriveContentGrantsService()->findFileCards(array_slice($driveReferences, 0, 100))
            : null;
        $externalReferences = array_values(preg_grep(DriveFileCards::EXTERNAL_REFERENCE_PATTERN, $references) ?: []);
        $authAccountId = AuthService::instance()->getAccount()?->id;
        $externalDriveFileCards = $externalReferences !== [] && $authAccountId !== null
            ? $this->getExternalDriveAdminService()->findFileCards($externalReferences, (int)$authAccountId, $widgetSelfHydrationKey)
            : null;
        foreach (DriveFileCards::fromCardSetsInOrderOfReferences($references, $driveFileCards, $externalDriveFileCards)->getElements() as $driveFileCard) {
            $agentDriveFile = $this->buildAgentDriveFileOfCard($driveFileCard);
            $agentDriveFiles->add($agentDriveFile);
        }
        return $agentDriveFiles;
    }

    protected function getExternalDriveAdminService(): ExternalDriveAdminService
    {
        /** @var ExternalDriveAdminService $externalDriveAdminService */
        $externalDriveAdminService = DDDService::instance()->getService(ExternalDriveAdminService::class);
        return $externalDriveAdminService;
    }

    /** One file of a card (C16): its facts, the path in its space, the link into the host's drive screen */
    public function buildAgentDriveFileOfCard(DriveFileCard $driveFileCard): AgentDriveFile
    {
        $agentDriveFile = new AgentDriveFile();
        $agentDriveFile->storeName = self::STORE_NAME;
        $agentDriveFile->reference = $driveFileCard->reference;
        $agentDriveFile->path = ltrim($driveFileCard->path, '/');
        $agentDriveFile->name = $driveFileCard->name;
        $agentDriveFile->isFolder = $driveFileCard->isFolder;
        $agentDriveFile->sizeBytes = $driveFileCard->isFolder ? null : $driveFileCard->sizeBytes;
        $agentDriveFile->contentType = $driveFileCard->contentType;
        $agentDriveFile->modifiedAt = $driveFileCard->modifiedAt;
        $agentDriveFile->versionNumber = $driveFileCard->versionNumber;
        $agentDriveFile->childCount = $driveFileCard->isFolder ? $driveFileCard->childCount : null;
        $agentDriveFile->state = $driveFileCard->state;
        // a connected drive's file opens at its provider (the card of our drive: the host's drive screen)
        $openLink = $driveFileCard->adminLink ?? $driveFileCard->providerOpenLink;
        if ($openLink !== null && method_exists($agentDriveFile, 'setOpenLinkIfSafe')) {
            $agentDriveFile->setOpenLinkIfSafe($openLink);
        }
        return $agentDriveFile;
    }

    /** The node a resolved path or reference names in the space, live only */
    public function findNodeOfPath(DriveSpace $driveSpace, AgentDrivePath $agentDrivePath): ?DriveNode
    {
        if ($agentDrivePath->reference !== null) {
            return $this->findNodeOfReference($agentDrivePath->reference);
        }
        return $this->getDriveNodesService()->findNodeByPath($driveSpace, $agentDrivePath->pathInMount);
    }

    /**
     * The live node a reference (`drive/<id>`) names, in any space the caller may read; null for an unknown, trashed or
     * unreadable node and for anything that is no reference of the drive
     */
    public function findNodeOfReference(string $reference): ?DriveNode
    {
        if (preg_match('#^drive/(\d+)$#', $reference, $referenceMatches) !== 1) {
            return null;
        }
        $driveNode = $this->getDriveNodesService()->findNodeDetails((int)$referenceMatches[1])?->driveNode;
        return $driveNode instanceof DriveNode && !$driveNode->isTrashed() ? $driveNode : null;
    }

    /** One file or folder for the model and the cards: workspace path, facts, state */
    public function buildAgentDriveFile(AgentDriveMount $agentDriveMount, DriveNode $driveNode, ?string $folderPath = null): AgentDriveFile
    {
        $pathInSpace = $folderPath === null ? $this->getDriveNodesService()->buildPath($driveNode) : null;
        $path = $folderPath !== null
            ? ($folderPath !== '' ? $folderPath . '/' : '') . $driveNode->name
            : $agentDriveMount->getPathPrefix() . $pathInSpace;
        return $this->buildAgentDriveFileWithPaths($agentDriveMount, $driveNode, $path, $pathInSpace);
    }

    /**
     * {@see buildAgentDriveFile()} of a node whose path inside its space the caller knows (a search hit's breadcrumb, a
     * listed folder's entry): no read of the node for its path, neither for the workspace path nor for the card's link
     */
    public function buildAgentDriveFileAtPathInSpace(AgentDriveMount $agentDriveMount, DriveNode $driveNode, string $pathInSpace): AgentDriveFile
    {
        $pathInSpace = trim($pathInSpace, '/');
        return $this->buildAgentDriveFileWithPaths($agentDriveMount, $driveNode, $agentDriveMount->getPathPrefix() . $pathInSpace, $pathInSpace);
    }

    /**
     * The file of {@see buildAgentDriveFile()} with its workspace path given; `$pathInSpace` (the path inside the space,
     * for the card's link) null = read when the link needs it
     */
    protected function buildAgentDriveFileWithPaths(AgentDriveMount $agentDriveMount, DriveNode $driveNode, string $path, ?string $pathInSpace): AgentDriveFile
    {
        $agentDriveFile = new AgentDriveFile();
        $agentDriveFile->storeName = self::STORE_NAME;
        $agentDriveFile->reference = $driveNode->buildReference();
        $agentDriveFile->path = $path;
        $agentDriveFile->name = (string)$driveNode->name;
        $agentDriveFile->isFolder = $driveNode->isFolder();
        $agentDriveFile->sizeBytes = $driveNode->isFile() ? $driveNode->sizeBytes : null;
        $agentDriveFile->contentType = $driveNode->contentType;
        $agentDriveFile->modifiedAt = $driveNode->getLastEditTime();
        $agentDriveFile->versionNumber = $driveNode->versionNumber;
        $agentDriveFile->childCount = $driveNode->isFolder() ? (int)$driveNode->childCount : null;
        $agentDriveFile->description = $driveNode->description;
        $agentDriveFile->tags = $driveNode->getTagList();
        $agentDriveFile->state = $this->findAgentDriveFileStateOfNode($driveNode);
        $this->applyScanLimitState($agentDriveFile, $driveNode);
        if ($pathInSpace !== null) {
            $this->applyOpenLinkAtPathInSpace($agentDriveFile, $driveNode, $pathInSpace);
        } else {
            $this->applyOpenLink($agentDriveFile, $driveNode);
        }
        return $agentDriveFile;
    }

    /**
     * A newest version above the service's scan limit (still waiting for its scan, or blocked by it) reads
     * `above the scan limit` with the sentence of {@see DriveScanLimitBreach}: it stays locked and the owner keeps the
     * version before, known from the size at once. Needs ddd-agents with `AgentDriveFile::STATE_ABOVE_SCAN_LIMIT`; without
     * it, or without a known limit, the state stays as it was.
     */
    protected function applyScanLimitState(AgentDriveFile $agentDriveFile, DriveNode $driveNode): void
    {
        if (!defined(AgentDriveFile::class . '::STATE_ABOVE_SCAN_LIMIT') || !static::hasUnreleasedNewestVersion($driveNode)
            || !in_array($agentDriveFile->state, [AgentDriveFile::STATE_PENDING_SCAN, AgentDriveFile::STATE_BLOCKED], true)) {
            return;
        }
        /** @var DriveServiceSettingsService $driveServiceSettingsService */
        $driveServiceSettingsService = DDDService::instance()->getService(DriveServiceSettingsService::class);
        $maxScannableFileBytes = $driveServiceSettingsService->findMaxScannableFileBytes();
        if ($maxScannableFileBytes === null || (int)$driveNode->sizeBytes <= $maxScannableFileBytes) {
            return;
        }
        $previousVersionNumber = $driveNode->currentVersionId !== null && $driveNode->versionNumber !== null ? (int)$driveNode->versionNumber - 1 : null;
        $driveScanLimitBreach = $driveServiceSettingsService->findScanLimitBreach((int)$driveNode->sizeBytes, $this->getDriveNodesService()->buildPath($driveNode), $previousVersionNumber);
        if ($driveScanLimitBreach === null) {
            return;
        }
        $agentDriveFile->state = (string)constant(AgentDriveFile::class . '::STATE_ABOVE_SCAN_LIMIT');
        if (property_exists($agentDriveFile, 'stateNote')) {
            $agentDriveFile->stateNote = $driveScanLimitBreach->buildText();
        }
    }

    /**
     * Marks the agent's OWN material among listed files: a file `written by a third party` that the conversation of the
     * call downloaded or added itself reads `your web download of this conversation (content from the web)` (a web
     * download) or `yours, made in this conversation (content written by a third party)`, so the agent sees both who
     * fetched it and that its content stays untrusted. Without such a file nothing is read; the record of the
     * conversation's file changes is read once for the whole page
     * ({@see CloudDriveAgentFileChangesService::findOwnMaterialSourcesOfConversationOfCall()}).
     */
    public function markOwnMaterialOfCall(AgentToolCallProvenance $callProvenance, AgentDriveFiles $agentDriveFiles): void
    {
        $thirdPartyFilesByNodeId = [];
        foreach ($agentDriveFiles->getElements() as $agentDriveFile) {
            $driveNodeId = static::findNodeIdOfReference($agentDriveFile->reference);
            if ($agentDriveFile->isFolder || $agentDriveFile->state !== static::WRITTEN_BY_THIRD_PARTY_STATE || $driveNodeId === null) {
                continue;
            }
            $thirdPartyFilesByNodeId[$driveNodeId][] = $agentDriveFile;
        }
        if ($thirdPartyFilesByNodeId === []) {
            return;
        }
        $ownMaterialSourcesByNodeId = $this->findOwnMaterialSourcesOfCall($callProvenance);
        foreach ($thirdPartyFilesByNodeId as $driveNodeId => $agentDriveFilesOfNode) {
            if (!array_key_exists($driveNodeId, $ownMaterialSourcesByNodeId)) {
                continue;
            }
            $ownMaterialState = static::buildOwnMaterialState($ownMaterialSourcesByNodeId[$driveNodeId]);
            foreach ($agentDriveFilesOfNode as $agentDriveFile) {
                $agentDriveFile->state = $ownMaterialState;
            }
        }
    }

    /**
     * The nodes the conversation of the call made itself, node id → source of the change; empty where the installed
     * agents package keeps no record of file changes.
     *
     * @return array<int, string|null>
     */
    protected function findOwnMaterialSourcesOfCall(AgentToolCallProvenance $callProvenance): array
    {
        if (!CloudDriveAgentFileChangesService::isAvailable()) {
            return [];
        }
        /** @var CloudDriveAgentFileChangesService $cloudDriveAgentFileChangesService */
        $cloudDriveAgentFileChangesService = DDDService::instance()->getService(CloudDriveAgentFileChangesService::class);
        return $cloudDriveAgentFileChangesService->findOwnMaterialSourcesOfConversationOfCall($callProvenance);
    }

    /**
     * The state of a file the conversation made whose content came from a third party: a web download (source `WEB`) or
     * other own material; the agents package's constant where it names one (ddd-agents 0.50.0), else the same text.
     */
    public static function buildOwnMaterialState(?string $changeSource): string
    {
        if ($changeSource === static::WEB_CHANGE_SOURCE) {
            return defined(AgentDriveFile::class . '::STATE_OWN_WEB_DOWNLOAD') ? (string)constant(AgentDriveFile::class . '::STATE_OWN_WEB_DOWNLOAD') : static::OWN_WEB_DOWNLOAD_STATE;
        }
        return defined(AgentDriveFile::class . '::STATE_OWN_THIRD_PARTY_CONTENT') ? (string)constant(AgentDriveFile::class . '::STATE_OWN_THIRD_PARTY_CONTENT') : static::OWN_THIRD_PARTY_CONTENT_STATE;
    }

    /** The node id of an own-store reference (`drive/812`: 812); null for any other reference */
    public static function findNodeIdOfReference(string $reference): ?int
    {
        return preg_match('#^drive/(\d+)$#', $reference, $referenceMatch) === 1 ? (int)$referenceMatch[1] : null;
    }

    /**
     * The state the agent reads for a node ({@see AgentDriveFile::$state}): a newest version that is not the current one
     * is `pending scan`, `blocked` (refused by the type policy or above the scanner's limit) or `quarantined` (the
     * malware scan found something) by the scan status of its blob; otherwise content of a third party is
     * `written by a third party`; null for a plain file and a folder. With a ddd-agents before 0.40.0 (no `STATE_*`
     * constants on {@see AgentDriveFile}) every unreleased newest version stays `pending scan` and the service is not asked.
     */
    protected function findAgentDriveFileStateOfNode(DriveNode $driveNode): ?string
    {
        $hasUnreleasedNewestVersion = static::hasUnreleasedNewestVersion($driveNode);
        if (!static::hasAgentDriveFileStateConstants()) {
            if ($hasUnreleasedNewestVersion) {
                return 'pending scan';
            }
            return $driveNode->isContentUntrusted ? 'written by a third party' : null;
        }
        if ($hasUnreleasedNewestVersion) {
            return static::mapScanStatusToAgentDriveFileState($this->findScanStatusOfNewestVersion($driveNode));
        }
        return $driveNode->isContentUntrusted ? AgentDriveFile::STATE_WRITTEN_BY_THIRD_PARTY : null;
    }

    /** Whether the installed ddd-agents names the drive file states as constants (`AgentDriveFile::STATE_*`, 0.40.0) */
    protected static function hasAgentDriveFileStateConstants(): bool
    {
        return defined(AgentDriveFile::class . '::STATE_BLOCKED');
    }

    /** A file whose newest version is not its current one: it waits for its scan, or the scan refused it */
    protected static function hasUnreleasedNewestVersion(DriveNode $driveNode): bool
    {
        return $driveNode->isFile() && $driveNode->latestVersionId !== null && $driveNode->currentVersionId !== $driveNode->latestVersionId;
    }

    /**
     * The agent's state of a newest version that is not released, by its scan status ({@see DriveBlob::findScanStatus()}):
     * INFECTED is quarantined, BLOCKED blocked; any other status, or none known (the lookup failed), stays
     * `pending scan` (a failed scan is run again, a purge removes the version). Needs the constants of ddd-agents 0.40.0.
     */
    protected static function mapScanStatusToAgentDriveFileState(?string $scanStatus): string
    {
        return match ($scanStatus) {
            DriveBlob::SCAN_STATUS_INFECTED => AgentDriveFile::STATE_QUARANTINED,
            DriveBlob::SCAN_STATUS_BLOCKED => AgentDriveFile::STATE_BLOCKED,
            default => AgentDriveFile::STATE_PENDING_SCAN,
        };
    }

    /**
     * The scan status of the node's newest version: from the page's prefetch when listed, else one D5 call; null when
     * the service does not answer it (the caller keeps `pending scan`)
     */
    protected function findScanStatusOfNewestVersion(DriveNode $driveNode): ?string
    {
        $latestVersionId = (int)$driveNode->latestVersionId;
        if (array_key_exists($latestVersionId, $this->prefetchedScanStatusesByVersionId)) {
            return $this->prefetchedScanStatusesByVersionId[$latestVersionId];
        }
        return $this->findScanStatusesOfVersionIds((int)$driveNode->driveSpaceId, [$latestVersionId])[$latestVersionId] ?? null;
    }

    /**
     * Reads the scan statuses of the unreleased newest versions among the nodes in one D5 call, for the listing that
     * builds their files next; nothing without the state constants or without such a version
     *
     * @param DriveNode[] $driveNodes
     */
    protected function prefetchScanStatusesOfNewestVersions(int $driveSpaceId, array $driveNodes): void
    {
        $this->prefetchedScanStatusesByVersionId = [];
        if (!static::hasAgentDriveFileStateConstants()) {
            return;
        }
        $latestVersionIds = [];
        foreach ($driveNodes as $driveNode) {
            if (static::hasUnreleasedNewestVersion($driveNode)) {
                $latestVersionIds[] = (int)$driveNode->latestVersionId;
            }
        }
        if ($latestVersionIds === []) {
            return;
        }
        $scanStatusesByVersionId = $this->findScanStatusesOfVersionIds($driveSpaceId, $latestVersionIds);
        foreach ($latestVersionIds as $latestVersionId) {
            $this->prefetchedScanStatusesByVersionId[$latestVersionId] = $scanStatusesByVersionId[$latestVersionId] ?? null;
        }
    }

    /**
     * The scan statuses of versions by id (D5, under the caller's rights); a version the service does not answer is
     * missing, a refused or failed call (any status, the service unreachable) answers nothing (a state line is no reason
     * to fail a listing)
     *
     * @param int[] $driveFileVersionIds
     * @return array<int, string> scan status by version id
     */
    protected function findScanStatusesOfVersionIds(int $driveSpaceId, array $driveFileVersionIds): array
    {
        try {
            $versionStatesById = $this->getAgentDriveServiceCallsService()->findVersionStates($driveFileVersionIds, $driveSpaceId > 0 ? $driveSpaceId : null);
        } catch (Exception $lookupRefusal) {
            DDDService::instance()->getLogger()->info('[CloudDrive] the scan states of unreleased versions were not read', ['reason' => $lookupRefusal->getMessage()]);
            return [];
        }
        $scanStatusesByVersionId = [];
        foreach ($versionStatesById as $versionId => $versionState) {
            if (!isset($versionState->blobState)) {
                continue;
            }
            $driveBlob = new DriveBlob();
            $driveBlob->state = (string)$versionState->blobState;
            $driveBlob->stateReasonCode = isset($versionState->blobStateReasonCode) ? (string)$versionState->blobStateReasonCode : null;
            $scanStatusesByVersionId[(int)$versionId] = $driveBlob->findScanStatus();
        }
        return $scanStatusesByVersionId;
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
        if ($this->getDriveHostUrlsService()->getAdminLinkTemplate() === null) {
            return;
        }
        $agentDriveFile->setOpenLinkIfSafe($this->getDriveHostUrlsService()->buildAdminLinkOfNode($driveNode, $this->getDriveNodesService()->buildPath($driveNode)));
    }

    /** {@see applyOpenLink()} with the node's path inside its space known (no read of the node) */
    protected function applyOpenLinkAtPathInSpace(AgentDriveFile $agentDriveFile, DriveNode $driveNode, string $pathInSpace): void
    {
        if (!property_exists($agentDriveFile, 'openLink') || !method_exists($agentDriveFile, 'setOpenLinkIfSafe')) {
            return;
        }
        if ($this->getDriveHostUrlsService()->getAdminLinkTemplate() === null) {
            return;
        }
        $agentDriveFile->setOpenLinkIfSafe($this->getDriveHostUrlsService()->buildAdminLinkOfNode($driveNode, $pathInSpace));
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
     * The saved, uncommitted changes of the own-drive paths among `$agentDrivePaths` (paths, not references) are
     * committed first, so a card or a copy carries what the sandbox holds now: per working copy one flush of the live
     * sandbox ({@see DriveWorkingCopiesService::findCurrentEntries()}) and one commit of every named path with a saved
     * change, instead of one of each per path. The commit does not wait for the virus check of what it committed
     * (the drive's ingest runs after it); the file's state shows the check until it ends. Answers, by the path's
     * argument, why a path cannot be read or copied (its commit failed or left a conflict); a path without an answer can.
     *
     * @param AgentDrivePath[] $agentDrivePaths
     * @return array<string, string> the refusal of each path whose change could not be committed, by argument
     */
    protected function commitUncommittedSources(AgentToolCallProvenance $callProvenance, array $agentDrivePaths): array
    {
        $ownDrivePathsBySpaceKey = [];
        $ownDriveMountsBySpaceKey = [];
        foreach ($agentDrivePaths as $agentDrivePath) {
            if (!$agentDrivePath instanceof AgentDrivePath || $agentDrivePath->reference !== null) {
                continue;
            }
            try {
                $agentDriveMount = $this->requireMount($agentDrivePath);
            } catch (NotFoundException|BadRequestException|ForbiddenException) {
                continue;
            }
            if (!$agentDriveMount->isOwnDrive || ExternalDriveAgentStoreService::isExternalMount($agentDriveMount)) {
                continue;
            }
            $ownDrivePathsBySpaceKey[(string)$agentDriveMount->spaceKey][] = $agentDrivePath;
            $ownDriveMountsBySpaceKey[(string)$agentDriveMount->spaceKey] = $agentDriveMount;
        }
        $commitRefusalsByArgument = [];
        foreach ($ownDrivePathsBySpaceKey as $spaceKey => $ownDrivePaths) {
            $commitRefusalsByArgument += $this->commitUncommittedSourcesOfOwnDrive($callProvenance, $ownDriveMountsBySpaceKey[$spaceKey], $ownDrivePaths);
        }
        return $commitRefusalsByArgument;
    }

    /**
     * {@see commitUncommittedSources()} for the paths of one own drive: one flush, one commit of the paths with a saved
     * change.
     *
     * @param AgentDrivePath[] $ownDrivePaths
     * @return array<string, string> the refusal of each path whose change could not be committed, by argument
     */
    protected function commitUncommittedSourcesOfOwnDrive(AgentToolCallProvenance $callProvenance, AgentDriveMount $ownDriveMount, array $ownDrivePaths): array
    {
        $commitRefusalsByArgument = [];
        try {
            $ownDriveSpace = $this->requireSpaceOfMount($ownDriveMount);
            $driveWorkingCopiesService = $this->getDriveWorkingCopiesService();
            $driveWorkingCopy = $this->findOwnWorkingCopyOfCall($callProvenance, $ownDriveSpace);
            if ($driveWorkingCopy === null) {
                return [];
            }
            // the host flushes its live sandbox first: a change not yet saved becomes an entry
            $savedPaths = [];
            foreach ($driveWorkingCopiesService->findCurrentEntries($driveWorkingCopy)->getElements() as $driveWorkingCopyEntry) {
                $savedPaths[(string)$driveWorkingCopyEntry->path] = true;
            }
            $committedPaths = [];
            foreach ($ownDrivePaths as $ownDrivePath) {
                if (isset($savedPaths[$ownDrivePath->pathInMount])) {
                    $committedPaths[$ownDrivePath->pathInMount] = $ownDrivePath->pathInMount;
                }
            }
            if ($committedPaths === []) {
                return [];
            }
            $driveCommitResult = $driveWorkingCopiesService->commitChanges($driveWorkingCopy, 'committed before a copy', array_values($committedPaths));
            foreach ($ownDrivePaths as $ownDrivePath) {
                if (!isset($committedPaths[$ownDrivePath->pathInMount])) {
                    continue;
                }
                $commitFailureLine = static::findCommitFailureLineOfPath($driveCommitResult, $ownDrivePath->pathInMount);
                if ($commitFailureLine !== null) {
                    $commitRefusalsByArgument[$ownDrivePath->argument] = 'its saved change could not be committed first (' . $commitFailureLine . '): resolve it with commitDriveChanges, then copy';
                }
            }
        } catch (Throwable $throwable) {
            DDDService::instance()->getLogger()->warning('[CloudDrive] commit before a copy failed', ['paths' => count($ownDrivePaths), 'reason' => $throwable->getMessage()]);
            foreach ($ownDrivePaths as $ownDrivePath) {
                $commitRefusalsByArgument[$ownDrivePath->argument] = 'its saved change could not be committed first: ' . $throwable->getMessage();
            }
        }
        return $commitRefusalsByArgument;
    }

    /** Why the commit left one path uncommitted (its conflict or refusal), null when it committed it */
    public static function findCommitFailureLineOfPath(DriveCommitResult $driveCommitResult, string $path): ?string
    {
        $conflictedFile = $driveCommitResult->conflictedFiles?->findByPath($path);
        if ($conflictedFile !== null) {
            return $path . ': ' . ($conflictedFile->conflictReason ?? 'conflict');
        }
        foreach ($driveCommitResult->refusedLines as $refusedLine) {
            if (str_starts_with((string)$refusedLine, $path . ': ')) {
                return (string)$refusedLine;
            }
        }
        return null;
    }

    /**
     * A source of the own drive with a saved, uncommitted change is committed first, so the copy carries what the
     * sandbox holds now. Answers why the source cannot be copied (the commit failed or left a conflict), null when it can.
     *
     * @deprecated the drive tools commit all their sources at once with {@see commitUncommittedSources()} (one flush
     *     and one commit per call); kept for subclasses that call it, removed in the next major version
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

    /**
     * The mount a node of the call belongs to, the one resolution every drive tool uses (listFiles, readDocument,
     * findFiles `in`, copies): a path keeps its mount, a reference takes the mount of its node's space among the mounts
     * of the call ({@see findMountsOfCall()}), so a host store that mounts further drives resolves references into them.
     *
     * @throws NotFoundException when the referenced node lies in no mounted space
     */
    public function requireMountOfNodeOfCall(AgentToolCallProvenance $callProvenance, AgentDrivePath $agentDrivePath, DriveNode $driveNode): AgentDriveMount
    {
        return $this->requireMountOfNode($this->findMountsOfReference($callProvenance, $agentDrivePath), $agentDrivePath, $driveNode);
    }

    /** Whether the call runs on an eval case's scratch drive (shared spaces then are mounted read-only) */
    public function isScratchDriveCall(AgentToolCallProvenance $callProvenance): bool
    {
        return $this->findScratchDriveSpaceOfCall($callProvenance) !== null;
    }

    /**
     * The scratch drive of an eval case's workspace (K2 `evalScratch:<workspaceKey>` as SYSTEM, decision 11); null
     * outside an eval case
     */
    public function findScratchDriveSpaceOfCall(AgentToolCallProvenance $callProvenance): ?DriveSpace
    {
        $workspaceKey = (string)($callProvenance->workspaceKey ?? '');
        if ($workspaceKey === '') {
            return null;
        }
        return $this->getAgentDriveServiceCallsService()->findSpaceByKey(DriveSpaceMountResolverService::buildScratchSpaceKey($workspaceKey));
    }

    /** The live child of a folder by name (C6 on the folder's path), null when the name is free */
    public function findTargetChild(DriveSpace $targetSpace, DriveNode $targetFolderNode, string $name): ?DriveNode
    {
        $folderPath = $targetFolderNode->isRoot() ? '' : trim($this->getDriveNodesService()->buildPath($targetFolderNode), '/');
        $childNode = $this->getDriveNodesService()->findNodeByPath($targetSpace, ($folderPath !== '' ? $folderPath . '/' : '') . $name);
        return $childNode instanceof DriveNode && !$childNode->isTrashed() ? $childNode : null;
    }

    /**
     * The write fields of a copy (F7 `fileWrite`): origin COPY, third-party content kept as such. No working copy key:
     * the drive's change feed leaves out what a working copy wrote itself (its runner holds those files already), and
     * the sandbox never held a copy the drive wrote, so the copy must reach it through the feed
     * ({@see requestPullOfOwnWorkingCopyOfCall()}).
     *
     * @param bool $isContentUntrusted whether the copy keeps the source's third-party marking
     * @param string|null $workingCopyKey @deprecated ignored: a copy never carries a working copy key (pass null). Kept
     *     with the signature of 1.0.0, so callers and overrides keep working (an optional parameter would break an
     *     override that declares it required); removed in the next major version
     * @return array<string, mixed>
     */
    public static function buildCopyWriteFields(bool $isContentUntrusted, ?string $workingCopyKey): array
    {
        return [
            'origin' => DriveNode::ORIGIN_COPY,
            'isContentUntrusted' => $isContentUntrusted,
        ];
    }

    /**
     * The mounts of the call, read only for a reference (a path carries its mount). These mounts are built here, not by
     * ddd-agents' registry, so no outward-write decision is stored on them (`isOutwardWriteConsentRequired` null): a
     * write mode read from one asks for consent in a shared space. The store reads through them only; the write tools
     * take their target mount from the registry. One of two seams for a further drive
     * of the call: an override calls the parent and adds a mount built with {@see buildSpaceMountOfCall()}; the drive is
     * then read only when someone names a node of it by reference (`drive/<id>`), and unscoped searches (ddd-agents'
     * `findFiles` without `in`, `listFiles` at `drivespaces`, the mount list) never reach it. The right choice for a
     * person's own drive in a shared agent space, whose answers all members see. A drive that is listed and searched
     * goes in {@see addSpaceMountsOfCall()} instead; references resolve into those mounts from here as well.
     */
    protected function findMountsOfReference(AgentToolCallProvenance $callProvenance, AgentDrivePath $agentDrivePath): AgentDriveMounts
    {
        return $agentDrivePath->reference !== null ? $this->findMountsOfCall($callProvenance) : new AgentDriveMounts();
    }

    /**
     * A mount of a drive space. A shared space is outward-visible (`isOutwardVisible`) and keeps the mode it was granted:
     * ddd-agents decides through {@see AgentDriveMount::getEffectiveWriteMode()} whether a READ_WRITE write into it asks
     * the owner first (the setting `AI.drives.outwardWritesNeedConsent` and its hook, ddd-agents 0.27.2; not decided =
     * consent, and every older ddd-agents asks for consent there unconditionally). An explicit WRITE_WITH_CONSENT or
     * READ_ONLY stays as given.
     */
    protected function buildMount(DriveSpace $driveSpace, string $mountName, string $mode, ?string $audienceDescription): AgentDriveMount
    {
        $agentDriveMount = new AgentDriveMount();
        $agentDriveMount->storeName = self::STORE_NAME;
        $agentDriveMount->mountName = $mountName;
        $agentDriveMount->spaceKey = (string)$driveSpace->id;
        $agentDriveMount->title = $driveSpace->buildDisplayTitle();
        $agentDriveMount->mode = $mode;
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
        return $this->getDriveSpacesService()->requireSpaceWithRight((int)$agentDriveMount->spaceKey, DriveScopeGrant::RIGHT_READ);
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

    protected function getDriveHostUrlsService(): DriveHostUrlsService
    {
        /** @var DriveHostUrlsService $driveHostUrlsService */
        $driveHostUrlsService = DDDService::instance()->getService(DriveHostUrlsService::class);
        return $driveHostUrlsService;
    }

    /** The mounts and scan states of the last call belong to the previous scope: forgotten on a scope switch */
    public function resetStateForScopeChange(): void
    {
        $this->forgetStateOfCalls();
    }

    /** The mounts and scan states of the last call: forgotten before a new worker job (the messenger resets services after each message) and a new request of a long-running runtime */
    public function reset(): void
    {
        $this->forgetStateOfCalls();
    }

    /** Forgets the mounts and scan states remembered for the last call */
    protected function forgetStateOfCalls(): void
    {
        $this->prefetchedScanStatusesByVersionId = [];
        $this->lastMountsCallProvenance = null;
        $this->mountsOfLastCall = null;
    }
}
