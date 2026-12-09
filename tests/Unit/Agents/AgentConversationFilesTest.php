<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents;

use DDD\Domain\AI\Entities\Conversations\AIConversation;
use DDD\Domain\AI\Entities\Conversations\FileChanges\AgentConversationDownloadedFile;
use DDD\Domain\AI\Entities\Conversations\FileChanges\AgentConversationDownloadedFiles;
use DDD\Domain\AI\Entities\Conversations\FileChanges\AgentConversationFileOrigin;
use DDD\Domain\AI\Entities\Conversations\FileChanges\AgentConversationFileReference;
use DDD\Domain\AI\Entities\Conversations\FileChanges\AgentConversationFileReferences;
use DDD\Domain\AI\Entities\Conversations\FileChanges\AgentConversationFileState;
use DDD\Domain\AI\Entities\Conversations\FileChanges\AIConversationFileChange;
use DDD\Domain\AI\Entities\Conversations\FileChanges\AIConversationFileChangeDraft;
use DDD\Domain\AI\Entities\Conversations\Messages\Outcomes\ToolCallOutcome;
use DDD\Domain\AI\Entities\Conversations\Messages\Outcomes\ToolCallOutcomeIssue;
use DDD\Domain\AI\Entities\Conversations\Messages\Outcomes\ToolCallOutcomeTarget;
use DDD\Domain\AI\Entities\Drives\AgentDriveMount;
use DDD\Domain\AI\Services\Conversations\FileChanges\AgentConversationFilesRecorder;
use DDD\Domain\AI\Services\Conversations\FileChanges\AgentConversationFileStatesProvider;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItem;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveCommitResult;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveWorkingCopyEntry;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveWorkingCopyFile;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveWorkingCopyFiles;
use DDD\Domain\CloudDrive\Services\AI\ConversationFiles\CloudDriveAgentConversationFilesRecorderService;
use DDD\Domain\CloudDrive\Services\AI\ConversationFiles\CloudDriveAgentConversationFileStatesProviderService;
use DDD\Infrastructure\Base\DateTime\DateTime;
use DDD\Modules\CloudDrive\CloudDriveModule;
use DDD\Domain\CloudDrive\Entities\AI\Mounts\DriveChangedNode;
use DDD\Domain\CloudDrive\Entities\AI\Mounts\DriveChangedNodes;
use DDD\Presentation\Mcp\Client\CloudDrive\CloudDriveManagementMCPPackage;
use DDD\Presentation\Mcp\Client\CloudDrive\Dtos\DriveFilesOrganizeRequestDto;
use DDD\Tests\CloudDrive\Unit\Agents\Support\StubbedConversationFilesRecorderService;
use DDD\Tests\CloudDrive\Unit\Agents\Support\StubbedConversationFileStatesProviderService;
use PHPUnit\Framework\TestCase;

/**
 * The drive's part of the conversation view "what the agent does in the workspace": the recorder of downloaded
 * files (mount, space and node of each stored path, one write per slice), the scan states of a conversation's files
 * for the reader, and the outcomes of the drive's write tools
 */
class AgentConversationFilesTest extends TestCase
{
    // ---- registration ----

    public function testTheConversationFilesClassesRegisterOnlyBesideThePort(): void
    {
        self::assertSame(AgentConversationFilesRecorder::class, CloudDriveModule::AGENT_CONVERSATION_FILES_CLASS);
        foreach ([CloudDriveAgentConversationFilesRecorderService::class, CloudDriveAgentConversationFileStatesProviderService::class] as $className) {
            $requiredClassNames = [];
            foreach (CloudDriveModule::getNamespacesRequiringClasses() as $namespacePrefix => $requiredClassName) {
                if (str_starts_with($className, $namespacePrefix)) {
                    $requiredClassNames[] = $requiredClassName;
                }
            }
            self::assertContains(CloudDriveModule::AGENT_CONVERSATION_FILES_CLASS, $requiredClassNames, $className);
            self::assertContains(CloudDriveModule::AGENTS_PACKAGE_CLASS, $requiredClassNames, $className);
        }
        self::assertTrue(is_a(CloudDriveAgentConversationFilesRecorderService::class, AgentConversationFilesRecorder::class, true));
        self::assertTrue(is_a(CloudDriveAgentConversationFileStatesProviderService::class, AgentConversationFileStatesProvider::class, true));
    }

    // ---- the recorder of downloaded files ----

