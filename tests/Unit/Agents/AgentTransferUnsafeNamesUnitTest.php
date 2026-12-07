<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents;

use DDD\Domain\AI\Entities\Connections\AgentConnection;
use DDD\Domain\AI\Entities\Connections\Adapters\AgentConnectionSendResult;
use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Drives\AgentDriveMount;
use DDD\Domain\AI\Entities\Drives\AgentDrivePath;
use DDD\Domain\AI\Entities\Drives\AgentFileTransferPart;
use DDD\Domain\AI\Entities\Drives\AgentFileTransferPlan;
use DDD\Domain\AI\Libs\Connections\AgentConnectionDriveReach;
use DDD\Domain\AI\Services\Connections\AgentConnectionOperation;
use DDD\Domain\AI\Services\Connections\AgentConnectionOperationsService;
use DDD\Domain\CloudDrive\Entities\AI\Transfers\DriveExternalCopyPart;
use DDD\Domain\CloudDrive\Entities\AI\Transfers\DriveExternalTargetFolder;
use DDD\Domain\CloudDrive\Entities\AI\Transfers\DriveTransferSource;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalItem;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Exceptions\DriveUnsafeNodeNameException;
use DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveStoreService;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveAgentStoreService;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveSpacesService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * The agent's copy into a connected drive (`copyFiles`, one gated step): every name the provider would create (a
 * file's name, the folders below the target, the missing folders of the target path, the plan's empty folders) meets
 * the drive service's character rule before the card; a file stored under such a name is not copied (a refused line,
 * the source keeps its name). Every name and path on the card and in the result is written as `<U+202E>`; a clean card
 * reads as before, so its hash does not change.
 */
class AgentTransferUnsafeNamesUnitTest extends TestCase
{
    protected const string SPOOFED_NAME = "Invoice\u{202E}fdp.exe";

    public function testAStoredNameWithATextDirectionCharacterIsNotCopiedAndNeverReachesTheCard(): void
    {
        $service = static::buildRecordingService('Ziel', '');
        $agentFileTransferPlan = static::buildPlan('Ziel', ['Bericht.pdf' => 'Ziel', self::SPOOFED_NAME => 'Ziel', 'Plan.pdf' => "Ziel/Q\u{2066}1"]);
        $agentFileTransferPlan->emptyFolderPaths = ["Ziel/Leer\u{200B}"];

        $agentDriveSaveResult = $service->transferIntoMount(AgentToolCallProvenance::forEvalHarness(null), $agentFileTransferPlan, static::buildOwnDriveStore());

        $this->assertNotNull($service->sentOperation, 'the clean file still goes');
        $this->assertSame(['Bericht.pdf'], $service->snapshotNames, 'no snapshot of a refused name is made');
        $this->assertSame([['name' => 'Bericht.pdf', 'folderPath' => '', 'contentReference' => 'driveBlob/1']], json_decode((string)$service->sentOperation->stepArguments->copyPartsJson, true));
        $this->assertCount(3, $agentDriveSaveResult->refusedLines);
        $this->assertStringContainsString('Invoice<U+202E>fdp.exe', $agentDriveSaveResult->refusedLines[0]);
        $this->assertStringContainsString('not copied', $agentDriveSaveResult->refusedLines[0]);
        $this->assertStringContainsString('(U+202E)', $agentDriveSaveResult->refusedLines[0]);
        $this->assertStringContainsString('Q<U+2066>1', $agentDriveSaveResult->refusedLines[1], 'a source folder below the target is a new folder name');
        $this->assertStringContainsString('Leer<U+200B>/: not made', $agentDriveSaveResult->refusedLines[2], 'an empty folder of the plan is a new name too');
        foreach ([...$agentDriveSaveResult->refusedLines, $service->sentOperation->approvalSummary, $service->sentOperation->approvalContent] as $shownLine) {
            $this->assertSame(0, preg_match(DriveNode::UNSAFE_NAME_CHARACTERS_PATTERN, $shownLine), $shownLine);
        }
    }

