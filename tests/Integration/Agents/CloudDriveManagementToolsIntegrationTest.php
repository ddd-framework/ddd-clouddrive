<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Integration\Agents;

use DDD\Domain\AI\Services\Conversations\Agent\OwnerConsentsService;
use DDD\Domain\AI\Entities\Evals\AgentEvalScope;
use DDD\Domain\AI\Entities\Evals\AgentEvalScratchFile;
use DDD\Domain\AI\Entities\Evals\AgentEvalScratchFiles;
use DDD\Domain\AI\Interfaces\AIConversationProgressReporterInterface;
use DDD\Domain\AI\Services\Conversations\AIConversationMessagesService;
use DDD\Domain\AI\Services\Conversations\Agent\AgentToolCallScopeService;
use DDD\Domain\AI\Services\Drives\AgentDriveStoresService;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\AI\AgentDriveServiceCallsService;
use DDD\Domain\CloudDrive\Services\AI\DriveSpaceMountResolverService;
use DDD\Domain\CloudDrive\Services\AI\Eval\CloudDriveEvalWorkspaceParticipantService;
use DDD\Domain\Common\Entities\Accounts\Account;
use DDD\Domain\CloudDrive\Services\DriveNodesService;
use DDD\Domain\CloudDrive\Services\DriveSpacesService;
use DDD\Domain\CloudDrive\Services\DriveVersionsService;
use DDD\Domain\CloudDrive\Services\DriveWorkingCopiesService;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\ForbiddenException;
use DDD\Infrastructure\Services\DDDService;
use DDD\Presentation\Mcp\Client\CloudDrive\CloudDriveManagementMCPPackage;
use DDD\Presentation\Mcp\Client\CloudDrive\Dtos\DriveChangesCommitRequestDto;
use DDD\Presentation\Mcp\Client\CloudDrive\Dtos\DriveFileEventsListRequestDto;
use DDD\Presentation\Mcp\Client\CloudDrive\Dtos\DriveFileGetRequestDto;
use DDD\Presentation\Mcp\Client\CloudDrive\Dtos\DriveFilesOrganizeRequestDto;
use DDD\Presentation\Mcp\Client\CloudDrive\Dtos\DriveFilesRestoreRequestDto;
use DDD\Presentation\Mcp\Client\CloudDrive\Dtos\DriveFilesTrashRequestDto;
use DDD\Presentation\Mcp\Client\CloudDrive\Dtos\DriveFileVersionRescanRequestDto;
use DDD\Presentation\Mcp\Client\CloudDrive\Dtos\DriveFolderCreateRequestDto;
use DDD\Presentation\Mcp\Client\CloudDrive\Dtos\DriveFolderShowRequestDto;
use DDD\Presentation\Mcp\Client\CloudDrive\Dtos\DriveLocationShowRequestDto;
use DDD\Presentation\Mcp\Client\CloudDrive\Dtos\DriveSpaceGetRequestDto;
use DDD\Presentation\Mcp\Client\CloudDrive\Dtos\DriveSpaceSettingsSetRequestDto;
use DDD\Presentation\Mcp\Client\CloudDrive\Dtos\DriveStatusRequestDto;
use DDD\Tests\CloudDrive\Integration\Agents\Support\AgentDriveServerTestCase;
use DDD\Tests\CloudDrive\Integration\Agents\Support\TestConversationMessagesService;
use DDD\Tests\CloudDrive\Integration\Agents\Support\TestMountResolverService;
use DDD\Tests\CloudDrive\Integration\Agents\Support\TestOwnerConsentsService;

/**
 * The 13 tools of `cloudDrive.management`, each called once with its DTO against the drive service: a writable team
 * space mounted beside the own drive and the library (read-only); the owner's yes and the chat's widgets are test
 * doubles, every drive call is the real route.
 */
class CloudDriveManagementToolsIntegrationTest extends AgentDriveServerTestCase
{
    protected CloudDriveManagementMCPPackage $package;