    public function testADownloadedFileBecomesADownloadedRowOfSourceWebWithoutDiff(): void
    {
        $origin = $this->buildOrigin();
        $downloadedFile = AgentConversationDownloadedFile::of('/web/example.com/logo.svg', 'logo', 812, 'image/svg+xml', 'ABCDEF', 'https://example.com/img/logo.svg');
        $driveNode = $this->buildNode(4711, 31, 9001);

        $fileChangeDraft = CloudDriveAgentConversationFilesRecorderService::buildDraftOfFile($origin, $downloadedFile, 'web/example.com/logo.svg', AIConversationFileChange::MOUNT_KIND_OWN_DRIVE, null, 31, $driveNode);

        self::assertSame(AIConversationFileChange::SOURCE_WEB, $fileChangeDraft->source);
        self::assertSame(AIConversationFileChange::CHANGE_DOWNLOADED, $fileChangeDraft->changeType);
        self::assertSame('web/example.com/logo.svg', $fileChangeDraft->path);
        self::assertSame(AIConversationFileChange::MOUNT_KIND_OWN_DRIVE, $fileChangeDraft->mountKind);
        self::assertNull($fileChangeDraft->mountName);
        self::assertSame(31, $fileChangeDraft->driveSpaceId);
        self::assertSame(4711, $fileChangeDraft->driveNodeId);
        self::assertSame(9001, $fileChangeDraft->driveFileVersionId);
        self::assertSame('https://example.com/img/logo.svg', $fileChangeDraft->sourceUrl, 'the file\'s own address wins over the slice\'s');
        self::assertSame(77, $fileChangeDraft->agentBackgroundJobId);
        self::assertSame('logo', $fileChangeDraft->fileRole);
        self::assertSame(812, $fileChangeDraft->sizeAfter);
        self::assertSame('abcdef', $fileChangeDraft->sha256After);
        self::assertSame('image/svg+xml', $fileChangeDraft->contentType);
        self::assertSame(AIConversationFileChange::DIFF_STATE_NONE, $fileChangeDraft->diffState);
    }

    public function testTheNodeFillsWhatTheDownloadDidNotSayAndTheSliceGivesItsAddress(): void
    {
        $origin = $this->buildOrigin();
        $downloadedFile = AgentConversationDownloadedFile::of('reports/page.md', 'pageText');
        $driveNode = $this->buildNode(15, 31, null);
        $driveNode->sizeBytes = 2048;
        $driveNode->sha256 = 'FFEE';
        $driveNode->contentType = 'text/markdown';

        $fileChangeDraft = CloudDriveAgentConversationFilesRecorderService::buildDraftOfFile($origin, $downloadedFile, 'reports/page.md', AIConversationFileChange::MOUNT_KIND_SHARED_DRIVE, 'library', null, $driveNode);

        self::assertSame('library', $fileChangeDraft->mountName);
        self::assertSame(AIConversationFileChange::MOUNT_KIND_SHARED_DRIVE, $fileChangeDraft->mountKind);
        self::assertSame(31, $fileChangeDraft->driveSpaceId, 'the node\'s space where the mount gave none');
        self::assertSame(15, $fileChangeDraft->driveNodeId);
        self::assertSame(2048, $fileChangeDraft->sizeAfter);
        self::assertSame('ffee', $fileChangeDraft->sha256After);
        self::assertSame('text/markdown', $fileChangeDraft->contentType);
        self::assertSame('https://example.com/start', $fileChangeDraft->sourceUrl);
    }

