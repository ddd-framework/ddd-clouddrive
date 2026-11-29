<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\AI;

use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Conversations\FileChanges\AIConversationFileChange;
use DDD\Domain\AI\Entities\Drives\AgentDriveMount;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Services\AI\FileChanges\CloudDriveAgentFileChangesService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\Fakes\RecordingCloudDriveAgentFileChangesService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * What the agent's drive tools hand to the record of file changes: a saved file with its versions and the two texts,
 * the states of a save that cannot be compared, and moves, trash, restore and created folders without a diff.
 */
class AgentFileChangesTest extends TestCase
{
    public function testASavedTextFileIsRecordedWithItsVersionsAndBothTexts(): void
    {
        $fileChangesService = new RecordingCloudDriveAgentFileChangesService();
        $versions = $fileChangesService->scriptedContentDriveVersionsService;
        $previousVersion = $versions->addVersion(40, 11, "old\n", 'text/markdown');
        $writtenVersion = $versions->addVersion(41, 11, "new\n", 'text/markdown');

        $fileChangesService->recordSavedFile($this->buildProvenance(), $this->buildMount('library', '50', false), $this->buildFileNode(11, 'Brand/guide.md', 41), $writtenVersion, 40);

        $draft = $fileChangesService->draftKeepingAIConversationFileChangesService->fileChangeDrafts[0];
        self::assertSame([AIConversationFileChange::SOURCE_CLOUDDRIVE, AIConversationFileChange::CHANGE_MODIFIED, 'Brand/guide.md'], [$draft->source, $draft->changeType, $draft->path]);
        self::assertSame([AIConversationFileChange::MOUNT_KIND_SHARED_DRIVE, 'library', 50], [$draft->mountKind, $draft->mountName, $draft->driveSpaceId]);
        self::assertSame([11, 41, 40], [$draft->driveNodeId, $draft->driveFileVersionId, $draft->previousDriveFileVersionId]);
        self::assertSame([$previousVersion->sha256, 4, $writtenVersion->sha256, 4], [$draft->sha256Before, $draft->sizeBefore, $draft->sha256After, $draft->sizeAfter]);
        self::assertSame(["old\n", "new\n", null], [$draft->textBefore, $draft->textAfter, $draft->diffState]);
        self::assertSame('text/markdown', $draft->contentType);
    }

    public function testANewFileInTheOwnDriveHasNoTextBefore(): void
    {
        $fileChangesService = new RecordingCloudDriveAgentFileChangesService();
        $writtenVersion = $fileChangesService->scriptedContentDriveVersionsService->addVersion(41, 11, "new\n", null);

        $fileChangesService->recordSavedFile($this->buildProvenance(), $this->buildMount('', '7', true), $this->buildFileNode(11, 'inbox/notes.md', 41), $writtenVersion, null);

        $draft = $fileChangesService->draftKeepingAIConversationFileChangesService->fileChangeDrafts[0];
        self::assertSame(AIConversationFileChange::CHANGE_ADDED, $draft->changeType);
        self::assertSame([AIConversationFileChange::MOUNT_KIND_OWN_DRIVE, null, 7], [$draft->mountKind, $draft->mountName, $draft->driveSpaceId]);
        self::assertSame([null, null, null], [$draft->previousDriveFileVersionId, $draft->sha256Before, $draft->textBefore]);
        self::assertSame("new\n", $draft->textAfter, 'a type that says nothing about the bytes is read; the comparison decides');

        $fileChangesService->isScratchDriveCall = true;
        $fileChangesService->recordSavedFile($this->buildProvenance(), $this->buildMount('', '7', true), $this->buildFileNode(11, 'inbox/notes.md', 41), $writtenVersion, null);
        self::assertSame(AIConversationFileChange::MOUNT_KIND_SCRATCH, $fileChangesService->draftKeepingAIConversationFileChangesService->fileChangeDrafts[1]->mountKind);
    }