    protected AgentDriveStoresService $agentDriveStoresService;

    protected TestOwnerConsentsService $ownerConsentsService;

    protected TestConversationMessagesService $conversationMessagesService;

    protected DriveSpace $teamSpace;

    protected function setUp(): void
    {
        parent::setUp();
        $testMountResolverService = new TestMountResolverService();
        $this->useService(DriveSpaceMountResolverService::class, $testMountResolverService);
        $this->teamSpace = $this->createTeamSpace(['Reports/plan.md' => 'v1', 'Reports/old.txt' => 'old']);
        $testMountResolverService->teamSpace = $this->teamSpace;
        $this->createLibrary(['Brand/Logo.svg' => '<svg xmlns="http://www.w3.org/2000/svg"/>']);
        $this->agentDriveStoresService = new AgentDriveStoresService();
        $this->agentDriveStoresService->setAgentDriveStores([static::getStore()]);
        $this->ownerConsentsService = (new \ReflectionClass(TestOwnerConsentsService::class))->newInstanceWithoutConstructor();
        $this->conversationMessagesService = (new \ReflectionClass(TestConversationMessagesService::class))->newInstanceWithoutConstructor();
        $this->package = new CloudDriveManagementMCPPackage();
    }

    public function testTheReadToolsAnswerFromTheService(): void
    {
        $this->asAgent(function (): void {
            $statusDto = $this->package->driveStatus(new DriveStatusRequestDto(), $this->agentDriveStoresService, $this->getService(DriveWorkingCopiesService::class), $this->buildProvenance());
            self::assertStringContainsString('drivespaces/team', $statusDto->toLlmMarkdown());

            $fileRequestDto = new DriveFileGetRequestDto();
            $fileRequestDto->path = 'drivespaces/team/Reports/plan.md';
            $fileDto = $this->package->getDriveFile($fileRequestDto, $this->agentDriveStoresService, $this->getService(DriveVersionsService::class), static::getStore(), $this->buildProvenance());
            self::assertStringContainsString('plan.md', $fileDto->toLlmMarkdown());
            self::assertMatchesRegularExpression('/v1 · .* · current/', $fileDto->toLlmMarkdown());

            $spaceRequestDto = new DriveSpaceGetRequestDto();
            $spaceRequestDto->space = 'team';
            $spaceDto = $this->package->getDriveSpace($spaceRequestDto, $this->agentDriveStoresService, $this->getService(DriveSpacesService::class), $this->getService(DriveNodesService::class), $this->buildProvenance());
            self::assertStringContainsString('folder drivespaces/team/Reports/', $spaceDto->toLlmMarkdown());
            self::assertStringContainsString('2 files', $spaceDto->toLlmMarkdown());

            $eventsRequestDto = new DriveFileEventsListRequestDto();
            $eventsRequestDto->path = 'drivespaces/team/Reports/plan.md';
            $eventsDto = $this->package->listDriveFileEvents($eventsRequestDto, $this->agentDriveStoresService, $this->getService(AgentDriveServiceCallsService::class), static::getStore(), $this->buildProvenance());
            self::assertStringNotContainsString('no events', $eventsDto->toLlmMarkdown());

            $locationRequestDto = new DriveLocationShowRequestDto();
            $locationRequestDto->path = 'drivespaces/team/Reports';
            $this->package->showDriveLocation($locationRequestDto, $this->agentDriveStoresService, $this->getService(DriveNodesService::class), $this->conversationMessagesService, static::getStore(), $this->buildProvenance());
            $folderRequestDto = new DriveFolderShowRequestDto();
            $folderRequestDto->path = 'drivespaces/team/Reports';
            $this->package->showDriveFolder($folderRequestDto, $this->agentDriveStoresService, $this->getService(DriveNodesService::class), $this->conversationMessagesService, static::getStore(), $this->buildProvenance());
            self::assertCount(2, $this->conversationMessagesService->appendedWidgets);
            self::assertSame('Reports', $this->conversationMessagesService->appendedWidgets[1]->path);
            self::assertSame((int)$this->teamSpace->id, $this->conversationMessagesService->appendedWidgets[0]->driveSpaceId);
        });
    }

