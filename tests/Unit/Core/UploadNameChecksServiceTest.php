<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Core;

use DDD\Domain\CloudDrive\Entities\Contexts\DriveCallContext;
use DDD\Domain\CloudDrive\Entities\Contexts\DriveScopeGrant;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeDetails;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItem;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\Uploads\DriveUploadNameCheck;
use DDD\Domain\CloudDrive\Services\DriveActorNamesService;
use DDD\Domain\CloudDrive\Services\DriveNodesService;
use DDD\Domain\CloudDrive\Services\DriveSpacesService;
use DDD\Domain\CloudDrive\Services\DriveUploadNameChecksService;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\NotFoundException;
use PHPUnit\Framework\TestCase;

/**
 * The name check before an upload (the file manager's conflict question): free and taken names, the "keep both" name,
 * whether the upload may become a new version (files only, write right, no system file, not held by a transfer), the
 * root folder and the refusals before any call.
 */
class UploadNameChecksServiceTest extends TestCase
{
    /** @var array<string, DriveNode> The live children of folder 20 by name */
    protected array $childrenByName = [];

    protected bool $canWriteSpace = true;

    /** @var int|null The folder the last check asked the nodes service for */
    protected ?int $checkedFolderNodeId = null;

    protected function setUp(): void
    {
        parent::setUp();
        $_ENV['LAZYLOAD_DEFAULT_REPO_TYPE'] ??= 'DB';
        $this->childrenByName = [
            'Notes.md' => $this->buildNode(31, DriveNode::NODE_TYPE_FILE, 'Notes.md', 701),
            'Reports' => $this->buildNode(32, DriveNode::NODE_TYPE_FOLDER, 'Reports', null),
        ];
        $this->canWriteSpace = true;
        $this->checkedFolderNodeId = null;
    }

    public function testFreeAndTakenNamesInTheAskedOrderEachOnce(): void
    {
        $checks = $this->buildService()->checkNames(5, 20, ['new.txt', 'Notes.md', 'new.txt', 'Reports']);

        $this->assertSame(['new.txt', 'Notes.md', 'Reports'], array_map(static fn(DriveUploadNameCheck $check): string => $check->name, $checks->getElements()));
        [$free, $file, $folder] = $checks->getElements();
        $this->assertFalse($free->isTaken);
        $this->assertSame('new.txt', $free->keepBothName);
        $this->assertNull($free->existingItem);

        $this->assertTrue($file->isTaken);
        $this->assertFalse($file->isFolder);
        $this->assertSame('Notes (2).md', $file->keepBothName);
        $this->assertTrue($file->canAddVersion);
        $this->assertNull($file->versionRefusalReason);
        $this->assertSame(701, $file->existingLatestVersionId);
        $this->assertSame(31, $file->existingItem?->id);

        $this->assertTrue($folder->isTaken);
        $this->assertTrue($folder->isFolder);
        $this->assertFalse($folder->canAddVersion);
        $this->assertSame('Reports (2)', $folder->keepBothName);
        $this->assertNull($folder->existingLatestVersionId);
        $this->assertSame(20, $this->checkedFolderNodeId);
    }

    public function testNoNewVersionWithoutTheSpacesWriteRight(): void
    {
        $this->canWriteSpace = false;
        $check = $this->buildService()->checkNames(5, 20, ['Notes.md'])->first();

        $this->assertTrue($check->isTaken);
        $this->assertFalse($check->canAddVersion);
        $this->assertSame('the caller may not change files of this space', $check->versionRefusalReason);
        $this->assertNull($check->existingLatestVersionId);
        $this->assertSame('Notes (2).md', $check->keepBothName);
    }

    public function testNoNewVersionOfASystemFileOrAFileHeldByATransfer(): void
    {
        $systemNode = $this->buildNode(33, DriveNode::NODE_TYPE_FILE, 'system.json', 702);
        $systemNode->isSystem = true;
        $this->assertSame('a system file is not changed by an upload', DriveUploadNameChecksService::findVersionRefusalReason($systemNode, true));
        $movingNode = $this->buildNode(34, DriveNode::NODE_TYPE_FILE, 'moving.pdf', 703);
        $movingNode->lockedByDriveTransferId = 9;
        $this->assertSame('the file is being moved to another space', DriveUploadNameChecksService::findVersionRefusalReason($movingNode, true));
        $this->assertNull(DriveUploadNameChecksService::findVersionRefusalReason($this->buildNode(35, DriveNode::NODE_TYPE_FILE, 'a.txt', 704), true));
    }

    public function testWithoutAFolderTheRootIsChecked(): void
    {
        $this->buildService()->checkNames(5, null, ['Notes.md']);
        $this->assertSame(1, $this->checkedFolderNodeId);
    }

    public function testInvalidNamesAreAnsweredFreeWithoutALookup(): void
    {
        $check = $this->buildService()->checkNames(5, 20, ['a/b'])->first();
        $this->assertFalse($check->isTaken);
        $this->assertSame('a/b', $check->keepBothName);
    }

    public function testNoNamesAreRefused(): void
    {
        $this->expectException(BadRequestException::class);
        $this->buildService()->checkNames(5, 20, []);
    }

    public function testTooManyNamesAreRefused(): void
    {
        $this->expectException(BadRequestException::class);
        $this->buildService()->checkNames(5, 20, array_map(static fn(int $index): string => 'file-' . $index . '.txt', range(1, DriveUploadNameChecksService::MAX_NAMES_PER_CHECK + 1)));
    }