    public function testASliceIsOneWriteWithMountsResolvedOnceAndNodesOnlyWhereMissing(): void
    {
        $recorder = new StubbedConversationFilesRecorderService();
        $recorder->driveSpacesByMountKey = ['' => $this->buildSpace(31), 'library' => $this->buildSpace(12)];
        $recorder->driveNodesByPath = ['web/example.com/a.png' => $this->buildNode(101, 31, 501)];
        $downloadedFiles = new AgentConversationDownloadedFiles();
        $addedObject = AgentConversationDownloadedFile::of('web/example.com/a.png', 'image', 10);
        $downloadedFiles->add($addedObject);
        $knownNodeFile = AgentConversationDownloadedFile::of('web/example.com/b.css', 'stylesheet', 20);
        $knownNodeFile->driveNodeId = 102;
        $downloadedFiles->add($knownNodeFile);
        // the same path twice in a slice is one row
        $addedObject = AgentConversationDownloadedFile::of('/web/example.com/a.png', 'image', 10);
        $downloadedFiles->add($addedObject);
        $sharedFile = AgentConversationDownloadedFile::of('Brand/logo.svg', 'logo', 30);
        $sharedFile->mountName = 'library';
        $downloadedFiles->add($sharedFile);
        $addedObject = AgentConversationDownloadedFile::of('   ', 'image');
        $downloadedFiles->add($addedObject);

        $writtenRows = $recorder->recordDownloadedFiles($this->buildOrigin(), $downloadedFiles);

        self::assertSame(3, $writtenRows);
        self::assertCount(1, $recorder->writtenDraftSets, 'one write per slice');
        self::assertSame(['', 'library'], $recorder->mountLookups, 'each mount once');
        self::assertSame(['web/example.com/a.png', 'Brand/logo.svg'], $recorder->pathLookups, 'no lookup for a file that names its node');
        /** @var AIConversationFileChangeDraft[] $drafts */
        $drafts = array_values($recorder->writtenDraftSets[0]->getElements());
        self::assertSame([101, 102, null], array_map(static fn(AIConversationFileChangeDraft $draft): ?int => $draft->driveNodeId, $drafts));
        self::assertSame([31, 31, 12], array_map(static fn(AIConversationFileChangeDraft $draft): ?int => $draft->driveSpaceId, $drafts));
        self::assertSame(
            [AIConversationFileChange::MOUNT_KIND_OWN_DRIVE, AIConversationFileChange::MOUNT_KIND_OWN_DRIVE, AIConversationFileChange::MOUNT_KIND_SHARED_DRIVE],
            array_map(static fn(AIConversationFileChangeDraft $draft): ?string => $draft->mountKind, $drafts)
        );
    }

    public function testAFileWhoseSpaceCannotBeReadIsRecordedWithItsPathOnly(): void
    {
        $recorder = new StubbedConversationFilesRecorderService();
        $downloadedFiles = new AgentConversationDownloadedFiles();
        $addedObject = AgentConversationDownloadedFile::of('web/example.com/a.png', 'image', 10);
        $downloadedFiles->add($addedObject);

        self::assertSame(1, $recorder->recordDownloadedFiles($this->buildOrigin(), $downloadedFiles));
        self::assertSame([], $recorder->pathLookups);
        $draft = array_values($recorder->writtenDraftSets[0]->getElements())[0];
        self::assertNull($draft->driveSpaceId);
        self::assertNull($draft->driveNodeId);
        self::assertSame('web/example.com/a.png', $draft->path);
    }

    public function testNothingIsWrittenOutsideAConversationOrForAnEmptySlice(): void
    {
        $recorder = new StubbedConversationFilesRecorderService();
        $downloadedFiles = new AgentConversationDownloadedFiles();
        $addedObject = AgentConversationDownloadedFile::of('web/a.png');
        $downloadedFiles->add($addedObject);
        $origin = $this->buildOrigin();
        $origin->aiConversationId = null;

        self::assertSame(0, $recorder->recordDownloadedFiles($origin, $downloadedFiles));
        self::assertSame(0, $recorder->recordDownloadedFiles($this->buildOrigin(), new AgentConversationDownloadedFiles()));
        self::assertSame([], $recorder->writtenDraftSets);
    }

    public function testMountNamesOfTheOwnDriveAreNone(): void
    {
        self::assertNull(CloudDriveAgentConversationFilesRecorderService::normalizeMountName(null));
        self::assertNull(CloudDriveAgentConversationFilesRecorderService::normalizeMountName(' '));
        self::assertNull(CloudDriveAgentConversationFilesRecorderService::normalizeMountName('own'));
        self::assertSame('library', CloudDriveAgentConversationFilesRecorderService::normalizeMountName(' library '));
    }

    // ---- the states of a conversation's files ----

    public function testScanStatusesMapToConversationFileStates(): void
    {
        $expectedStates = [
            DriveBlob::SCAN_STATUS_CLEAN => AgentConversationFileState::STATE_RELEASED,
            DriveBlob::SCAN_STATUS_UPLOADING => AgentConversationFileState::STATE_PENDING_SCAN,
            DriveBlob::SCAN_STATUS_PENDING => AgentConversationFileState::STATE_PENDING_SCAN,
            DriveBlob::SCAN_STATUS_FAILED => AgentConversationFileState::STATE_PENDING_SCAN,
            DriveBlob::SCAN_STATUS_INFECTED => AgentConversationFileState::STATE_QUARANTINED,
            DriveBlob::SCAN_STATUS_BLOCKED => AgentConversationFileState::STATE_BLOCKED,
            DriveBlob::SCAN_STATUS_PURGING => AgentConversationFileState::STATE_MISSING,
        ];
        foreach ($expectedStates as $scanStatus => $expectedState) {
            self::assertSame($expectedState, CloudDriveAgentConversationFileStatesProviderService::mapScanStatus($scanStatus), $scanStatus);
        }
        self::assertSame(AgentConversationFileState::STATE_RELEASED, CloudDriveAgentConversationFileStatesProviderService::mapScanStatus(null));
        self::assertSame([], array_diff(DriveBlob::SCAN_STATUSES, array_keys($expectedStates)), 'every scan status of the drive has a state');
    }