    public function testASaveThatCannotBeComparedSaysWhy(): void
    {
        $fileChangesService = new RecordingCloudDriveAgentFileChangesService();
        $versions = $fileChangesService->scriptedContentDriveVersionsService;
        $fileChangesService->draftKeepingAIConversationFileChangesService->settings->textMaxBytesPerSide = 8;
        $mount = $this->buildMount('library', '50', false);

        $fileChangesService->recordSavedFile($this->buildProvenance(), $mount, $this->buildFileNode(11, 'logo.png', 41), $versions->addVersion(41, 11, 'PNG', 'image/png'), null);
        $fileChangesService->recordSavedFile($this->buildProvenance(), $mount, $this->buildFileNode(12, 'big.txt', 42), $versions->addVersion(42, 12, "0123456789\n", 'text/plain'), null);
        self::assertSame([], $versions->contentReads, 'neither a picture nor a large text is read');
        $versions->addVersion(43, 13, "old\n", 'text/plain');
        $notReleased = $versions->addVersion(44, 13, "new\n", 'text/plain', false);
        $fileChangesService->recordSavedFile($this->buildProvenance(), $mount, $this->buildFileNode(13, 'wait.txt', 44), $notReleased, 43);
        $sourceVersion = $versions->addVersion(45, 14, "new\n", 'text/plain');
        $fileChangesService->recordSavedFile($this->buildProvenance(), $mount, $this->buildFileNode(13, 'wait.txt', 44), $notReleased, 43, $this->buildFileNode(14, 'source.txt', 45), $sourceVersion);

        $drafts = $fileChangesService->draftKeepingAIConversationFileChangesService->fileChangeDrafts;
        self::assertSame([AIConversationFileChange::DIFF_STATE_BINARY, true], [$drafts[0]->diffState, $drafts[0]->isBinary]);
        self::assertSame(AIConversationFileChange::DIFF_STATE_TOO_LARGE, $drafts[1]->diffState);
        self::assertSame(AIConversationFileChange::DIFF_STATE_UNAVAILABLE, $drafts[2]->diffState, 'the drive releases no content of the written version yet');
        self::assertNull($drafts[2]->textBefore);
        self::assertSame($notReleased->sha256, $drafts[2]->sha256After, 'the facts stay');
        self::assertSame(["old\n", "new\n", null], [$drafts[3]->textBefore, $drafts[3]->textAfter, $drafts[3]->diffState], 'the version it was copied from holds the same bytes');
    }

    public function testNothingIsRecordedWithoutAWrittenVersionOrARecord(): void
    {
        $fileChangesService = new RecordingCloudDriveAgentFileChangesService();
        $writtenVersion = $fileChangesService->scriptedContentDriveVersionsService->addVersion(41, 11, "new\n", 'text/plain');
        $mount = $this->buildMount('library', '50', false);

        $fileChangesService->recordSavedFile($this->buildProvenance(), $mount, $this->buildFileNode(11, 'same.txt', 41), null, 41);
        $fileChangesService->isCallRecorded = false;
        $fileChangesService->recordSavedFile($this->buildProvenance(), $mount, $this->buildFileNode(11, 'same.txt', 41), $writtenVersion, null);
        $fileChangesService->recordNodeChange($this->buildProvenance(), $mount, $this->buildFileNode(11, 'same.txt', 41), CloudDriveAgentFileChangesService::CHANGE_DELETED);

        self::assertSame([], $fileChangesService->draftKeepingAIConversationFileChangesService->fileChangeDrafts);
        self::assertSame([], $fileChangesService->scriptedContentDriveVersionsService->contentReads);
    }

