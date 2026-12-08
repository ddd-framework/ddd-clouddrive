<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\External;

use DDD\Domain\AI\Entities\Connections\Adapters\AgentConnectionDriveItem;
use DDD\Domain\AI\Entities\Connections\Adapters\AgentConnectionSendResult;
use DDD\Domain\AI\Entities\Connections\AgentConnectionStepArguments;
use DDD\Domain\AI\Libs\Connections\AgentConnectionDriveReach;
use DDD\Domain\AI\Services\Connections\AgentConnectionDriveStepsService;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalBulkItemResult;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalItem;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalItemDetails;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalItems;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveAdminService;
use DDD\Domain\CloudDrive\Services\DriveSpacesService;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveExternalItemsBulkResponseDto;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * "Copy to" of a connected drive (`items/copy`): the copy names, the parts of a folder's batch steps (50 per step), the
 * folder made first, empty folders below it as folder parts, the files refused per line, an item of another drive or into itself skipped; the totals of the
 * answer. The provider and the gate are replaced: the steps the service would send are recorded.
 */
class ExternalDriveCopyUnitTest extends TestCase
{
    public function testTheCopyNameOnlyWhenTheNameIsTaken(): void
    {
        $this->assertSame('Bericht.pdf', DriveSpacesService::findFreeCopyName('Bericht.pdf', true, ['Plan.pdf'], '%name% (Kopie)', '%name% (Kopie %number%)'));
        $this->assertSame('Bericht (Kopie).pdf', DriveSpacesService::findFreeCopyName('Bericht.pdf', true, ['Bericht.pdf'], '%name% (Kopie)', '%name% (Kopie %number%)'));
        $this->assertSame('Bericht (Kopie 3).pdf', DriveSpacesService::findFreeCopyName('Bericht.pdf', true, ['Bericht.pdf', 'Bericht (Kopie).pdf', 'Bericht (Kopie 2).pdf'], '%name% (Kopie)', '%name% (Kopie %number%)'));
        $this->assertSame('Q1.2026 (copy)', DriveSpacesService::findFreeCopyName('Q1.2026', false, ['Q1.2026'], '%name% (copy)', '%name% (copy %number%)'), 'a folder keeps its dots');
        $this->assertSame('.env (copy)', DriveSpacesService::findFreeCopyName('.env', true, ['.env'], '%name% (copy)', '%name% (copy %number%)'), 'a leading dot is no extension');
    }

    public function testAFolderGoesAsItsFolderAndBatchesOfItsFilesAndEveryItemAnswers(): void
    {
        $service = static::buildRecordingService();
        $service->items[1] = static::buildItem(1, 'target', 'Ziel', true, 'root');
        $service->items[2] = static::buildItem(2, 'folder-a', 'Projekt', true, 'root');
        $service->items[3] = static::buildItem(3, 'file-b', 'Bericht.pdf', false, 'root');
        $service->items[4] = static::buildItem(4, 'file-x', 'fremd.pdf', false, 'root', 99);
        $service->items[5] = static::buildItem(5, 'folder-c', 'Ober', true, 'root');
        // the target holds "Bericht.pdf" already: its copy takes the copy name; "Projekt" is free there
        $service->children['target'] = [static::buildItem(10, 'file-old', 'Bericht.pdf', false, 'target'), static::buildItem(11, 'folder-c', 'Ober', true, 'target')];
        $projectFiles = [];
        for ($index = 1; $index <= 60; $index++) {
            $projectFiles[] = static::buildItem(100 + $index, 'p' . $index, sprintf('datei-%02d.txt', $index), false, 'folder-a');
        }
        $projectFiles[] = static::buildItem(200, 'locked-1', 'locked.txt', false, 'folder-a');
        $projectFiles[] = static::buildItem(201, 'sub', 'Unterordner', true, 'folder-a');
        $service->children['folder-a'] = $projectFiles;
        $service->children['sub'] = [static::buildItem(202, 'deep', 'tief.md', false, 'sub')];

        $results = $service->copyItems(7, [2, 3, 4, 1], 42, 1, '%name% (Kopie)', '%name% (Kopie %number%)');
        $byId = [];
        foreach ($results->getElements() as $result) {
            $byId[$result->driveExternalItemId] = $result;
        }
        $this->assertTrue($byId[2]->isOk);
        $this->assertSame(61, $byId[2]->copiedFileCount, '60 files and the one below the sub folder');
        $this->assertSame(['Projekt/locked.txt: the drive refused (403)'], $byId[2]->refusedLines);
        $this->assertTrue($byId[3]->isOk);
        $this->assertSame(1, $byId[3]->copiedFileCount);
        $this->assertFalse($byId[4]->isOk, 'an item of another drive');
        $this->assertSame(DriveExternalBulkItemResult::REASON_INVALID, $byId[4]->reasonCode);
        $this->assertFalse($byId[1]->isOk, 'a folder is not copied into itself');
        $this->assertSame(DriveExternalBulkItemResult::REASON_INVALID, $byId[1]->reasonCode);

        $stepKinds = array_map(static fn(AgentConnectionStepArguments $stepArguments): string => (string)$stepArguments->stepKind, $service->sentSteps);
        $this->assertSame([
            AgentConnectionDriveStepsService::STEP_CREATE_FOLDER,
            AgentConnectionDriveStepsService::STEP_COPY_BATCH,
            AgentConnectionDriveStepsService::STEP_COPY_BATCH,
            AgentConnectionDriveStepsService::STEP_COPY_BATCH,
        ], $stepKinds, 'the folder first, then 62 files in batches of 50 + 12, then the single file');
        $this->assertSame('Projekt', $service->sentSteps[0]->fileName);
        $this->assertSame('target', $service->sentSteps[0]->parentFolderId);
        $firstBatch = json_decode((string)$service->sentSteps[1]->copyPartsJson, true);
        $this->assertCount(AgentConnectionDriveStepsService::MAXIMUM_COPY_PARTS, $firstBatch);
        $secondBatch = json_decode((string)$service->sentSteps[2]->copyPartsJson, true);
        $this->assertCount(12, $secondBatch);
        $this->assertContains(['name' => 'tief.md', 'folderPath' => 'Projekt/Unterordner', 'sourceItemId' => 'deep'], array_merge($firstBatch, $secondBatch), 'a file below a sub folder carries its folder path');
        $fileBatch = json_decode((string)$service->sentSteps[3]->copyPartsJson, true);
        $this->assertSame([['name' => 'Bericht (Kopie).pdf', 'folderPath' => '', 'sourceItemId' => 'file-b']], $fileBatch);

        $responseDto = DriveExternalItemsBulkResponseDto::ofResults($results);
        $this->assertSame(2, $responseDto->okCount);
        $this->assertSame(2, $responseDto->skippedCount);
        $this->assertSame(62, $responseDto->copiedFileCount);
        $this->assertSame(['Projekt/locked.txt: the drive refused (403)'], $responseDto->refusedLines);
    }