    public function testTheWriteToolsChangeTheTeamSpaceAndTheLibraryStaysReadOnly(): void
    {
        $this->asAgent(function (): void {
            $folderRequestDto = new DriveFolderCreateRequestDto();
            $folderRequestDto->parentPath = 'drivespaces/team/Reports';
            $folderRequestDto->name = 'Archive';
            self::assertStringContainsString('Archive', $this->package->createDriveFolder($folderRequestDto, $this->agentDriveStoresService, $this->getService(DriveNodesService::class), $this->getService(DriveSpacesService::class), $this->ownerConsentsService, static::getStore(), $this->buildProvenance())->toLlmMarkdown());
            try {
                $this->package->createDriveFolder($folderRequestDto, $this->agentDriveStoresService, $this->getService(DriveNodesService::class), $this->getService(DriveSpacesService::class), $this->ownerConsentsService, static::getStore(), $this->buildProvenance());
                self::fail('A taken name is refused.');
            } catch (BadRequestException $refusal) {
                self::assertStringContainsString('exists already', $refusal->getMessage());
            }

            $organizeRequestDto = new DriveFilesOrganizeRequestDto();
            $organizeRequestDto->path = 'drivespaces/team/Reports/plan.md';
            $organizeRequestDto->moveTo = 'drivespaces/team/Reports/Archive';
            $organizeRequestDto->rename = 'plan-2026.md';
            $organizeRequestDto->tags = ['plan', '2026'];
            $organizeDto = $this->package->organizeDriveFiles($organizeRequestDto, $this->agentDriveStoresService, $this->getService(DriveNodesService::class), $this->ownerConsentsService, static::getStore(), $this->buildProvenance());
            self::assertStringContainsString('Reports/Archive/plan-2026.md', $organizeDto->toLlmMarkdown());

            $trashRequestDto = new DriveFilesTrashRequestDto();
            $trashRequestDto->paths = ['drivespaces/team/Reports/old.txt'];
            $trashDto = $this->package->trashDriveFiles($trashRequestDto, $this->agentDriveStoresService, $this->getService(DriveNodesService::class), $this->ownerConsentsService, static::getStore(), $this->buildProvenance());
            self::assertSame(1, preg_match('#restore with (drive/\d+)#', $trashDto->toLlmMarkdown(), $referenceMatch));
            $restoreRequestDto = new DriveFilesRestoreRequestDto();
            $restoreRequestDto->references = [$referenceMatch[1]];
            $restoreDto = $this->package->restoreDriveFiles($restoreRequestDto, $this->agentDriveStoresService, $this->getService(DriveNodesService::class), $this->getService(DriveSpacesService::class), $this->buildProvenance(), $this->ownerConsentsService);
            self::assertStringContainsString('restored drivespaces/team/Reports/old.txt', $restoreDto->toLlmMarkdown());

            $settingsRequestDto = new DriveSpaceSettingsSetRequestDto();
            $settingsRequestDto->space = 'team';
            $settingsRequestDto->maxFileSizeMegabytes = 50;
            $settingsDto = $this->package->setDriveSpaceSettings($settingsRequestDto, $this->agentDriveStoresService, $this->getService(DriveSpacesService::class), $this->ownerConsentsService, $this->buildProvenance());
            self::assertStringContainsString('largest file 50 MB', $settingsDto->toLlmMarkdown());
            self::assertCount(1, $this->ownerConsentsService->askedRequests, 'the settings ask the owner');

            $libraryTrashDto = new DriveFilesTrashRequestDto();
            $libraryTrashDto->paths = [$this->findLibraryMountPrefix() . 'Brand/Logo.svg'];
            $this->expectException(ForbiddenException::class);
            $this->package->trashDriveFiles($libraryTrashDto, $this->agentDriveStoresService, $this->getService(DriveNodesService::class), $this->ownerConsentsService, static::getStore(), $this->buildProvenance());
        });
    }

