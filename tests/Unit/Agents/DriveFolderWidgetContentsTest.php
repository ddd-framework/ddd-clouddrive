<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents;

use DDD\Domain\AI\Entities\Connections\AgentConnection;
use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Drives\AgentDriveMount;
use DDD\Domain\AI\Entities\Drives\AgentDrivePath;
use DDD\Domain\AI\Libs\Connections\AgentConnectionDriveReach;
use DDD\Domain\CloudDrive\Entities\AI\Conversations\Widgets\DriveFolderConversationWidget;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalItem;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalItems;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodes;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveStoreService;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveAgentStoreService;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveContentService;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveSpacesService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * The `DriveFolder` card's facts come from the folder's first listing page when the tool builds the block: counts of
 * files and folders, the files' size, "more than the first page", up to four thumbnails with pictures first. A block
 * without them (written before) carries none of the fields; a folder of a connected drive is named `external/<id>`.
 */
class DriveFolderWidgetContentsTest extends TestCase
{
    public function testTheFactsOfTheFirstPageWithPicturesFirst(): void
    {
        $driveNodes = new DriveNodes();
        static::addNode($driveNodes, 1, 'Sub', null, null, true);
        static::addNode($driveNodes, 2, 'Plan.pdf', 'application/pdf', 1000);
        static::addNode($driveNodes, 3, 'Logo.png', 'image/png', 200);
        static::addNode($driveNodes, 4, 'Pending.jpg', 'image/jpeg', 300, false, false);
        static::addNode($driveNodes, 5, 'Photo.jpg', 'image/jpeg', 500);
        static::addNode($driveNodes, 6, 'Notes.txt', 'text/plain', 10);
        $driveFolderWidget = new DriveFolderConversationWidget();
        $driveFolderWidget->applyFolderContentsOfDriveNodes($driveNodes);

        $this->assertSame(1, $driveFolderWidget->folderCount);
        $this->assertSame(5, $driveFolderWidget->fileCount);
        $this->assertSame(2010, $driveFolderWidget->filesSizeBytes);
        $this->assertFalse($driveFolderWidget->hasMoreEntries);
        $this->assertSame(
            ['drive/3', 'drive/5', 'drive/2', 'drive/4'],
            array_values(array_map(static fn ($thumbnail) => $thumbnail->reference, $driveFolderWidget->thumbnails->getElements())),
            'pictures first, a picture waiting for its scan is a plain file, at most four'
        );
    }

    public function testMoreThanTheFirstPageIsSaid(): void
    {
        $driveNodes = new DriveNodes();
        for ($nodeId = 1; $nodeId <= DriveFolderConversationWidget::MAX_LISTED_ENTRIES + 1; $nodeId++) {
            static::addNode($driveNodes, $nodeId, 'File ' . $nodeId . '.txt', 'text/plain', 1);
        }
        $driveFolderWidget = new DriveFolderConversationWidget();
        $driveFolderWidget->applyFolderContentsOfDriveNodes($driveNodes);
        $this->assertSame(DriveFolderConversationWidget::MAX_LISTED_ENTRIES, $driveFolderWidget->fileCount);
        $this->assertTrue($driveFolderWidget->hasMoreEntries);
    }

    public function testABlockWithoutFactsCarriesNoneOfTheNewFields(): void
    {
        $driveFolderWidget = new DriveFolderConversationWidget();
        $driveFolderWidget->driveSpaceId = 31;
        $driveFolderWidget->driveNodeId = 900;
        $block = $driveFolderWidget->buildWidgetBlock();
        $this->assertStringContainsString('"driveNodeId":900', str_replace(' ', '', $block));
        foreach (['fileCount', 'folderCount', 'hasMoreEntries', 'thumbnails', 'externalItemId', 'filesSizeBytes'] as $newField) {
            $this->assertStringNotContainsString($newField, $block);
        }
        $driveFolderWidget->applyFolderContentsOfDriveNodes(new DriveNodes());
        $this->assertStringContainsString('"thumbnails":[]', str_replace(' ', '', $driveFolderWidget->buildWidgetBlock()));
    }