    public function testACleanCardReadsExactlyAsBefore(): void
    {
        $service = static::buildRecordingService('Ziel', '');
        $agentFileTransferPlan = static::buildPlan('Ziel', ['Bericht.pdf' => 'Ziel', 'Plan 2026.pdf' => 'Ziel']);

        $agentDriveSaveResult = $service->transferIntoMount(AgentToolCallProvenance::forEvalHarness(null), $agentFileTransferPlan, static::buildOwnDriveStore());

        $this->assertSame([], $agentDriveSaveResult->refusedLines);
        $this->assertSame('Copy 2 file(s) into drivespaces/gdrive/Ziel (Team Drive Test)', $service->sentOperation->approvalSummary, 'the bytes of before: its hash is unchanged');
        $this->assertSame('Copies: Bericht.pdf, Plan 2026.pdf. Names that exist there already are not overwritten.', $service->sentOperation->approvalContent);
    }

    public function testAJoinerInsideANameIsCopiedAndWrittenVisiblyOnTheCardOnly(): void
    {
        $persianName = "\u{0646}\u{0627}\u{0645}\u{0647}\u{200C}\u{0647}\u{0627}.pdf";
        $service = static::buildRecordingService('Ziel', '');

        $agentDriveSaveResult = $service->transferIntoMount(AgentToolCallProvenance::forEvalHarness(null), static::buildPlan('Ziel', [$persianName => 'Ziel']), static::buildOwnDriveStore());

        $this->assertSame([], $agentDriveSaveResult->refusedLines, 'a joiner inside a name is allowed');
        $this->assertSame($persianName, json_decode((string)$service->sentOperation->stepArguments->copyPartsJson, true)[0]['name'], 'the provider gets the name as it is');
        $this->assertStringContainsString("\u{0646}\u{0627}\u{0645}\u{0647}<U+200C>\u{0647}\u{0627}.pdf", $service->sentOperation->approvalContent, 'the card writes it as every drive card does since 0.15.8');
    }

    public function testAStoredTargetFolderIsShownEscapedAndAMissingOneWithSuchACharacterRefusesTheWholeCopy(): void
    {
        // a legacy folder of the drive as the target: the card shows it visibly
        $service = static::buildRecordingService("Rechnungen\u{202E}", '');
        $service->transferIntoMount(AgentToolCallProvenance::forEvalHarness(null), static::buildPlan("Rechnungen\u{202E}", ['Bericht.pdf' => "Rechnungen\u{202E}"]), static::buildOwnDriveStore());
        $this->assertSame('Copy 1 file(s) into drivespaces/gdrive/Rechnungen<U+202E> (Team Drive Test)', $service->sentOperation->approvalSummary);

        // a folder of the target path the step would create: refused before any card or provider call
        $service = static::buildRecordingService('Ziel', "Neu\u{202E}");
        try {
            $service->transferIntoMount(AgentToolCallProvenance::forEvalHarness(null), static::buildPlan("Ziel/Neu\u{202E}", ['Bericht.pdf' => "Ziel/Neu\u{202E}"]), static::buildOwnDriveStore());
            $this->fail('a new target folder with a text-direction character was accepted');
        } catch (DriveUnsafeNodeNameException $refusal) {
            $this->assertSame(DriveNode::UNSAFE_NAME_CHARACTERS_REASON_CODE, $refusal->reasonCode);
            $this->assertStringContainsString('nothing was copied', $refusal->getMessage());
            $this->assertSame(0, preg_match(DriveNode::UNSAFE_NAME_CHARACTERS_PATTERN, $refusal->getMessage()));
        }
        $this->assertNull($service->sentOperation);
        $this->assertSame([], $service->snapshotNames);
    }

    public function testTheCharacterRuleOfPaths(): void
    {
        $this->assertNull(ExternalDriveAgentStoreService::findUnsafeNewPathReason(''));
        $this->assertNull(ExternalDriveAgentStoreService::findUnsafeNewPathReason("Projekt/2026/a\u{200C}b.pdf"));
        $this->assertStringContainsString('U+2067', (string)ExternalDriveAgentStoreService::findUnsafeNewPathReason("Projekt/a\u{2067}b/c.pdf"));
        $this->assertStringContainsString('joiners', (string)ExternalDriveAgentStoreService::findUnsafeNewPathReason("Projekt/\u{200D}"));
    }