    public function testTheNewestVersionDecidesAndCarriesItsReason(): void
    {
        $pendingOverReleased = $this->buildListItem(5, DriveBlob::SCAN_STATUS_CLEAN, DriveBlob::SCAN_STATUS_PENDING);
        self::assertSame(AgentConversationFileState::STATE_PENDING_SCAN, CloudDriveAgentConversationFileStatesProviderService::buildStateOfListItem('|a', 31, 5, $pendingOverReleased)->state);

        $infected = $this->buildListItem(6, null, DriveBlob::SCAN_STATUS_INFECTED, 'EICAR test signature');
        $infectedState = CloudDriveAgentConversationFileStatesProviderService::buildStateOfListItem('|b', 31, 6, $infected);
        self::assertSame(AgentConversationFileState::STATE_QUARANTINED, $infectedState->state);
        self::assertSame('EICAR test signature', $infectedState->refusalReason);
        self::assertTrue($infectedState->isVisibleToReader);
        self::assertSame(31, $infectedState->driveSpaceId);
        self::assertSame(6, $infectedState->driveNodeId);

        $purgingNewest = $this->buildListItem(7, DriveBlob::SCAN_STATUS_CLEAN, DriveBlob::SCAN_STATUS_PURGING);
        self::assertSame(AgentConversationFileState::STATE_RELEASED, CloudDriveAgentConversationFileStatesProviderService::buildStateOfListItem('|c', 31, 7, $purgingNewest)->state, 'a newest version being purged leaves the current one');

        $released = $this->buildListItem(8, DriveBlob::SCAN_STATUS_CLEAN, null, 'stale reason');
        $releasedState = CloudDriveAgentConversationFileStatesProviderService::buildStateOfListItem('|d', 31, 8, $released);
        self::assertSame(AgentConversationFileState::STATE_RELEASED, $releasedState->state);
        self::assertNull($releasedState->refusalReason);

        $folder = $this->buildListItem(9, null, null);
        $folder->nodeType = DriveNode::NODE_TYPE_FOLDER;
        self::assertSame(AgentConversationFileState::STATE_RELEASED, CloudDriveAgentConversationFileStatesProviderService::buildStateOfListItem('|e', 31, 9, $folder)->state);

        $trashed = $this->buildListItem(10, DriveBlob::SCAN_STATUS_CLEAN, null);
        $trashed->trashedAt = new DateTime();
        self::assertSame(AgentConversationFileState::STATE_MISSING, CloudDriveAgentConversationFileStatesProviderService::buildStateOfListItem('|f', 31, 10, $trashed)->state);
        self::assertSame(AgentConversationFileState::STATE_MISSING, CloudDriveAgentConversationFileStatesProviderService::buildStateOfListItem('|g', 31, 11, null)->state);
    }