    public function testAFolderOfAConnectedDriveIsNamedByItsItem(): void
    {
        $service = new class extends ExternalDriveAgentStoreService {
            protected function findActingAccountId(AgentToolCallProvenance $callProvenance): ?int
            {
                return 5;
            }

            protected function requireSpaceOfPath(AgentDrivePath $agentDrivePath): DriveSpace
            {
                $driveSpace = new DriveSpace();
                $driveSpace->id = 101;
                $driveSpace->title = 'Team drive · Reports';
                return $driveSpace;
            }

            protected function resolveItem(DriveSpace $driveSpace, AgentConnectionDriveReach $driveReach, AgentDrivePath $agentDrivePath, int $accountId): DriveExternalItem
            {
                return DriveFolderWidgetContentsTest::buildItem(412, 'folder-2026', '2026', 'Reports/2026', true);
            }

            protected function getSpacesService(): ExternalDriveSpacesService
            {
                return new class extends ExternalDriveSpacesService {
                    public function requireReachOfSpace(DriveSpace $driveSpace, int $accountId, ?AgentToolCallProvenance $callProvenance): AgentConnectionDriveReach
                    {
                        $driveReach = (new ReflectionClass(AgentConnectionDriveReach::class))->newInstanceWithoutConstructor();
                        $driveReach->agentConnection = AgentConnection::newInstance();
                        return $driveReach;
                    }
                };
            }

            protected function getContentService(): ExternalDriveContentService
            {
                return new class extends ExternalDriveContentService {
                    public function listFolder(DriveSpace $driveSpace, AgentConnectionDriveReach $driveReach, string $folderPath, int $actingAccountId): DriveExternalItems
                    {
                        $driveExternalItems = new DriveExternalItems();
                        $pictureItem = DriveFolderWidgetContentsTest::buildItem(413, 'file-a', 'Chart.png', $folderPath . '/Chart.png', false, 'image/png', 40);
                        $driveExternalItems->add($pictureItem);
                        $folderItem = DriveFolderWidgetContentsTest::buildItem(414, 'folder-q1', 'Q1', $folderPath . '/Q1', true);
                        $driveExternalItems->add($folderItem);
                        return $driveExternalItems;
                    }
                };
            }
        };
        $agentDriveMount = new AgentDriveMount();
        $agentDriveMount->storeName = CloudDriveAgentDriveStoreService::STORE_NAME;
        $agentDriveMount->mountName = 'Reports';
        $agentDriveMount->spaceKey = 'external/101';
        $agentDrivePath = new AgentDrivePath();
        $agentDrivePath->agentDriveMount = $agentDriveMount;
        $agentDrivePath->reference = 'external/412';

        $driveFolderWidget = $service->buildFolderWidgetOfPath(AgentToolCallProvenance::forEvalHarness(null), $agentDrivePath);
        $this->assertSame(101, $driveFolderWidget->driveSpaceId);
        $this->assertNull($driveFolderWidget->driveNodeId, 'no node of ours');
        $this->assertSame(412, $driveFolderWidget->externalItemId);
        $this->assertSame('external/412', $driveFolderWidget->reference);
        $this->assertSame('2026', $driveFolderWidget->name);
        $this->assertSame('/Reports/2026', $driveFolderWidget->path);
        $this->assertSame(1, $driveFolderWidget->fileCount);
        $this->assertSame(1, $driveFolderWidget->folderCount);
        $this->assertSame('external/413', $driveFolderWidget->thumbnails->first()->reference);
        $this->assertStringNotContainsString('driveNodeId', $driveFolderWidget->buildWidgetBlock());
    }

    public static function buildItem(int $id, string $providerItemId, string $name, string $path, bool $isFolder, ?string $mimeType = null, ?int $sizeBytes = null): DriveExternalItem
    {
        $driveExternalItem = new DriveExternalItem();
        $driveExternalItem->id = $id;
        $driveExternalItem->providerItemId = $providerItemId;
        $driveExternalItem->parentProviderItemId = 'root-a';
        $driveExternalItem->displayName = $name;
        $driveExternalItem->path = $path;
        $driveExternalItem->kind = $isFolder ? 'FOLDER' : 'FILE';
        $driveExternalItem->mimeType = $isFolder ? 'application/vnd.google-apps.folder' : $mimeType;
        $driveExternalItem->sizeBytes = $sizeBytes;
        return $driveExternalItem;
    }

    protected static function addNode(DriveNodes $driveNodes, int $nodeId, string $name, ?string $contentType, ?int $sizeBytes, bool $isFolder = false, bool $isReleased = true): void
    {
        $driveNode = new DriveNode();
        $driveNode->id = $nodeId;
        $driveNode->name = $name;
        $driveNode->nodeType = $isFolder ? DriveNode::NODE_TYPE_FOLDER : DriveNode::NODE_TYPE_FILE;
        $driveNode->contentType = $contentType;
        $driveNode->sizeBytes = $sizeBytes;
        $driveNode->currentVersionId = $isReleased && !$isFolder ? $nodeId * 10 : null;
        $driveNodes->add($driveNode);
    }
}