    public function testEmptyFoldersBelowACopiedFolderGoAsFolderPartsOfItsBatch(): void
    {
        $service = static::buildRecordingService();
        $service->items[1] = static::buildItem(1, 'target', 'Ziel', true, 'root');
        $service->items[2] = static::buildItem(2, 'folder-a', 'Projekt', true, 'root');
        $service->items[3] = static::buildItem(3, 'folder-e', 'Leer', true, 'root');
        $service->children['target'] = [];
        $service->children['folder-a'] = [
            static::buildItem(20, 'file-1', 'plan.txt', false, 'folder-a'),
            static::buildItem(21, 'empty-1', 'Archiv', true, 'folder-a'),
            static::buildItem(22, 'outer', 'Außen', true, 'folder-a'),
        ];
        // a folder holding only an empty folder: the inner one is the folder part, it makes the outer one too
        $service->children['outer'] = [static::buildItem(23, 'inner', 'Innen', true, 'outer')];
        $service->children['inner'] = [];

        $results = $service->copyItems(7, [2, 3], 42, 1, '%name% (Kopie)', '%name% (Kopie %number%)');
        $byId = [];
        foreach ($results->getElements() as $result) {
            $byId[$result->driveExternalItemId] = $result;
        }
        $this->assertTrue($byId[2]->isOk);
        $this->assertSame(1, $byId[2]->copiedFileCount, 'folder parts are no files');
        $this->assertSame([], $byId[2]->refusedLines);
        $this->assertTrue($byId[3]->isOk, 'a selected empty folder: its own step, no batch');
        $this->assertSame(0, $byId[3]->copiedFileCount);

        $stepKinds = array_map(static fn(AgentConnectionStepArguments $stepArguments): string => (string)$stepArguments->stepKind, $service->sentSteps);
        $this->assertSame([
            AgentConnectionDriveStepsService::STEP_CREATE_FOLDER,
            AgentConnectionDriveStepsService::STEP_COPY_BATCH,
            AgentConnectionDriveStepsService::STEP_CREATE_FOLDER,
        ], $stepKinds);
        $batch = json_decode((string)$service->sentSteps[1]->copyPartsJson, true);
        $this->assertSame([
            ['name' => 'Archiv', 'folderPath' => 'Projekt', 'isFolder' => true],
            ['name' => 'Innen', 'folderPath' => 'Projekt/Außen', 'isFolder' => true],
            ['name' => 'plan.txt', 'folderPath' => 'Projekt', 'sourceItemId' => 'file-1'],
        ], $batch, 'the empty folders as folder parts beside the file, in the walk\'s order');
        $this->assertSame('Leer', $service->sentSteps[2]->fileName);
    }