    /**
     * The switch on (the default): everyone who may see the conversation sees the scan state. A reader with drive rights
     * gets state, node and space by their own read; a reader without them gets ONLY the state by a system read (not
     * visible, no node, no space, no reason: no link, no preview, no download). Without the switch: nothing.
     */
    public function testAReaderWithoutDriveRightsGetsOnlyTheScanStateBySystemReadWhenSwitchedOn(): void
    {
        $references = new AgentConversationFileReferences();
        $ownReference = AgentConversationFileReference::ofPath(null, 'web/a.png', 201);
        $references->add($ownReference);
        $foreignReference = AgentConversationFileReference::ofPath('secret', 'Plan.pdf', 300);
        $references->add($foreignReference);
        $listItemsByNodeId = [
            201 => $this->buildListItem(201, DriveBlob::SCAN_STATUS_CLEAN, null),
            300 => $this->buildListItem(300, DriveBlob::SCAN_STATUS_PENDING, null, 'scan queued'),
        ];

        $readerWithRights = new StubbedConversationFileStatesProviderService();
        $readerWithRights->readableSpaceIds = [31, 99];
        $readerWithRights->spaceIdsByMountKey = ['' => 31, 'secret' => 99];
        $readerWithRights->listItemsByNodeId = $listItemsByNodeId;
        $statesWithRights = $readerWithRights->findFileStates($this->buildConversation(), $references, true);
        $foreignStateWithRights = $statesWithRights->findOfReferenceKey('secret|Plan.pdf');
        self::assertTrue($foreignStateWithRights?->isVisibleToReader);
        self::assertSame(AgentConversationFileState::STATE_PENDING_SCAN, $foreignStateWithRights?->state);
        self::assertSame(300, $foreignStateWithRights?->driveNodeId, 'the reader\'s own read names the node (the link)');
        self::assertCount(1, $readerWithRights->rightsCalls, 'no system read when the reader read every file');

        $readerWithoutRights = new StubbedConversationFileStatesProviderService();
        $readerWithoutRights->readableSpaceIds = [31];
        $readerWithoutRights->spaceIdsByMountKey = ['' => 31, 'secret' => 99];
        $readerWithoutRights->listItemsByNodeId = $listItemsByNodeId;
        $statesWithoutRights = $readerWithoutRights->findFileStates($this->buildConversation(), $references, true);
        $foreignStateWithoutRights = $statesWithoutRights->findOfReferenceKey('secret|Plan.pdf');
        self::assertFalse($foreignStateWithoutRights?->isVisibleToReader);
        self::assertSame(AgentConversationFileState::STATE_PENDING_SCAN, $foreignStateWithoutRights?->state, 'the scan state by the system read');
        self::assertNull($foreignStateWithoutRights?->driveNodeId, 'no node: no link');
        self::assertNull($foreignStateWithoutRights?->driveSpaceId);
        self::assertNull($foreignStateWithoutRights?->refusalReason);
        self::assertSame(AgentConversationFileState::STATE_RELEASED, $statesWithoutRights->findOfReferenceKey('|web/a.png')?->state);
        self::assertTrue($statesWithoutRights->findOfReferenceKey('|web/a.png')?->isVisibleToReader);
        self::assertSame([300], $readerWithoutRights->listCalls[99] ?? null, 'the system read lists only the unanswered file');

        $switchedOff = new StubbedConversationFileStatesProviderService();
        $switchedOff->readableSpaceIds = [31];
        $switchedOff->spaceIdsByMountKey = ['' => 31, 'secret' => 99];
        $switchedOff->listItemsByNodeId = $listItemsByNodeId;
        $statesSwitchedOff = $switchedOff->findFileStates($this->buildConversation(), $references, false);
        self::assertNull($statesSwitchedOff->findOfReferenceKey('secret|Plan.pdf')?->state, 'without the switch no state outside the reader\'s rights');
        self::assertArrayNotHasKey(99, $switchedOff->listCalls);
    }

    public function testStatesAreReadPerSpaceInOneListCallAndOnlyForReadableSpaces(): void
    {
        $provider = new StubbedConversationFileStatesProviderService();
        $provider->readableSpaceIds = [31];
        $provider->spaceIdsByMountKey = ['' => 31, 'secret' => 99];
        $provider->nodeIdsByPath = ['31|web/new.png' => 203];
        $provider->listItemsByNodeId = [
            201 => $this->buildListItem(201, DriveBlob::SCAN_STATUS_CLEAN, null),
            202 => $this->buildListItem(202, null, DriveBlob::SCAN_STATUS_BLOCKED, 'type policy: application/x-msdownload'),
            203 => $this->buildListItem(203, DriveBlob::SCAN_STATUS_PENDING, null),
        ];
        $references = new AgentConversationFileReferences();
        $addedObject = AgentConversationFileReference::ofPath(null, 'web/a.png', 201);
        $references->add($addedObject);
        $addedObject = AgentConversationFileReference::ofPath(null, 'web/b.exe', 202);
        $references->add($addedObject);
        $addedObject = AgentConversationFileReference::ofPath(null, 'web/new.png');
        $references->add($addedObject);
        $addedObject = AgentConversationFileReference::ofPath(null, 'web/gone.png');
        $references->add($addedObject);
        $addedObject = AgentConversationFileReference::ofPath('secret', 'Plan.pdf', 300);
        $references->add($addedObject);
        $addedObject = AgentConversationFileReference::ofPath(null, 'web/trashed.png', 204);
        $references->add($addedObject);
        $externalReference = AgentConversationFileReference::ofPath('external-5', 'Doc.docx');
        $externalReference->mountKind = AIConversationFileChange::MOUNT_KIND_EXTERNAL_DRIVE;
        $references->add($externalReference);

        $states = $provider->findFileStates($this->buildConversation(), $references);

        self::assertSame([31 => [201, 202, 203, 204]], $provider->listCalls, 'one list call for the readable space, none for the other');
        self::assertCount(1, $provider->rightsCalls);
        self::assertSame(AgentConversationFileState::STATE_RELEASED, $states->findOfReferenceKey('|web/a.png')?->state);
        $blockedState = $states->findOfReferenceKey('|web/b.exe');
        self::assertSame(AgentConversationFileState::STATE_BLOCKED, $blockedState?->state);
        self::assertSame('type policy: application/x-msdownload', $blockedState?->refusalReason);
        self::assertSame(AgentConversationFileState::STATE_PENDING_SCAN, $states->findOfReferenceKey('|web/new.png')?->state);
        self::assertSame(203, $states->findOfReferenceKey('|web/new.png')?->driveNodeId);
        self::assertSame(AgentConversationFileState::STATE_MISSING, $states->findOfReferenceKey('|web/gone.png')?->state, 'a path the readable space no longer holds');
        self::assertSame(AgentConversationFileState::STATE_MISSING, $states->findOfReferenceKey('|web/trashed.png')?->state);
        $secretState = $states->findOfReferenceKey('secret|Plan.pdf');
        self::assertFalse($secretState?->isVisibleToReader, 'a space outside the reader\'s rights');
        self::assertNull($secretState?->state);
        self::assertNull($states->findOfReferenceKey('external-5|Doc.docx'), 'a file of a connected drive is no file of this drive: no answer');
        self::assertCount(6, $states->getElements(), 'every drive reference is answered');
        self::assertSame(2, $states->countNotReleased());
    }

