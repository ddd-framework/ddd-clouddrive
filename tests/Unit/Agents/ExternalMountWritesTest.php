<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents;

use DDD\Domain\AI\Entities\Connections\AgentConnection;
use DDD\Domain\AI\Entities\Connections\AgentConnectionAction;
use DDD\Domain\AI\Entities\Connections\Adapters\AgentConnectionSendResult;
use DDD\Domain\AI\Entities\Connections\AgentConnectionPermission;
use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Drives\AgentDriveMount;
use DDD\Domain\AI\Entities\Drives\AgentDrivePath;
use DDD\Domain\AI\Libs\Connections\AgentConnectionDriveReach;
use DDD\Domain\AI\Services\Connections\AgentConnectionDriveStepsService;
use DDD\Domain\AI\Services\Connections\AgentConnectionOperation;
use DDD\Domain\AI\Services\Connections\AgentConnectionOperationsService;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalItem;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Exceptions\DriveUnsafeNodeNameException;
use DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveStoreService;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveAgentStoreService;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveContentService;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveSpacesService;
use DDD\Infrastructure\Exceptions\BadRequestException;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Every write the agent makes through a mount of a connected drive (a new folder, a rename, a move, the trash) is ONE
 * outward step of the connection with the item and the folder named (`itemId`, `parentFolderId`), so ddd-agents'
 * gate applies the FILES level of the place; no write goes to the provider beside it.
 */
class ExternalMountWritesTest extends TestCase
{
    public function testANewFolderIsTheStepCreateFolderInItsFolder(): void
    {
        $service = static::buildService();
        $resultLine = $service->createFolderInMount(AgentToolCallProvenance::forEvalHarness(null), static::path('Reports'), '2027', 'createDriveFolder');

        $agentConnectionOperation = $service->sentOperations[0];
        $this->assertSame(AgentConnectionDriveStepsService::STEP_CREATE_FOLDER, $agentConnectionOperation->stepArguments->stepKind);
        $this->assertSame('folder-reports', $agentConnectionOperation->stepArguments->parentFolderId, 'the place of the folder decides');
        $this->assertSame('2027', $agentConnectionOperation->stepArguments->fileName);
        $this->assertSame(AgentConnectionAction::OPERATION_CREATE, $agentConnectionOperation->operation);
        $this->assertSame(AgentConnectionPermission::CAPABILITY_FILES, $agentConnectionOperation->capability);
        $this->assertSame('createDriveFolder', $agentConnectionOperation->toolName);
        $this->assertStringContainsString('Create the folder drivespaces/gdrive/Reports/2027 (Team drive)', (string)$agentConnectionOperation->approvalSummary);
        $this->assertSame(['Reports'], $service->forgottenListings, 'the next listing reads the folder again');
        $this->assertSame('- drivespaces/gdrive/Reports/2027/', $resultLine);
    }

    public function testARenameAndAMoveNameTheItemAndTheTarget(): void
    {
        $service = static::buildService();
        $service->renameItemInMount(AgentToolCallProvenance::forEvalHarness(null), static::path('Reports/Plan.txt'), 'Plan 2027.txt', 'organizeDriveFiles');
        $service->moveItemInMount(AgentToolCallProvenance::forEvalHarness(null), static::path('Reports/Plan.txt'), static::path('Archive'), 'organizeDriveFiles');

        [$renameOperation, $moveOperation] = $service->sentOperations;
        $this->assertSame(AgentConnectionDriveStepsService::STEP_RENAME, $renameOperation->stepArguments->stepKind);
        $this->assertSame('file-plan', $renameOperation->stepArguments->itemId);
        $this->assertSame('Plan 2027.txt', $renameOperation->stepArguments->fileName);
        $this->assertSame(AgentConnectionAction::OPERATION_UPDATE, $renameOperation->operation);
        $this->assertSame(AgentConnectionDriveStepsService::STEP_MOVE, $moveOperation->stepArguments->stepKind);
        $this->assertSame('file-plan', $moveOperation->stepArguments->itemId);
        $this->assertSame('folder-archive', $moveOperation->stepArguments->parentFolderId, 'both places count for a move');
    }

    public function testTheTrashIsADeleteOfThePlace(): void
    {
        $service = static::buildService();
        $resultLine = $service->trashItemInMount(AgentToolCallProvenance::forEvalHarness(null), static::path('Reports/Plan.txt'), 'trashDriveFiles');
        $this->assertSame(AgentConnectionDriveStepsService::STEP_TRASH, $service->sentOperations[0]->stepArguments->stepKind);
        $this->assertSame(AgentConnectionAction::OPERATION_DELETE, $service->sentOperations[0]->operation);
        $this->assertSame('file-plan', $service->sentOperations[0]->stepArguments->itemId);
        $this->assertStringContainsString('trashed drivespaces/gdrive/Reports/Plan.txt', $resultLine);
    }