    public function testMovesTrashRestoreAndFoldersAreRecordedWithoutADiff(): void
    {
        $fileChangesService = new RecordingCloudDriveAgentFileChangesService();
        $mount = $this->buildMount('library', '50', false);
        $fileNode = $this->buildFileNode(11, 'Brand/logo-final.svg', 41);
        $fileNode->sha256 = hash('sha256', '<svg/>');
        $fileNode->sizeBytes = 6;
        $folderNode = $this->buildFileNode(20, 'Brand/2027', null);
        $folderNode->nodeType = DriveNode::NODE_TYPE_FOLDER;

        $fileChangesService->recordNodeChange($this->buildProvenance(), $mount, $fileNode, CloudDriveAgentFileChangesService::CHANGE_RENAMED, 'Brand/logo-final.svg', 'Brand/logo.svg');
        $fileChangesService->recordNodeChange($this->buildProvenance(), $mount, $fileNode, CloudDriveAgentFileChangesService::CHANGE_DELETED, 'Brand/logo-final.svg');
        $fileChangesService->recordNodeChange($this->buildProvenance(), $mount, $fileNode, CloudDriveAgentFileChangesService::CHANGE_ADDED);
        $fileChangesService->recordNodeChange($this->buildProvenance(), $mount, $folderNode, CloudDriveAgentFileChangesService::CHANGE_ADDED);
        $fileChangesService->recordNodeChange($this->buildProvenance(), $mount, $folderNode, CloudDriveAgentFileChangesService::CHANGE_DIRECTORY_CREATED);

        $drafts = $fileChangesService->draftKeepingAIConversationFileChangesService->fileChangeDrafts;
        self::assertSame([AIConversationFileChange::CHANGE_RENAMED, 'Brand/logo-final.svg', 'Brand/logo.svg'], [$drafts[0]->changeType, $drafts[0]->path, $drafts[0]->previousPath]);
        self::assertSame([$fileNode->sha256, $fileNode->sha256, 41], [$drafts[0]->sha256Before, $drafts[0]->sha256After, $drafts[0]->driveFileVersionId], 'the content stayed what it was');
        self::assertSame([AIConversationFileChange::CHANGE_DELETED, $fileNode->sha256, null, 41, null], [$drafts[1]->changeType, $drafts[1]->sha256Before, $drafts[1]->sha256After, $drafts[1]->previousDriveFileVersionId, $drafts[1]->driveFileVersionId]);
        self::assertSame([AIConversationFileChange::CHANGE_ADDED, 41], [$drafts[2]->changeType, $drafts[2]->driveFileVersionId], 'a restored file');
        self::assertSame(AIConversationFileChange::CHANGE_DIRECTORY_CREATED, $drafts[3]->changeType, 'a restored folder');
        self::assertSame([AIConversationFileChange::CHANGE_DIRECTORY_CREATED, 'Brand/2027', 20], [$drafts[4]->changeType, $drafts[4]->path, $drafts[4]->driveNodeId]);
        foreach ($drafts as $draft) {
            self::assertSame(AIConversationFileChange::DIFF_STATE_NONE, $draft->diffState);
            self::assertSame(AIConversationFileChange::SOURCE_CLOUDDRIVE, $draft->source);
        }
        self::assertSame([], $fileChangesService->scriptedContentDriveVersionsService->contentReads);
    }

    public function testTheContentTypeSaysWhetherBytesCanBeAText(): void
    {
        foreach (['text/plain', 'text/csv; charset=utf-8', 'application/json', 'image/svg+xml', null, '', 'application/octet-stream'] as $contentType) {
            self::assertTrue(CloudDriveAgentFileChangesService::isPossiblyTextContentType($contentType), (string)$contentType);
        }
        foreach (['image/png', 'application/pdf', 'application/zip', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'] as $contentType) {
            self::assertFalse(CloudDriveAgentFileChangesService::isPossiblyTextContentType($contentType), $contentType);
        }
        self::assertSame(
            [AIConversationFileChange::CHANGE_ADDED, AIConversationFileChange::CHANGE_DELETED, AIConversationFileChange::CHANGE_RENAMED, AIConversationFileChange::CHANGE_DIRECTORY_CREATED],
            [CloudDriveAgentFileChangesService::CHANGE_ADDED, CloudDriveAgentFileChangesService::CHANGE_DELETED, CloudDriveAgentFileChangesService::CHANGE_RENAMED, CloudDriveAgentFileChangesService::CHANGE_DIRECTORY_CREATED],
            'the drive names the changes as the record does'
        );
    }

    protected function buildProvenance(): AgentToolCallProvenance
    {
        return new AgentToolCallProvenance(conversationId: 5, rootConversationId: 5, toolName: 'copyFiles');
    }

    protected function buildMount(string $mountName, string $spaceKey, bool $isOwnDrive): AgentDriveMount
    {
        $agentDriveMount = new AgentDriveMount();
        $agentDriveMount->storeName = 'clouddrive';
        $agentDriveMount->mountName = $mountName;
        $agentDriveMount->spaceKey = $spaceKey;
        $agentDriveMount->isOwnDrive = $isOwnDrive;
        return $agentDriveMount;
    }

    protected function buildFileNode(int $driveNodeId, string $path, ?int $latestVersionId): DriveNode
    {
        /** @var DriveNode $driveNode */
        $driveNode = (new ReflectionClass(DriveNode::class))->newInstanceWithoutConstructor();
        $driveNode->id = $driveNodeId;
        $driveNode->driveSpaceId = 50;
        $driveNode->nodeType = DriveNode::NODE_TYPE_FILE;
        // the test's node service answers the name as the path below the space root
        $driveNode->name = $path;
        $driveNode->latestVersionId = $latestVersionId;
        return $driveNode;
    }
}