    public function testWithoutAReaderOrOnAFailureNothingIsVisibleAndNothingThrows(): void
    {
        $references = new AgentConversationFileReferences();
        $addedObject = AgentConversationFileReference::ofPath(null, 'web/a.png', 201);
        $references->add($addedObject);

        $withoutReader = new StubbedConversationFileStatesProviderService();
        $withoutReader->hasReader = false;
        $withoutReader->readableSpaceIds = [31];
        $withoutReader->spaceIdsByMountKey = ['' => 31];
        $state = $withoutReader->findFileStates($this->buildConversation(), $references)->findOfReferenceKey('|web/a.png');
        self::assertFalse($state?->isVisibleToReader);
        self::assertNull($state?->state);
        self::assertSame([], $withoutReader->rightsCalls, 'no drive call without a reader');

        $failing = new StubbedConversationFileStatesProviderService();
        $failing->failsOnList = true;
        $failing->readableSpaceIds = [31];
        $failing->spaceIdsByMountKey = ['' => 31];
        $failedState = $failing->findFileStates($this->buildConversation(), $references)->findOfReferenceKey('|web/a.png');
        self::assertFalse($failedState?->isVisibleToReader);
        self::assertNull($failedState?->state);
    }

    // ---- outcomes of the drive's write tools ----

    public function testAMovedFileNamesItsTargetCountAndReference(): void
    {
        $requestDto = new DriveFilesOrganizeRequestDto();
        $requestDto->path = 'drive/812';
        $requestDto->moveTo = 'drivespaces/library/Archiv';
        self::assertSame('files.moved', CloudDriveManagementMCPPackage::findOrganizeActionKey($requestDto, null));
        $renameRequestDto = new DriveFilesOrganizeRequestDto();
        $renameRequestDto->path = 'drive/812';
        self::assertSame('files.renamed', CloudDriveManagementMCPPackage::findOrganizeActionKey($renameRequestDto, 'Logo 2025.svg'));
        self::assertSame('files.described', CloudDriveManagementMCPPackage::findOrganizeActionKey($renameRequestDto, null));

        $driveNode = $this->buildNode(812, 12, 900);
        $driveNode->sizeBytes = 4096;
        $driveNode->contentType = 'image/svg+xml';
        $outcome = CloudDriveManagementMCPPackage::buildNodesOutcome('files.moved', DriveChangedNodes::of(DriveChangedNode::of($this->buildMount('library', false), $driveNode, 'Archiv/Logo.svg')));

        self::assertSame('files.moved', $outcome->actionKey);
        self::assertSame(ToolCallOutcome::STATUS_DONE, $outcome->status);
        self::assertSame(ToolCallOutcomeTarget::KIND_FILE, $outcome->target?->kind);
        self::assertSame('drivespaces/library/Archiv/Logo.svg', $outcome->target?->label);
        self::assertSame('drive/812', $outcome->target?->reference);
        self::assertSame(1, $outcome->findCountOfUnit('files'));
        $fileReference = array_values($outcome->fileReferences?->getElements() ?? [])[0] ?? null;
        self::assertSame('Archiv/Logo.svg', $fileReference?->path);
        self::assertSame('library', $fileReference?->mountName);
        self::assertSame(812, $fileReference?->driveNodeId);
        self::assertSame(4096, $fileReference?->sizeBytes);
    }