    public function testTheOwnDriveToolsAndTheRescanAnswerWithoutAWorkingCopyOrAFailedScan(): void
    {
        $this->asAgent(function (): void {
            $commitRequestDto = new DriveChangesCommitRequestDto();
            $commitRequestDto->message = 'nothing to commit';
            try {
                $this->package->commitDriveChanges($commitRequestDto, $this->agentDriveStoresService, $this->getService(DriveWorkingCopiesService::class), $this->buildProvenance());
                self::fail('Without a working copy of the own drive nothing is committed.');
            } catch (BadRequestException $refusal) {
                self::assertStringContainsString('no own drive to commit', $refusal->getMessage());
            }
            $fileRequestDto = new DriveFileGetRequestDto();
            $fileRequestDto->path = 'drivespaces/team/Reports/plan.md';
            $fileDto = $this->package->getDriveFile($fileRequestDto, $this->agentDriveStoresService, $this->getService(DriveVersionsService::class), static::getStore(), $this->buildProvenance());
            self::assertMatchesRegularExpression('/v1 · .* · current/', $fileDto->toLlmMarkdown());
            $rescanRequestDto = new DriveFileVersionRescanRequestDto();
            $rescanRequestDto->path = 'drivespaces/team/Reports/plan.md';
            $rescanRequestDto->versionNumber = 1;
            $rescanDto = $this->callRescan($rescanRequestDto);
            self::assertStringContainsString('v1 is current; only a failed scan runs again', $rescanDto->toLlmMarkdown());
        });
    }

    /**
     * The field case: a version NUMBER passed as `versionId` named the version with that database id of some other
     * file. The rescan finds a version only among the versions of the named file: an id of another file is refused
     * without a word about it, that file's failed scan stays untouched; the number runs the scan of this file only.
     */
    public function testTheRescanActsOnlyOnAVersionOfTheNamedFile(): void
    {
        $this->writeFiles($this->teamSpace, ['Reports/plan.md' => 'v2', 'Inbox/other.pdf' => '%PDF-1.4 other']);
        $teamMount = $this->findMountOfSpace($this->findMounts(), $this->teamSpace);
        $planNodeId = (int)$this->asAgent(fn() => static::getStore()->findNodeOfPath($this->teamSpace, static::buildPath($teamMount, 'Reports/plan.md'))?->id);
        $otherNodeId = (int)$this->asAgent(fn() => static::getStore()->findNodeOfPath($this->teamSpace, static::buildPath($teamMount, 'Inbox/other.pdf'))?->id);
        $this->driveTestServer->failScanOfNewestVersion($otherNodeId);
        $this->driveTestServer->failScanOfNewestVersion($planNodeId);
        $otherVersionId = (int)explode('@', $this->driveTestServer->findNewestVersionState($otherNodeId))[1];
        $otherStateBefore = $this->driveTestServer->findNewestVersionState($otherNodeId);

        $refusal = $this->asAgent(function () use ($otherVersionId): ?BadRequestException {
            $rescanRequestDto = new DriveFileVersionRescanRequestDto();
            $rescanRequestDto->path = 'drivespaces/team/Reports/plan.md';
            $rescanRequestDto->versionId = $otherVersionId;
            try {
                $this->callRescan($rescanRequestDto);
            } catch (BadRequestException $badRequestException) {
                return $badRequestException;
            }
            return null;
        });
        self::assertNotNull($refusal, 'a version id of another file is refused');
        self::assertStringContainsString('is no version of "plan.md"', $refusal->getMessage());
        self::assertStringNotContainsString('other.pdf', $refusal->getMessage());
        self::assertSame($otherStateBefore, $this->driveTestServer->findNewestVersionState($otherNodeId), 'the other file\'s version is untouched');

        $fileDto = $this->asAgent(function (): object {
            $fileRequestDto = new DriveFileGetRequestDto();
            $fileRequestDto->path = 'drivespaces/team/Reports/plan.md';
            return $this->package->getDriveFile($fileRequestDto, $this->agentDriveStoresService, $this->getService(DriveVersionsService::class), static::getStore(), $this->buildProvenance());
        });
        self::assertMatchesRegularExpression('/v2 · .* · scan failed: rescanDriveFileVersion runs it again/', $fileDto->toLlmMarkdown());

        $rescanDto = $this->asAgent(function (): object {
            $rescanRequestDto = new DriveFileVersionRescanRequestDto();
            $rescanRequestDto->path = 'drivespaces/team/Reports/plan.md';
            $rescanRequestDto->versionNumber = 2;
            return $this->callRescan($rescanRequestDto);
        });
        self::assertMatchesRegularExpression('/"plan\.md" \(drive\/' . $planNodeId . '\) v2/', $rescanDto->toLlmMarkdown());
        self::assertStringStartsWith('RELEASED@', $this->driveTestServer->findNewestVersionState($planNodeId));
        self::assertSame($otherStateBefore, $this->driveTestServer->findNewestVersionState($otherNodeId), 'only the named file was scanned');
    }