    public function testTheTopFolderAFolderIntoItselfAndAnUnsafeNameSendNothing(): void
    {
        $service = static::buildService();
        foreach ([
            fn () => $service->trashItemInMount(AgentToolCallProvenance::forEvalHarness(null), static::path(''), 'trashDriveFiles'),
            fn () => $service->moveItemInMount(AgentToolCallProvenance::forEvalHarness(null), static::path('Reports'), static::path('Reports/Sub'), 'organizeDriveFiles'),
            fn () => $service->renameItemInMount(AgentToolCallProvenance::forEvalHarness(null), static::path('Reports/Plan.txt'), "Invoice\u{202E}fdp.exe", 'organizeDriveFiles'),
        ] as $refusedWrite) {
            try {
                $refusedWrite();
                $this->fail('refused');
            } catch (BadRequestException $refusal) {
                $this->assertNotSame('', $refusal->getMessage());
            }
        }
        $this->assertSame([], $service->sentOperations);
        $this->expectException(DriveUnsafeNodeNameException::class);
        $service->createFolderInMount(AgentToolCallProvenance::forEvalHarness(null), static::path('Reports'), "x\u{200B}", 'createDriveFolder');
    }

    protected static function path(string $pathInMount): AgentDrivePath
    {
        $agentDriveMount = new AgentDriveMount();
        $agentDriveMount->storeName = CloudDriveAgentDriveStoreService::STORE_NAME;
        $agentDriveMount->mountName = 'gdrive';
        $agentDriveMount->spaceKey = 'external/101';
        $agentDriveMount->mode = AgentDriveMount::MODE_WRITE_WITH_CONSENT;
        $agentDrivePath = new AgentDrivePath();
        $agentDrivePath->agentDriveMount = $agentDriveMount;
        $agentDrivePath->pathInMount = $pathInMount;
        $agentDrivePath->argument = 'drivespaces/gdrive/' . $pathInMount;
        return $agentDrivePath;
    }

    protected static function buildService(): ExternalDriveAgentStoreService
    {
        return new class extends ExternalDriveAgentStoreService {
            /** @var AgentConnectionOperation[] */
            public array $sentOperations = [];

            /** @var string[] */
            public array $forgottenListings = [];

            /** @var array<string, array{0: string, 1: bool, 2: ?string}> path => provider id, folder, parent */
            public const array ITEMS = [
                '' => ['root-a', true, null],
                'Reports' => ['folder-reports', true, 'root-a'],
                'Reports/Sub' => ['folder-sub', true, 'folder-reports'],
                'Reports/Plan.txt' => ['file-plan', false, 'folder-reports'],
                'Archive' => ['folder-archive', true, 'root-a'],
            ];

            protected function requireActingAccountId(AgentToolCallProvenance $callProvenance): int
            {
                return 5;
            }

            protected function requireSpaceOfPath(AgentDrivePath $agentDrivePath): DriveSpace
            {
                $driveSpace = new DriveSpace();
                $driveSpace->id = 101;
                return $driveSpace;
            }

            protected function resolveItem(DriveSpace $driveSpace, AgentConnectionDriveReach $driveReach, AgentDrivePath $agentDrivePath, int $accountId): DriveExternalItem
            {
                return static::buildItem(trim((string)$agentDrivePath->pathInMount, '/'));
            }

            public static function buildItem(string $path): DriveExternalItem
            {
                [$providerItemId, $isFolder, $parentProviderItemId] = static::ITEMS[$path];
                $driveExternalItem = new DriveExternalItem();
                $driveExternalItem->id = crc32($path) % 1000 + 1;
                $driveExternalItem->providerItemId = $providerItemId;
                $driveExternalItem->parentProviderItemId = $parentProviderItemId;
                $driveExternalItem->path = $path;
                $driveExternalItem->kind = $isFolder ? 'FOLDER' : 'FILE';
                $driveExternalItem->mimeType = $isFolder ? 'application/vnd.google-apps.folder' : 'text/plain';
                return $driveExternalItem;
            }

            protected function getSpacesService(): ExternalDriveSpacesService
            {
                return new class extends ExternalDriveSpacesService {
                    public function requireReachOfSpace(DriveSpace $driveSpace, int $accountId, ?AgentToolCallProvenance $callProvenance): AgentConnectionDriveReach
                    {
                        $agentConnection = AgentConnection::newInstance();
                        $agentConnection->id = 41;
                        $agentConnection->displayName = 'Team drive';
                        $driveReach = (new ReflectionClass(AgentConnectionDriveReach::class))->newInstanceWithoutConstructor();
                        $driveReach->agentConnection = $agentConnection;
                        return $driveReach;
                    }
                };
            }

            protected function getContentService(): ExternalDriveContentService
            {
                $recorder = $this;
                return new class ($recorder) extends ExternalDriveContentService {
                    public function __construct(protected object $recorder)
                    {
                    }

                    public function forgetFolderListing(DriveSpace $driveSpace, DriveExternalItem $folderItem): void
                    {
                        $this->recorder->forgottenListings[] = (string)$folderItem->path;
                    }

                    public function requireItemByPath(DriveSpace $driveSpace, AgentConnectionDriveReach $driveReach, string $path, int $actingAccountId): DriveExternalItem
                    {
                        throw new \DDD\Infrastructure\Exceptions\NotFoundException('not listed yet');
                    }

                    public function findItemById(DriveSpace $driveSpace, int $driveExternalItemId): ?DriveExternalItem
                    {
                        return null;
                    }
                };
            }

            protected function getAgentConnectionOperationsService(): AgentConnectionOperationsService
            {
                $recorder = $this;
                return new class ($recorder) extends AgentConnectionOperationsService {
                    public function __construct(protected object $recorder)
                    {
                    }

                    public function runOutwardStep(AgentConnectionOperation $agentConnectionOperation): AgentConnectionSendResult
                    {
                        $this->recorder->sentOperations[] = $agentConnectionOperation;
                        return AgentConnectionSendResult::newInstance();
                    }
                };
            }
        };
    }
}