    public function testATrashCountsFilesAndFoldersWithoutReferences(): void
    {
        $mount = $this->buildMount('library', false);
        $folderNode = $this->buildNode(20, 12, null);
        $folderNode->nodeType = DriveNode::NODE_TYPE_FOLDER;
        $outcome = CloudDriveManagementMCPPackage::buildNodesOutcome(
            'files.trashed',
            DriveChangedNodes::of(DriveChangedNode::of($mount, $this->buildNode(21, 12, 1), 'a.txt'), DriveChangedNode::of($mount, $folderNode, 'Alt')),
            ['external/77'],
            false
        );

        self::assertSame('files.trashed', $outcome->actionKey);
        self::assertNull($outcome->target, 'several items: no single target');
        self::assertSame(2, $outcome->findCountOfUnit('files'));
        self::assertSame(1, $outcome->findCountOfUnit('folders'));
        self::assertSame(0, $outcome->fileReferences?->count() ?? 0);
    }

    public function testACreatedFolderIsAFolderTargetAndAConnectedDriveItemCountsOne(): void
    {
        $folderNode = $this->buildNode(30, 12, null);
        $folderNode->nodeType = DriveNode::NODE_TYPE_FOLDER;
        $outcome = CloudDriveManagementMCPPackage::buildNodesOutcome('files.folderCreated', DriveChangedNodes::of(DriveChangedNode::of($this->buildMount('library', false), $folderNode, 'Rechnungen/2026')), [], false);
        self::assertSame(ToolCallOutcomeTarget::KIND_FOLDER, $outcome->target?->kind);
        self::assertSame(1, $outcome->findCountOfUnit('folders'));
        self::assertSame(0, $outcome->findCountOfUnit('files'));

        $externalOutcome = CloudDriveManagementMCPPackage::buildExternalItemOutcome('files.renamed', ' external/5/Doc.docx ');
        self::assertSame('external/5/Doc.docx', $externalOutcome->target?->label);
        self::assertSame(1, $externalOutcome->findCountOfUnit('files'));

        self::assertSame(ToolCallOutcome::STATUS_NOTHING, CloudDriveManagementMCPPackage::buildNodesOutcome('files.restored', DriveChangedNodes::of())->status);
    }

    public function testACommitWithConflictsAndRefusalsIsPartialWithIssues(): void
    {
        $driveCommitResult = new DriveCommitResult();
        $driveCommitResult->committedFiles = new DriveWorkingCopyFiles();
        $addedObject = $this->buildWorkingCopyFile('reports/Plan.md', DriveWorkingCopyEntry::CHANGE_MODIFIED, 41, DriveBlob::STATE_RELEASED, null);
        $driveCommitResult->committedFiles->add($addedObject);
        $addedObject = $this->buildWorkingCopyFile('web/tool.exe', DriveWorkingCopyEntry::CHANGE_ADDED, 42, DriveBlob::STATE_BLOCKED, DriveBlob::STATE_REASON_CODE_SCAN_INFECTED);
        $driveCommitResult->committedFiles->add($addedObject);
        $addedObject = $this->buildWorkingCopyFile('old/notes.md', DriveWorkingCopyEntry::CHANGE_DELETED, 43, null, null);
        $driveCommitResult->committedFiles->add($addedObject);
        $driveCommitResult->conflictedFiles = new DriveWorkingCopyFiles();
        $addedObject = $this->buildWorkingCopyFile('reports/Budget.xlsx', DriveWorkingCopyEntry::CHANGE_MODIFIED, 44, null, null);
        $driveCommitResult->conflictedFiles->add($addedObject);
        $driveCommitResult->refusedLines = ['secret/key.pem: the space is read-only'];

        $outcome = CloudDriveManagementMCPPackage::buildCommitOutcome($driveCommitResult);

        self::assertSame('files.saved', $outcome->actionKey);
        self::assertSame(ToolCallOutcome::STATUS_PARTIAL, $outcome->status);
        self::assertSame(3, $outcome->findCountOfUnit('files'));
        self::assertSame(['reports/Plan.md', 'web/tool.exe'], array_values(array_map(static fn($fileReference): string => $fileReference->path, $outcome->fileReferences?->getElements() ?? [])), 'a trashed file stays at no path');
        $issues = array_values($outcome->issues?->getElements() ?? []);
        self::assertSame(['SCAN_INFECTED', 'CONFLICT', 'REFUSED'], array_map(static fn(ToolCallOutcomeIssue $issue): string => $issue->reasonCode, $issues));
        self::assertSame(['web/tool.exe', 'reports/Budget.xlsx', 'secret/key.pem'], array_map(static fn(ToolCallOutcomeIssue $issue): ?string => $issue->subjectLabel, $issues));
        self::assertSame(ToolCallOutcomeIssue::SEVERITY_ERROR, $issues[2]->severity);

        $emptyOutcome = CloudDriveManagementMCPPackage::buildCommitOutcome(new DriveCommitResult());
        self::assertSame(ToolCallOutcome::STATUS_NOTHING, $emptyOutcome->status);
        $onlyConflicts = new DriveCommitResult();
        $onlyConflicts->conflictedFiles = new DriveWorkingCopyFiles();
        $addedObject = $this->buildWorkingCopyFile('a.md', DriveWorkingCopyEntry::CHANGE_MODIFIED, 45, null, null);
        $onlyConflicts->conflictedFiles->add($addedObject);
        self::assertSame(ToolCallOutcome::STATUS_FAILED, CloudDriveManagementMCPPackage::buildCommitOutcome($onlyConflicts)->status);
    }

