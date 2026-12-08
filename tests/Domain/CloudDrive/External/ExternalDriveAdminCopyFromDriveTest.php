<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\External;

use DDD\Domain\CloudDrive\Entities\External\DriveExternalBulkItemResult;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalRendition;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveAdminService;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\ForbiddenException;

/**
 * "Save in Google Drive": files of our drive into a folder of a connected drive (`…/items/copyFromDrive`). Each file is
 * read under the person's own rights, passes the intake of the connected drive and reaches the provider as one
 * person's upload step (level CREATE of the connection); a taken name gets the copy name, a folder of our drive, a
 * file without released content and a name with an invisible character are skipped with their reason.
 */
class ExternalDriveAdminCopyFromDriveTest extends ExternalDriveAdminTestCase
{
    public function testFilesOfTheDriveAreUploadedIntoTheFolderUnderFreeNames(): void
    {
        $this->addDriveNode(901, 'Offer.pdf', 'application/pdf', 'offer bytes');
        $this->addDriveNode(902, 'Notes.txt', 'text/plain', 'our notes');
        $this->addDriveNode(903, 'Images', null, null, true);
        $this->addDriveNode(904, 'Waiting.txt', 'text/plain', 'x', false, false);
        $this->addDriveNode(905, "Invoice\u{202E}fdp.exe", 'text/plain', 'y');
        $this->listRoot(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID);

        $results = $this->externalDriveAdminService->copyDriveNodesIntoFolder(
            self::SPACE_REPORTS,
            [901, 902, 903, 904, 905, 906],
            self::MEMBER_ACCOUNT_ID,
            (int)$this->mirrorItem(self::SPACE_REPORTS, 'root-a')->id,
            '%name% (copy)',
            '%name% (copy %number%)'
        );

        $resultsByNodeId = [];
        foreach ($results->getElements() as $driveExternalBulkItemResult) {
            $resultsByNodeId[$driveExternalBulkItemResult->driveNodeId] = $driveExternalBulkItemResult;
        }
        self::assertTrue($resultsByNodeId[901]->isOk);
        self::assertSame('Offer.pdf', $resultsByNodeId[901]->item?->name);
        self::assertSame('offer bytes', $this->findProviderItemByName('Offer.pdf', 'root-a')['content'] ?? null);
        self::assertTrue($resultsByNodeId[902]->isOk, 'Notes.txt is taken in the folder: the copy gets a free name');
        self::assertNotSame('Notes.txt', $resultsByNodeId[902]->item?->name);
        self::assertSame('our notes', $this->findProviderItemByName((string)$resultsByNodeId[902]->item?->name, 'root-a')['content'] ?? null);
        self::assertSame('notes', $this->findProviderItemByName('Notes.txt', 'root-a')['content'] ?? null, 'the file there is untouched');
        self::assertSame(DriveExternalBulkItemResult::REASON_INVALID, $resultsByNodeId[903]->reasonCode, 'a folder is copied by its files');
        self::assertSame(DriveExternalBulkItemResult::REASON_INVALID, $resultsByNodeId[904]->reasonCode, 'no released content');
        self::assertSame(DriveExternalBulkItemResult::REASON_NAME_UNSAFE_CHARACTERS, $resultsByNodeId[905]->reasonCode);
        self::assertSame(DriveExternalBulkItemResult::REASON_NOT_FOUND, $resultsByNodeId[906]->reasonCode, 'a node the person may not read');
        self::assertContains('person.drive.copyFromDrive', $this->agentConnectionActionsService->findRecordedToolNames());
        $writtenItem = $this->mirrorItem(self::SPACE_REPORTS, (string)$this->findProviderItemByName('Offer.pdf', 'root-a')['id']);
        self::assertNotNull($this->externalDriveContentService->findRendition($writtenItem, DriveExternalRendition::FORMAT_ORIGINAL), 'the bytes are the rendition of the new revision');
    }

    public function testAReadOnlyReleaseRefusesTheWholeCopy(): void
    {
        $this->addDriveNode(901, 'Offer.pdf', 'application/pdf', 'offer bytes');
        $this->listRoot(self::SPACE_TEAM_B, self::MEMBER_ACCOUNT_ID);
        $this->expectException(ForbiddenException::class);
        $this->externalDriveAdminService->copyDriveNodesIntoFolder(self::SPACE_TEAM_B, [901], self::MEMBER_ACCOUNT_ID, (int)$this->mirrorItem(self::SPACE_TEAM_B, 'root-b')->id, '%name% (copy)', '%name% (copy %number%)');
    }

    public function testAnEmptyOrTooLongListIsRefusedNamingItsField(): void
    {
        try {
            $this->externalDriveAdminService->copyDriveNodesIntoFolder(self::SPACE_REPORTS, [0, -1], self::MEMBER_ACCOUNT_ID, 1, '%name% (copy)', '%name% (copy %number%)');
            self::fail('an empty list is refused');
        } catch (BadRequestException $badRequestException) {
            self::assertStringContainsString('driveNodeIds', $badRequestException->getMessage());
        }
        $this->expectException(BadRequestException::class);
        $this->externalDriveAdminService->copyDriveNodesIntoFolder(self::SPACE_REPORTS, range(1, ExternalDriveAdminService::MAX_BULK_ITEMS + 1), self::MEMBER_ACCOUNT_ID, 1, '%name% (copy)', '%name% (copy %number%)');
    }

    protected function addDriveNode(int $driveNodeId, string $name, ?string $contentType, ?string $content, bool $isFolder = false, bool $isReleased = true): void
    {
        $driveNode = new DriveNode();
        $driveNode->id = $driveNodeId;
        $driveNode->driveSpaceId = 31;
        $driveNode->name = $name;
        $driveNode->nodeType = $isFolder ? DriveNode::NODE_TYPE_FOLDER : DriveNode::NODE_TYPE_FILE;
        $driveNode->contentType = $contentType;
        $driveNode->sizeBytes = $content !== null ? strlen($content) : null;
        $driveNode->currentVersionId = $isReleased && !$isFolder ? $driveNodeId * 10 : null;
        $this->externalDriveAdminService->readableDriveNodesById[$driveNodeId] = $driveNode;
        if ($content !== null) {
            $this->externalDriveAdminService->driveNodeContentsById[$driveNodeId] = $content;
        }
    }
}