    public function testAStoredNameWithATextDirectionCharacterIsNotCopiedAsItsCopyWouldBeANewName(): void
    {
        $service = static::buildRecordingService();
        $service->items[1] = static::buildItem(1, 'target', 'Ziel', true, 'root');
        $service->items[2] = static::buildItem(2, 'file-s', "Invoice\u{202E}fdp.exe", false, 'root');
        $service->items[3] = static::buildItem(3, 'folder-a', 'Projekt', true, 'root');
        $service->children['target'] = [];
        $service->children['folder-a'] = [
            static::buildItem(20, 'file-1', 'plan.txt', false, 'folder-a'),
            static::buildItem(21, 'file-2', "Bild\u{2067}gpj.svg", false, 'folder-a'),
            static::buildItem(22, 'folder-x', "Alt\u{200B}", true, 'folder-a'),
        ];
        $service->children['folder-x'] = [static::buildItem(23, 'file-3', 'inner.txt', false, 'folder-x')];

        $results = $service->copyItems(7, [2, 3], 42, 1, '%name% (Kopie)', '%name% (Kopie %number%)');
        $byId = [];
        foreach ($results->getElements() as $result) {
            $byId[$result->driveExternalItemId] = $result;
        }
        $this->assertFalse($byId[2]->isOk);
        $this->assertSame(DriveExternalBulkItemResult::REASON_NAME_UNSAFE_CHARACTERS, $byId[2]->reasonCode);
        $this->assertStringContainsString('Invoice<U+202E>fdp.exe', (string)$byId[2]->reason);
        $this->assertTrue($byId[3]->isOk);
        $this->assertSame(1, $byId[3]->copiedFileCount, 'only the clean file of the folder');
        $this->assertCount(2, $byId[3]->refusedLines);
        $this->assertStringStartsWith('Projekt/Alt<U+200B>: not copied, ', $byId[3]->refusedLines[0], 'a folder with such a name is left out with everything below it');
        $this->assertStringStartsWith('Projekt/Bild<U+2067>gpj.svg: not copied, ', $byId[3]->refusedLines[1]);
        $batch = json_decode((string)$service->sentSteps[1]->copyPartsJson, true);
        $this->assertSame([['name' => 'plan.txt', 'folderPath' => 'Projekt', 'sourceItemId' => 'file-1']], $batch);
        foreach ($service->sentSteps as $stepArguments) {
            $this->assertSame(0, preg_match(\DDD\Domain\CloudDrive\Entities\Nodes\DriveNode::UNSAFE_NAME_CHARACTERS_PATTERN, (string)$stepArguments->fileName . (string)$stepArguments->copyPartsJson), 'no step carries such a name');
        }
    }

    public function testATargetTheProviderDoesNotLetChangeIsTheDs22Refusal(): void
    {
        $service = new class extends ExternalDriveAdminService {
            public function callRequireProviderAllowsEdit(DriveExternalItem $driveExternalItem): void
            {
                $this->requireProviderAllowsEdit($driveExternalItem);
            }

            protected function getSpacesService(): \DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveSpacesService
            {
                return new class extends \DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveSpacesService {
                    public function findBindingOfSpace(int $driveSpaceId): ?\DDD\Domain\CloudDrive\Entities\External\DriveExternalSpace
                    {
                        $driveExternalSpace = new \DDD\Domain\CloudDrive\Entities\External\DriveExternalSpace();
                        $driveExternalSpace->agentConnectionId = 5;
                        return $driveExternalSpace;
                    }
                };
            }
        };
        $readOnlyFolder = static::buildItem(328, 'folder-r', 'Rechnungen 2026', true, 'root');
        $readOnlyFolder->canEdit = false;
        try {
            $service->callRequireProviderAllowsEdit($readOnlyFolder);
            $this->fail('a read-only target is refused');
        } catch (\DDD\Domain\CloudDrive\Exceptions\DriveExternalAccessDeniedAtProviderException $refusal) {
            $this->assertSame('ACCESS_DENIED_AT_PROVIDER', $refusal->reasonCode);
            $this->assertSame(5, $refusal->agentConnectionId);
            $this->assertSame(7, $refusal->driveSpaceId);
            $this->assertSame(328, $refusal->driveExternalItemId);
        }
    }