    protected function callRescan(DriveFileVersionRescanRequestDto $rescanRequestDto): object
    {
        // as the tool executor runs it: the call's provenance is the running tool call; the call's stores are the test's
        $this->useService(AgentDriveStoresService::class, $this->agentDriveStoresService);
        /** @var AgentToolCallScopeService $agentToolCallScopeService */
        $agentToolCallScopeService = $this->getService(AgentToolCallScopeService::class);
        $outerToolCallProvenance = $agentToolCallScopeService->enterToolCall($this->buildProvenance());
        try {
            return $this->package->rescanDriveFileVersion($rescanRequestDto, $this->getService(AgentDriveServiceCallsService::class));
        } finally {
            $agentToolCallScopeService->leaveToolCall($outerToolCallProvenance);
        }
    }

    public function testAFileWaitingForItsScanIsRenamedAndMovedAndTheScanStillDecidesIt(): void
    {
        $this->writeFiles($this->teamSpace, ['Inbox/scan.pdf' => '%PDF-1.4 waiting']);
        $teamMount = $this->findMountOfSpace($this->findMounts(), $this->teamSpace);
        $driveNodeId = (int)$this->asAgent(fn() => static::getStore()->findNodeOfPath($this->teamSpace, static::buildPath($teamMount, 'Inbox/scan.pdf'))?->id);
        self::assertGreaterThan(0, $driveNodeId);
        $this->driveTestServer->putNewestVersionBackIntoScan($driveNodeId);
        $versionStateBefore = $this->driveTestServer->findNewestVersionState($driveNodeId);
        self::assertStringStartsWith('PENDING@', $versionStateBefore);

        $organizeDto = $this->asAgent(function (): object {
            $organizeRequestDto = new DriveFilesOrganizeRequestDto();
            $organizeRequestDto->path = 'drivespaces/team/Inbox/scan.pdf';
            $organizeRequestDto->moveTo = 'drivespaces/team/Reports';
            $organizeRequestDto->rename = 'scan-2026.pdf';
            return $this->package->organizeDriveFiles($organizeRequestDto, $this->agentDriveStoresService, $this->getService(DriveNodesService::class), $this->ownerConsentsService, static::getStore(), $this->buildProvenance());
        });

        // only the node moved: the version and its blob are the same and still wait for the scan
        self::assertStringContainsString('drivespaces/team/Reports/scan-2026.pdf', $organizeDto->toLlmMarkdown());
        self::assertStringContainsString('pending scan', $organizeDto->toLlmMarkdown());
        self::assertSame($versionStateBefore, $this->driveTestServer->findNewestVersionState($driveNodeId));
        // the scan's release applies to the file under its new name and place; the scan releases it outside this process,
        // and the agent reads it at its next step: the step start empties the client's read memo, as ddd-agents does
        $this->driveTestServer->releaseNewestVersion($driveNodeId);
        static::getDriveServiceClient()->forgetReadMemo();
        $fileDto = $this->asAgent(function (): object {
            $fileRequestDto = new DriveFileGetRequestDto();
            $fileRequestDto->path = 'drivespaces/team/Reports/scan-2026.pdf';
            return $this->package->getDriveFile($fileRequestDto, $this->agentDriveStoresService, $this->getService(DriveVersionsService::class), static::getStore(), $this->buildProvenance());
        });
        self::assertMatchesRegularExpression('/v1 · .* · current/', $fileDto->toLlmMarkdown());
        self::assertStringNotContainsString('pending scan', $fileDto->toLlmMarkdown());
    }

