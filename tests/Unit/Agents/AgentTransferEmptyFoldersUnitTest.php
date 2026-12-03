<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents;

use DDD\Domain\AI\Entities\Connections\AgentConnection;
use DDD\Domain\AI\Entities\Connections\Adapters\AgentConnectionSendResult;
use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Drives\AgentDriveMount;
use DDD\Domain\AI\Entities\Drives\AgentDrivePath;
use DDD\Domain\AI\Entities\Drives\AgentFileTransferPlan;
use DDD\Domain\AI\Libs\Connections\AgentConnectionDriveReach;
use DDD\Domain\AI\Services\Connections\AgentConnectionDriveStepsService;
use DDD\Domain\AI\Services\Connections\AgentConnectionOperation;
use DDD\Domain\AI\Services\Connections\AgentConnectionOperationsService;
use DDD\Domain\CloudDrive\Entities\AI\Transfers\DriveExternalCopyPart;
use DDD\Domain\CloudDrive\Entities\AI\Transfers\DriveExternalTargetFolder;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalItem;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveStoreService;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveAgentStoreService;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveSpacesService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * The agent's copy into a connected drive (`copyFiles`, gated): the plan's empty folders go as folder parts of the
 * same batch step (one approval), below the missing part of the target path; the folders the step made come back as
 * `createdFolderPaths`. A file part keeps its JSON (no `isFolder` key), so an approval of before still matches.
 */
class AgentTransferEmptyFoldersUnitTest extends TestCase
{
    public function testTheEmptyFoldersOfThePlanAreFolderPartsOfTheOneStep(): void
    {
        $service = new class extends ExternalDriveAgentStoreService {
            public ?AgentConnectionOperation $sentOperation = null;

            protected function requireActingAccountId(AgentToolCallProvenance $callProvenance): int
            {
                return 42;
            }

            protected function requireSpaceOfPath(AgentDrivePath $agentDrivePath): DriveSpace
            {
                $driveSpace = new DriveSpace();
                $driveSpace->id = 8223;
                return $driveSpace;
            }

            protected function getSpacesService(): ExternalDriveSpacesService
            {
                return new class extends ExternalDriveSpacesService {
                    public function requireReachOfSpace(DriveSpace $driveSpace, int $accountId, ?AgentToolCallProvenance $callProvenance): AgentConnectionDriveReach
                    {
                        $agentConnection = AgentConnection::newInstance();
                        $agentConnection->id = 5;
                        $agentConnection->displayName = 'Team Drive Test';
                        $driveReach = (new ReflectionClass(AgentConnectionDriveReach::class))->newInstanceWithoutConstructor();
                        $driveReach->agentConnection = $agentConnection;
                        return $driveReach;
                    }
                };
            }

            protected function findDeepestExistingFolder(DriveSpace $driveSpace, AgentConnectionDriveReach $driveReach, AgentDrivePath $targetPath, int $accountId): DriveExternalTargetFolder
            {
                $folderItem = new DriveExternalItem();
                $folderItem->providerItemId = 'folder-ziel';
                $folderItem->path = 'Ziel';
                // "Ziel" exists at the provider, "Neu" below it not yet
                return DriveExternalTargetFolder::of($folderItem, 'Neu');
            }

            protected function getAgentConnectionOperationsService(): AgentConnectionOperationsService
            {
                $service = $this;
                return new class ($service) extends AgentConnectionOperationsService {
                    public function __construct(protected object $recorder)
                    {
                    }

                    public function runOutwardStep(AgentConnectionOperation $agentConnectionOperation): AgentConnectionSendResult
                    {
                        $this->recorder->sentOperation = $agentConnectionOperation;
                        $sendResult = AgentConnectionSendResult::newInstance();
                        foreach (json_decode((string)$agentConnectionOperation->stepArguments->copyPartsJson, true) as $copyPart) {
                            $partPath = ($copyPart['folderPath'] !== '' ? $copyPart['folderPath'] . '/' : '') . $copyPart['name'];
                            $sendResult->folderLines[] = $partPath . '/ → new-folder';
                        }
                        return $sendResult;
                    }
                };
            }
        };
        $targetMount = new AgentDriveMount();
        $targetMount->storeName = CloudDriveAgentDriveStoreService::STORE_NAME;
        $targetMount->mountName = 'gdrive';
        $targetPath = new AgentDrivePath();
        $targetPath->agentDriveMount = $targetMount;
        $targetPath->pathInMount = 'Ziel/Neu';
        $agentFileTransferPlan = new AgentFileTransferPlan();
        $agentFileTransferPlan->targetPath = $targetPath;
        $agentFileTransferPlan->isGatedTarget = true;
        $agentFileTransferPlan->emptyFolderPaths = ['Ziel/Neu/Projekt/Leer', 'Ziel/Neu/Archiv'];

        $agentDriveSaveResult = $service->transferIntoMount(AgentToolCallProvenance::forEvalHarness(null), $agentFileTransferPlan, (new ReflectionClass(CloudDriveAgentDriveStoreService::class))->newInstanceWithoutConstructor());

        $this->assertNotNull($service->sentOperation, 'one step for the folders');
        $this->assertSame(AgentConnectionDriveStepsService::STEP_COPY_BATCH, $service->sentOperation->stepArguments->stepKind);
        $this->assertSame('folder-ziel', $service->sentOperation->stepArguments->parentFolderId);
        $this->assertSame([
            ['name' => 'Leer', 'folderPath' => 'Neu/Projekt', 'isFolder' => true],
            ['name' => 'Archiv', 'folderPath' => 'Neu', 'isFolder' => true],
        ], json_decode((string)$service->sentOperation->stepArguments->copyPartsJson, true), 'below the existing folder, the missing part of the target in front');
        $this->assertStringContainsString('Copy 0 file(s) and 2 empty folder(s) into', $service->sentOperation->approvalSummary);
        $this->assertSame([
            'drivespaces/gdrive/Ziel/Neu/Projekt/Leer',
            'drivespaces/gdrive/Ziel/Neu/Archiv',
        ], $agentDriveSaveResult->createdFolderPaths);
        $this->assertSame([], $agentDriveSaveResult->refusedLines);
        $this->assertSame([], $agentDriveSaveResult->savedFiles?->getElements() ?? []);
    }

    public function testAFilePartKeepsItsStepJson(): void
    {
        $driveExternalCopyPart = DriveExternalCopyPart::ofProviderItem('a.pdf', 'p1', '3');
        $driveExternalCopyPart->folderPath = 'x';
        $this->assertSame(['name' => 'a.pdf', 'folderPath' => 'x', 'sourceItemId' => 'p1', 'sourceRevisionId' => '3'], $driveExternalCopyPart->toStepPart());
        $this->assertSame(['name' => 'b.pdf', 'folderPath' => 'y', 'sourceItemId' => 'p2'], DriveExternalCopyPart::ofSourceItemInFolder('b.pdf', 'y', 'p2')->toStepPart(), 'a copy inside one drive sends no revision');
        $this->assertSame(['name' => 'Leer', 'folderPath' => 'Projekt', 'isFolder' => true], DriveExternalCopyPart::ofFolder('Leer', 'Projekt')->toStepPart());
    }
}