    /** The admin service with the provider and the gate replaced: it records the steps it would send */
    protected static function buildRecordingService(): ExternalDriveAdminService
    {
        return new class extends ExternalDriveAdminService {
            /** @var array<int, AgentConnectionStepArguments> */
            public array $sentSteps = [];

            /** @var array<int, DriveExternalItem> */
            public array $items = [];

            /** @var array<string, DriveExternalItem[]> provider folder id => children */
            public array $children = [];

            public function requireSpace(int $driveSpaceId): DriveSpace
            {
                $driveSpace = new DriveSpace();
                $driveSpace->id = $driveSpaceId;
                return $driveSpace;
            }

            protected function requireReach(DriveSpace $driveSpace, int $accountId): AgentConnectionDriveReach
            {
                return (new ReflectionClass(AgentConnectionDriveReach::class))->newInstanceWithoutConstructor();
            }

            protected function requireLevelFor(AgentConnectionDriveReach $driveReach, int $accountId, string $operation, ?DriveSpace $driveSpace = null, ?DriveExternalItem $placeItem = null, ?DriveExternalItem $targetFolderItem = null): string
            {
                return 'WRITE';
            }

            public function findAgentMountName(DriveSpace $driveSpace, int $accountId): string
            {
                return 'drive';
            }

            protected function requireFolderOfSpace(DriveSpace $driveSpace, AgentConnectionDriveReach $driveReach, int $accountId, ?int $folderItemId): DriveExternalItem
            {
                return $this->items[$folderItemId];
            }

            protected function requireItem(int $driveExternalItemId): DriveExternalItem
            {
                return $this->items[$driveExternalItemId] ?? throw new \DDD\Infrastructure\Exceptions\NotFoundException('Item not found.');
            }

            protected function findFreshChildren(DriveSpace $driveSpace, AgentConnectionDriveReach $driveReach, DriveExternalItem $folderItem, int $accountId): DriveExternalItems
            {
                $driveExternalItems = new DriveExternalItems();
                foreach ($this->children[(string)$folderItem->providerItemId] ?? [] as $childItem) {
                    $driveExternalItems->add($childItem);
                }
                return $driveExternalItems;
            }

            protected function isItemInsideFolder(DriveSpace $driveSpace, DriveExternalItem $candidateItem, DriveExternalItem $folderItem): bool
            {
                return (string)$candidateItem->providerItemId === (string)$folderItem->providerItemId
                    || (string)$candidateItem->parentProviderItemId === (string)$folderItem->providerItemId;
            }

            protected function runPersonStep(AgentConnectionDriveReach $driveReach, int $accountId, string $operation, string $actionName, AgentConnectionStepArguments $stepArguments): AgentConnectionSendResult
            {
                $this->sentSteps[] = $stepArguments;
                $sendResult = AgentConnectionSendResult::newInstance();
                if ($stepArguments->stepKind === AgentConnectionDriveStepsService::STEP_COPY_BATCH) {
                    foreach (json_decode((string)$stepArguments->copyPartsJson, true) as $copyPart) {
                        $partPath = ($copyPart['folderPath'] !== '' ? $copyPart['folderPath'] . '/' : '') . $copyPart['name'];
                        if (($copyPart['isFolder'] ?? false) === true) {
                            $sendResult->folderLines[] = $partPath . '/ → new-folder';
                        } elseif (str_starts_with($copyPart['name'], 'locked')) {
                            $sendResult->refusedLines[] = $partPath . ': the drive refused (403)';
                        } else {
                            $sendResult->writtenLines[] = $partPath . ' → new-' . $copyPart['sourceItemId'];
                        }
                    }
                }
                return $sendResult;
            }

            protected function findCopiedItem(DriveSpace $driveSpace, AgentConnectionDriveReach $driveReach, DriveExternalItem $targetFolderItem, int $accountId, string $copyName): ?DriveExternalItem
            {
                return null;
            }

            protected function buildItemDetails(DriveSpace $driveSpace, DriveExternalItem $driveExternalItem, string $level, ?string $agentMountName = null): DriveExternalItemDetails
            {
                return new DriveExternalItemDetails();
            }
        };
    }

    protected static function buildItem(int $id, string $providerItemId, string $displayName, bool $isFolder, string $parentProviderItemId, int $driveSpaceId = 7): DriveExternalItem
    {
        $driveExternalItem = new DriveExternalItem();
        $driveExternalItem->id = $id;
        $driveExternalItem->driveSpaceId = $driveSpaceId;
        $driveExternalItem->providerItemId = $providerItemId;
        $driveExternalItem->parentProviderItemId = $parentProviderItemId;
        $driveExternalItem->displayName = $displayName;
        $driveExternalItem->kind = $isFolder ? AgentConnectionDriveItem::KIND_FOLDER : AgentConnectionDriveItem::KIND_FILE;
        $driveExternalItem->canEdit = true;
        return $driveExternalItem;
    }
}