    // ---- helpers ----

    protected function buildOrigin(): AgentConversationFileOrigin
    {
        $origin = new AgentConversationFileOrigin();
        $origin->aiConversationId = 501;
        $origin->rootConversationId = 500;
        $origin->accountId = 9;
        $origin->agentSpaceId = 3;
        $origin->agentBackgroundJobId = 77;
        $origin->sourceUrl = 'https://example.com/start';
        $origin->toolName = 'Agent.Browser.downloadPage';
        return $origin;
    }

    protected function buildConversation(): AIConversation
    {
        $conversation = new AIConversation();
        $conversation->id = 501;
        $conversation->agentSpaceId = 3;
        return $conversation;
    }

    protected function buildSpace(int $driveSpaceId): DriveSpace
    {
        $driveSpace = new DriveSpace();
        $driveSpace->id = $driveSpaceId;
        return $driveSpace;
    }

    protected function buildNode(int $driveNodeId, int $driveSpaceId, ?int $latestVersionId): DriveNode
    {
        $driveNode = new DriveNode();
        $driveNode->id = $driveNodeId;
        $driveNode->driveSpaceId = $driveSpaceId;
        $driveNode->nodeType = DriveNode::NODE_TYPE_FILE;
        $driveNode->latestVersionId = $latestVersionId;
        return $driveNode;
    }

    protected function buildMount(string $mountName, bool $isOwnDrive): AgentDriveMount
    {
        $agentDriveMount = new AgentDriveMount();
        $agentDriveMount->mountName = $mountName;
        $agentDriveMount->isOwnDrive = $isOwnDrive;
        $agentDriveMount->spaceKey = '12';
        return $agentDriveMount;
    }

    protected function buildListItem(int $driveNodeId, ?string $scanStatus, ?string $latestVersionScanStatus, ?string $latestVersionStateReason = null): DriveNodeListItem
    {
        $driveNodeListItem = new DriveNodeListItem();
        $driveNodeListItem->id = $driveNodeId;
        $driveNodeListItem->driveSpaceId = 31;
        $driveNodeListItem->scanStatus = $scanStatus;
        $driveNodeListItem->latestVersionScanStatus = $latestVersionScanStatus;
        $driveNodeListItem->latestVersionStateReason = $latestVersionStateReason;
        return $driveNodeListItem;
    }

    protected function buildWorkingCopyFile(string $path, string $changeKind, int $driveNodeId, ?string $blobState, ?string $blobStateReasonCode): DriveWorkingCopyFile
    {
        $driveWorkingCopyFile = new DriveWorkingCopyFile();
        $driveWorkingCopyFile->path = $path;
        $driveWorkingCopyFile->changeKind = $changeKind;
        $driveWorkingCopyFile->driveNodeId = $driveNodeId;
        $driveWorkingCopyFile->blobState = $blobState;
        $driveWorkingCopyFile->blobStateReasonCode = $blobStateReasonCode;
        return $driveWorkingCopyFile;
    }
}
