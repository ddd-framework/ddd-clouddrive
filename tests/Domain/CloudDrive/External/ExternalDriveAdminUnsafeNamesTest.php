<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\External;

use DDD\Domain\AI\Services\Connections\Adapters\Fake\FakeAgentConnectionAdapter;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Exceptions\DriveUnsafeNodeNameException;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveAdminService;

/**
 * Names a person creates in a connected drive from the file manager (new folder, rename, upload) meet the drive
 * service's character rule before any provider call: 400 `NAME_UNSAFE_CHARACTERS` with the characters written as
 * `<U+202E>`. A name stored at the provider with such a character keeps working: a move that keeps it and the
 * replace of its content are no new names. The mirror's filesystem name (the paths the agent reads) shows it visibly.
 */
class ExternalDriveAdminUnsafeNamesTest extends ExternalDriveAdminTestCase
{
    protected const string SPOOFED_NAME = "Invoice\u{202E}fdp.exe";

    public function testANewFolderARenameAndAnUploadWithSuchACharacterNeverReachTheProvider(): void
    {
        $notes = $this->findListItem($this->listRoot(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID), 'Notes.txt');
        $driveBlobId = $this->uploadBytes(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID, 'upload.txt', 'bytes');
        $driveBlob = $this->externalDriveAdminService->requireUpload($driveBlobId, self::MEMBER_ACCOUNT_ID);
        $recordedStepCount = FakeAgentConnectionAdapter::$recordedSteps?->count() ?? 0;
        $writes = [
            'new folder' => fn () => $this->externalDriveAdminService->createFolder($this->space(self::SPACE_REPORTS), self::MEMBER_ACCOUNT_ID, null, self::SPOOFED_NAME),
            'rename' => fn () => $this->externalDriveAdminService->moveItem($notes->id, self::MEMBER_ACCOUNT_ID, null, "Notes\u{2066}.txt"),
            'upload' => fn () => $this->externalDriveAdminService->completeUpload($driveBlob, self::MEMBER_ACCOUNT_ID, null, self::SPOOFED_NAME, null, false, 0.0),
        ];
        foreach ($writes as $case => $write) {
            try {
                $write();
                self::fail($case . ' wrote a name with a text-direction character');
            } catch (DriveUnsafeNodeNameException $refusal) {
                self::assertSame(DriveNode::UNSAFE_NAME_CHARACTERS_REASON_CODE, $refusal->reasonCode, $case);
                self::assertSame(0, preg_match(DriveNode::UNSAFE_NAME_CHARACTERS_PATTERN, $refusal->getMessage()), $case . ': the refusal shows no raw character');
                self::assertStringContainsString('<U+', $refusal->getMessage(), $case);
            }
        }
        self::assertSame($recordedStepCount, FakeAgentConnectionAdapter::$recordedSteps?->count() ?? 0, 'nothing reached the provider');
        self::assertNull($this->findProviderItemByName(self::SPOOFED_NAME, 'root-a'));
    }

    public function testAStoredNameWithSuchACharacterKeepsWorkingAndShowsVisiblyInTheMirror(): void
    {
        $this->worldItemsById['file-spoofed'] = ['id' => 'file-spoofed', 'name' => self::SPOOFED_NAME, 'mimeType' => 'text/plain', 'parents' => ['root-a'], 'headRevisionId' => '1', 'content' => 'old', 'capabilities' => ['canEdit' => true, 'canComment' => true, 'canShare' => true, 'canTrash' => true]];
        $this->seedWorldItems();
        $rootItems = $this->listRoot(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID);
        $spoofed = $this->findListItem($rootItems, self::SPOOFED_NAME);
        $folder = $this->findListItem($rootItems, '2026');

        $mirrorItem = $this->mirrorItem(self::SPACE_REPORTS, 'file-spoofed');
        self::assertSame('Invoice<U+202E>fdp.exe', $mirrorItem->filesystemName, 'the path the agent reads and names back shows the character');
        self::assertSame(self::SPOOFED_NAME, $mirrorItem->displayName, 'the provider\'s name is kept as it is');

        $moved = $this->externalDriveAdminService->moveItem($spoofed->id, self::MEMBER_ACCOUNT_ID, $folder->id, self::SPOOFED_NAME);
        self::assertSame($folder->id, $moved->item->parentNodeId, 'a move that keeps the stored name is no new name');

        $driveBlobId = $this->uploadBytes(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID, 'Invoice.txt', 'new bytes');
        $driveBlob = $this->externalDriveAdminService->requireUpload($driveBlobId, self::MEMBER_ACCOUNT_ID);
        $replaced = $this->externalDriveAdminService->completeUpload($driveBlob, self::MEMBER_ACCOUNT_ID, $folder->id, self::SPOOFED_NAME, null, true, 0.0);
        self::assertNull($replaced->isConflict, 'the content of a file stored under such a name is replaced');
        self::assertSame('new bytes', $this->findProviderItemByName(self::SPOOFED_NAME, 'sub-a')['content'] ?? null);
    }

    public function testTheRuleOfNewNames(): void
    {
        self::assertSame('Bericht.pdf', ExternalDriveAdminService::requireValidName(' Bericht.pdf '));
        self::assertSame(self::SPOOFED_NAME, ExternalDriveAdminService::requireValidName(self::SPOOFED_NAME, self::SPOOFED_NAME), 'the stored name');
        self::assertSame("a\u{200D}b", ExternalDriveAdminService::requireValidName("a\u{200D}b"), 'a joiner inside a name');
        $this->expectException(DriveUnsafeNodeNameException::class);
        ExternalDriveAdminService::requireValidName(self::SPOOFED_NAME, 'Invoice.pdf');
    }
}