    public function testInAnEvalRunTrashReachesTheScratchDriveOnly(): void
    {
        $workspaceKey = 'eval-' . bin2hex(random_bytes(5));
        $scratchFiles = new AgentEvalScratchFiles();
        $scratchFile = new AgentEvalScratchFile();
        $scratchFile->path = 'notes/draft.md';
        $scratchFile->content = '# Draft';
        $scratchFiles->add($scratchFile);
        $progressReporter = new class () implements AIConversationProgressReporterInterface {
            public function reportProgress(string $progressLine): void
            {
            }
        };
        /** @var Account $ownerAccount */
        $ownerAccount = (new \ReflectionClass(Account::class))->newInstanceWithoutConstructor();
        $ownerAccount->id = $this->accountId;
        $participant = new CloudDriveEvalWorkspaceParticipantService();
        $participant->prepareWorkspaceOfCase(AgentEvalScope::forAgentSpace(null, $ownerAccount), $workspaceKey, $scratchFiles, $progressReporter);
        $evalProvenance = $this->buildProvenance();
        $evalProvenance->isDirectCallWithoutAgent = false;
        $evalProvenance->workspaceKey = $workspaceKey;
        try {
            $this->asAgent(function () use ($evalProvenance): void {
                $teamTrashDto = new DriveFilesTrashRequestDto();
                $teamTrashDto->paths = ['notes/draft.md', 'drivespaces/team/Reports/old.txt'];
                try {
                    $this->package->trashDriveFiles($teamTrashDto, $this->agentDriveStoresService, $this->getService(DriveNodesService::class), $this->ownerConsentsService, static::getStore(), $evalProvenance);
                    self::fail('An evaluation trashed a file of another drive.');
                } catch (ForbiddenException $refusal) {
                    self::assertStringContainsString('not in the scratch drive of this evaluation', $refusal->getMessage());
                }
                self::assertNotNull(static::getStore()->findNodeOfPath($this->teamSpace, static::buildPath($this->findMountOfSpace($this->findMounts(), $this->teamSpace), 'Reports/old.txt')), 'nothing of the call was trashed');

                $scratchTrashDto = new DriveFilesTrashRequestDto();
                $scratchTrashDto->paths = ['notes/draft.md'];
                $trashDto = $this->package->trashDriveFiles($scratchTrashDto, $this->agentDriveStoresService, $this->getService(DriveNodesService::class), $this->ownerConsentsService, static::getStore(), $evalProvenance);
                self::assertStringContainsString('trashed notes/draft.md', $trashDto->toLlmMarkdown());
            });
        } finally {
            $participant->cleanUpWorkspaceOfCase($workspaceKey, $progressReporter);
        }
    }

    protected function findLibraryMountPrefix(): string
    {
        foreach ($this->findMounts()->getElements() as $agentDriveMount) {
            if (!$agentDriveMount->isOwnDrive && $agentDriveMount->mountName !== 'team') {
                return $agentDriveMount->getPathPrefix();
            }
        }
        self::fail('No library mounted.');
    }

    /**
     * @template T of object
     * @param class-string<T> $serviceClass
     * @return T
     */
    protected function getService(string $serviceClass): object
    {
        return DDDService::instance()->getService($serviceClass);
    }
}