    public function testAPartnerReadsNamesNeverPrincipalKeysOfTheExistingEntry(): void
    {
        $check = $this->buildService()->checkNames(5, 20, ['Notes.md'], DriveCallContext::AUDIENCE_SHARED)->first();
        $existingItem = $check->existingItem;
        $this->assertSame('Ana', $existingItem->createdByName);
        $this->assertSame('Ben', $existingItem->createdOnBehalfOfName);
        $this->assertNull($existingItem->createdByPrincipalKey);
        $this->assertNull($existingItem->createdOnBehalfOfPrincipalKey);
        $this->assertNull($existingItem->trashedByPrincipalKey);

        $internalCheck = $this->buildService()->checkNames(5, 20, ['Notes.md'], DriveCallContext::AUDIENCE_INTERNAL)->first();
        $this->assertSame('account:9', $internalCheck->existingItem->createdByPrincipalKey);
        $this->assertSame('Ana', $internalCheck->existingItem->createdByName);
    }

    public function testAFolderOfAnotherSpaceOrAFileIsNotFound(): void
    {
        $this->expectException(NotFoundException::class);
        $this->buildService()->checkNames(5, 31, ['Notes.md']);
    }

    protected function buildNode(int $id, string $nodeType, string $name, ?int $latestVersionId): DriveNode
    {
        $driveNode = new DriveNode();
        $driveNode->id = $id;
        $driveNode->driveSpaceId = 5;
        $driveNode->parentNodeId = 20;
        $driveNode->nodeType = $nodeType;
        $driveNode->name = $name;
        $driveNode->latestVersionId = $latestVersionId;
        return $driveNode;
    }

    protected function buildService(): DriveUploadNameChecksService
    {
        $test = $this;
        $driveSpace = new DriveSpace();
        $driveSpace->id = 5;
        $driveSpacesService = new class ($driveSpace, fn(): bool => $test->canWriteSpace) extends DriveSpacesService {
            /** @param \Closure(): bool $canWrite */
            public function __construct(protected DriveSpace $testDriveSpace, protected \Closure $canWrite)
            {
            }

            public function requireSpaceWithRight(int $driveSpaceId, string $right = DriveScopeGrant::RIGHT_READ): DriveSpace
            {
                return $this->testDriveSpace;
            }

            public function findSpaceWithRight(int $driveSpaceId, string $right): ?DriveSpace
            {
                return $right === DriveScopeGrant::RIGHT_READ || ($this->canWrite)() ? $this->testDriveSpace : null;
            }
        };
        $driveNodesService = new class ($this) extends DriveNodesService {
            public function __construct(protected UploadNameChecksServiceTest $test)
            {
            }

            public function findRootNode(DriveSpace $driveSpace): ?DriveNode
            {
                return $this->buildFolder(1);
            }

            public function findNodeOfSpace(DriveSpace $driveSpace, int $driveNodeId): ?DriveNode
            {
                return match ($driveNodeId) {
                    20 => $this->buildFolder(20),
                    31 => $this->test->findChild('Notes.md'),
                    default => null,
                };
            }

            public function findChildByName(DriveNode $folderNode, string $name): ?DriveNode
            {
                $this->test->noteCheckedFolder((int)$folderNode->id);
                return $this->test->findChild($name);
            }

            public function findFreeName(?DriveNode $folderNode, string $name): string
            {
                $extensionPosition = strrpos($name, '.');
                return $extensionPosition !== false && $extensionPosition > 0
                    ? substr($name, 0, $extensionPosition) . ' (2)' . substr($name, $extensionPosition)
                    : $name . ' (2)';
            }

            public function findNodeDetails(int $driveNodeId): ?DriveNodeDetails
            {
                $driveNodeDetails = new DriveNodeDetails();
                $driveNodeDetails->item = new DriveNodeListItem();
                $driveNodeDetails->item->id = $driveNodeId;
                $driveNodeDetails->item->createdByPrincipalKey = 'account:9';
                $driveNodeDetails->item->createdOnBehalfOfPrincipalKey = 'account:10';
                $driveNodeDetails->item->trashedByPrincipalKey = 'account:9';
                return $driveNodeDetails;
            }

            protected function buildFolder(int $id): DriveNode
            {
                $folderNode = new DriveNode();
                $folderNode->id = $id;
                $folderNode->driveSpaceId = 5;
                $folderNode->nodeType = DriveNode::NODE_TYPE_FOLDER;
                return $folderNode;
            }
        };
        $driveActorNamesService = new class () extends DriveActorNamesService {
            public function findAccountDisplayNames(array $accountIds): array
            {
                return array_intersect_key([9 => 'Ana', 10 => 'Ben'], array_flip($accountIds));
            }
        };
        return new class ($driveNodesService, $driveSpacesService, $driveActorNamesService) extends DriveUploadNameChecksService {
            public function __construct(
                protected DriveNodesService $testDriveNodesService,
                protected DriveSpacesService $testDriveSpacesService,
                protected DriveActorNamesService $testDriveActorNamesService
            ) {
            }

            protected function getDriveActorNamesService(): DriveActorNamesService
            {
                return $this->testDriveActorNamesService;
            }

            protected function getDriveNodesService(): DriveNodesService
            {
                return $this->testDriveNodesService;
            }

            protected function getDriveSpacesService(): DriveSpacesService
            {
                return $this->testDriveSpacesService;
            }
        };
    }

    public function findChild(string $name): ?DriveNode
    {
        return $this->childrenByName[$name] ?? null;
    }

    public function noteCheckedFolder(int $folderNodeId): void
    {
        $this->checkedFolderNodeId = $folderNodeId;
    }
}