    /**
     * @param array<string, string> $targetFolderPathsBySourceName own-drive sources by name => their target folder
     */
    protected static function buildPlan(string $targetPathInMount, array $targetFolderPathsBySourceName): AgentFileTransferPlan
    {
        $targetMount = new AgentDriveMount();
        $targetMount->storeName = CloudDriveAgentDriveStoreService::STORE_NAME;
        $targetMount->mountName = 'gdrive';
        $targetMount->spaceKey = 'external/8223';
        $targetPath = new AgentDrivePath();
        $targetPath->agentDriveMount = $targetMount;
        $targetPath->pathInMount = $targetPathInMount;
        $sourceMount = new AgentDriveMount();
        $sourceMount->storeName = CloudDriveAgentDriveStoreService::STORE_NAME;
        $sourceMount->mountName = 'library';
        $sourceMount->spaceKey = '11';
        $agentFileTransferPlan = new AgentFileTransferPlan();
        $agentFileTransferPlan->targetPath = $targetPath;
        $agentFileTransferPlan->isGatedTarget = true;
        foreach ($targetFolderPathsBySourceName as $sourceName => $targetFolderPath) {
            $sourcePath = new AgentDrivePath();
            $sourcePath->agentDriveMount = $sourceMount;
            $sourcePath->pathInMount = (string)$sourceName;
            $sourcePath->argument = 'drivespaces/library/' . $sourceName;
            $agentFileTransferPart = new AgentFileTransferPart();
            $agentFileTransferPart->sourcePath = $sourcePath;
            $agentFileTransferPart->targetFolderPath = $targetFolderPath;
            $agentFileTransferPlan->parts->add($agentFileTransferPart);
        }
        return $agentFileTransferPlan;
    }

    /** Our drive as the source: every file is released, its name is its path */
    protected static function buildOwnDriveStore(): CloudDriveAgentDriveStoreService
    {
        return new class extends CloudDriveAgentDriveStoreService {
            public function requireSourceBlobForTransfer(AgentToolCallProvenance $callProvenance, AgentDrivePath $sourcePath): DriveTransferSource
            {
                $driveBlob = new DriveBlob();
                $driveBlob->id = 1;
                $driveBlob->state = DriveBlob::STATE_RELEASED;
                return DriveTransferSource::of(basename($sourcePath->pathInMount), $driveBlob, 31, 41);
            }
        };
    }

    /** The external store with the provider, the gate and the snapshot store replaced: it records what it would send */
    protected static function buildRecordingService(string $existingTargetFolderPath, string $missingFolderPath): ExternalDriveAgentStoreService
    {
        $service = new class extends ExternalDriveAgentStoreService {
            public ?AgentConnectionOperation $sentOperation = null;

            /** @var string[] */
            public array $snapshotNames = [];

            public string $existingTargetFolderPath = '';

            public string $missingFolderPath = '';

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
                $folderItem->providerItemId = 'folder-target';
                $folderItem->path = $this->existingTargetFolderPath;
                return DriveExternalTargetFolder::of($folderItem, $this->missingFolderPath);
            }

            protected function buildOwnCopyPart(string $name, DriveBlob $sourceBlob, DriveSpace $targetSpace, ?int $sourceDriveNodeId = null, ?int $sourceDriveFileVersionId = null): DriveExternalCopyPart
            {
                $this->snapshotNames[] = $name;
                return DriveExternalCopyPart::ofContentReference($name, 'driveBlob/' . $sourceBlob->id);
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
                            $sendResult->writtenLines[] = $partPath . ' → new-file';
                        }
                        return $sendResult;
                    }
                };
            }
        };
        $service->existingTargetFolderPath = $existingTargetFolderPath;
        $service->missingFolderPath = $missingFolderPath;
        return $service;
    }
}
