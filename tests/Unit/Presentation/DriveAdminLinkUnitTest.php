<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Presentation;

use DDD\Domain\CloudDrive\Entities\Content\DriveFileCard;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItem;
use DDD\Domain\CloudDrive\Services\Content\DriveHostUrlsService;
use DDD\Domain\CloudDrive\Services\DriveNodesService;
use DDD\Tests\CloudDrive\Unit\Agents\Support\TemplatedDriveHostUrlsService;
use PHPUnit\Framework\TestCase;

/**
 * Every deep link into the host's drive screen fills the template by one rule: a folder opens as the folder (`{nodeId}`
 * empty — `file=<folder>` would open the screen's file drawer "not found"), a file opens in its folder. Cards, list
 * items, nodes and the plain template fill agree.
 */
class DriveAdminLinkUnitTest extends TestCase
{
    public const string TEMPLATE = '/app/drive?space={spaceId}&path={path}&folder={folderNodeId}&file={nodeId}';

    public function testAFolderCardOpensTheFolderAndAFileCardOpensTheFile(): void
    {
        $driveHostUrlsService = new TemplatedDriveHostUrlsService(self::TEMPLATE);
        $folderCard = new DriveFileCard();
        $folderCard->reference = 'drive/40';
        $folderCard->driveSpaceId = 7;
        $folderCard->path = 'reports';
        $folderCard->isFolder = true;
        $driveHostUrlsService->applyToFileCard($folderCard);
        $this->assertSame('/app/drive?space=7&path=%2Freports&folder=40&file=', $folderCard->adminLink);

        $fileCard = new DriveFileCard();
        $fileCard->reference = 'drive/812';
        $fileCard->driveSpaceId = 7;
        $fileCard->path = 'reports/Q3.pdf';
        // a card that carries its content URLs already: only the link is filled
        $fileCard->downloadUrl = '/content/812';
        $driveHostUrlsService->applyToFileCard($fileCard);
        $this->assertSame('/app/drive?space=7&path=%2Freports%2FQ3.pdf&folder=&file=812', $fileCard->adminLink);
    }

    public function testAFolderListItemOpensTheFolderAndAFileListItemOpensTheFile(): void
    {
        $driveHostUrlsService = new TemplatedDriveHostUrlsService(self::TEMPLATE);
        $this->assertSame('/app/drive?space=7&path=%2Freports&folder=40&file=', $driveHostUrlsService->buildAdminLinkOfListItem(static::buildListItem(40, DriveNode::NODE_TYPE_FOLDER, 3), 'reports'));
        $this->assertSame('/app/drive?space=7&path=%2Freports%2FQ3.pdf&folder=40&file=812', $driveHostUrlsService->buildAdminLinkOfListItem(static::buildListItem(812, DriveNode::NODE_TYPE_FILE, 40), 'reports/Q3.pdf'));
    }

    public function testANodeAndThePlainFillFollowTheSameRule(): void
    {
        $driveHostUrlsService = new TemplatedDriveHostUrlsService(self::TEMPLATE);
        $folderNode = new DriveNode();
        $folderNode->id = 40;
        $folderNode->driveSpaceId = 7;
        $folderNode->nodeType = DriveNode::NODE_TYPE_FOLDER;
        $folderNode->parentNodeId = 3;
        $this->assertSame('/app/drive?space=7&path=%2Freports&folder=40&file=', $driveHostUrlsService->buildAdminLinkOfNode($folderNode, 'reports'));
        $this->assertSame('/app/drive?space=7&path=%2Freports&folder=40&file=', DriveNodesService::fillAdminLinkTemplate(self::TEMPLATE, 7, 40, 40, 'reports'));
        $this->assertSame('/app/drive?space=7&path=%2F&folder=&file=', DriveHostUrlsService::fillAdminLinkTemplate(self::TEMPLATE, 7, null, null, ''));
    }

    protected static function buildListItem(int $driveNodeId, string $nodeType, ?int $parentNodeId): DriveNodeListItem
    {
        $driveNodeListItem = new DriveNodeListItem();
        $driveNodeListItem->id = $driveNodeId;
        $driveNodeListItem->driveSpaceId = 7;
        $driveNodeListItem->nodeType = $nodeType;
        $driveNodeListItem->parentNodeId = $parentNodeId;
        return $driveNodeListItem;
    }
}
