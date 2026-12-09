<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\AI;

use DDD\Domain\AI\Entities\AgentSpaces\AgentSpace;
use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Conversations\Agent\Decisions\OwnerConsent\OwnerConsentRequest;
use DDD\Domain\AI\Entities\Conversations\StepConfirmations\AgentStepConfirmation;
use DDD\Domain\AI\Entities\Drives\AgentDriveMount;
use DDD\Domain\AI\Entities\MCPPackages\MCPToolRequiresOwnerConfirmation;
use DDD\Domain\AI\Exceptions\Conversations\OwnerConsentMissingException;
use DDD\Domain\AI\Services\Conversations\Agent\OwnerConsentsService;
use DDD\Domain\AI\Services\Drives\AgentDriveStoresService;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveStoreService;
use DDD\Domain\CloudDrive\Services\DriveSpacesService;
use DDD\Infrastructure\Exceptions\ForbiddenException;
use DDD\Presentation\Mcp\Client\CloudDrive\CloudDriveManagementMCPPackage;
use DDD\Presentation\Mcp\Client\CloudDrive\Dtos\DriveFilesRestoreRequestDto;
use DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support\ClickedStepOwnerConsentsService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support\NodeChangesRecordingManagementMCPPackage;
use DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support\RecordingOwnerConsentsService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support\SharedSpaceMountingAgentDriveStoreService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support\TemporaryApplicationConfigDirectory;
use DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support\TrashedNodesDriveNodesService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * `restoreDriveFiles` brings a trashed file back where the space's audience sees it again: it is gated like trash,
 * organize and new folders (`requireWriteAllowed()` on the effective write mode). A consent mount waits for the owner,
 * the setting `AI.drives.outwardWritesNeedConsent` false lets it run, a read-only mount refuses, and the owner's click
 * on the stored step runs it.
 */
class RestoreDriveFilesConsentTest extends TestCase
{
    public const int TRASHED_NODE_ID = 812;
    public const int SHARED_SPACE_ID = 77;

    protected ?TemporaryApplicationConfigDirectory $temporaryApplicationConfigDirectory = null;

    protected TrashedNodesDriveNodesService $trashedNodesDriveNodesService;

    protected function setUp(): void
    {
        parent::setUp();
        $trashedDriveNode = new DriveNode();
        $trashedDriveNode->id = self::TRASHED_NODE_ID;
        $trashedDriveNode->driveSpaceId = self::SHARED_SPACE_ID;
        $trashedDriveNode->name = 'Offer.pdf';
        $this->trashedNodesDriveNodesService = new TrashedNodesDriveNodesService($trashedDriveNode);
    }

    protected function tearDown(): void
    {
        $this->temporaryApplicationConfigDirectory?->remove();
        $this->temporaryApplicationConfigDirectory = null;
        parent::tearDown();
    }

    public function testTheToolIsMarkedAsAskingTheOwner(): void
    {
        self::assertNotSame([], (new ReflectionMethod(CloudDriveManagementMCPPackage::class, 'restoreDriveFiles'))->getAttributes(MCPToolRequiresOwnerConfirmation::class));
    }

    public function testARestoreIntoAConsentMountWaitsForTheOwner(): void
    {
        $recordingOwnerConsentsService = new RecordingOwnerConsentsService();
        $recordingOwnerConsentsService->isOwnerConsentGiven = false;

        try {
            $this->restore($this->buildAgentDriveStoresService(AgentDriveMount::MODE_READ_WRITE), $recordingOwnerConsentsService, $this->buildProvenance());
            self::fail('the restore ran without the owner');
        } catch (OwnerConsentMissingException) {
        }

        self::assertSame([], $this->trashedNodesDriveNodesService->restoredNodeIds, 'nothing restored');
        self::assertCount(1, $recordingOwnerConsentsService->ownerConsentRequests);
        $ownerConsentRequest = $recordingOwnerConsentsService->ownerConsentRequests[0];
        self::assertSame('restoreDriveFiles', $ownerConsentRequest->toolName);
        self::assertSame('Offer.pdf (drive/812) in Record 77', $ownerConsentRequest->targetLine);
        self::assertSame('people of that space (partner users of the record) see the change', $ownerConsentRequest->consequenceLine);
        self::assertNotNull($ownerConsentRequest->consequenceText, 'the consequence line as a text key');
    }

    public function testAnExplicitWriteWithConsentMountAsksAndRestoresOnTheOwnersYes(): void
    {
        $recordingOwnerConsentsService = new RecordingOwnerConsentsService();

        $restoreAnswer = $this->restore($this->buildAgentDriveStoresService(AgentDriveMount::MODE_WRITE_WITH_CONSENT, DriveSpace::AUDIENCE_INTERNAL), $recordingOwnerConsentsService, $this->buildProvenance());

        self::assertCount(1, $recordingOwnerConsentsService->ownerConsentRequests);
        self::assertSame(1, $recordingOwnerConsentsService->usedConsents, 'the consent is used once');
        self::assertSame([self::TRASHED_NODE_ID], $this->trashedNodesDriveNodesService->restoredNodeIds);
        self::assertStringContainsString('restored drivespaces/record-77/Offers/Offer.pdf', $restoreAnswer);
    }

    public function testWithTheSettingFalseARestoreIntoASharedSpaceRunsWithoutACard(): void
    {
        $this->temporaryApplicationConfigDirectory = TemporaryApplicationConfigDirectory::create(['AI/drives' => ['outwardWritesNeedConsent' => false]]);
        $recordingOwnerConsentsService = new RecordingOwnerConsentsService();
        $recordingOwnerConsentsService->isOwnerConsentGiven = false;

        $restoreAnswer = $this->restore($this->buildAgentDriveStoresService(AgentDriveMount::MODE_READ_WRITE), $recordingOwnerConsentsService, $this->buildProvenance());

        self::assertSame([], $recordingOwnerConsentsService->ownerConsentRequests, 'no card');
        self::assertSame([self::TRASHED_NODE_ID], $this->trashedNodesDriveNodesService->restoredNodeIds);
        self::assertStringContainsString('restored drivespaces/record-77/Offers/Offer.pdf', $restoreAnswer);
    }

    public function testARestoreReportsItsOutcomeAndKeepsItsAnswer(): void
    {
        $this->temporaryApplicationConfigDirectory = TemporaryApplicationConfigDirectory::create(['AI/drives' => ['outwardWritesNeedConsent' => false]]);
        $callProvenance = $this->buildProvenance();

        $restoreAnswer = $this->restore($this->buildAgentDriveStoresService(AgentDriveMount::MODE_READ_WRITE), new RecordingOwnerConsentsService(), $callProvenance);

        self::assertSame('- restored drivespaces/record-77/Offers/Offer.pdf', $restoreAnswer, 'the model\'s answer is unchanged');
        $toolCallOutcome = $callProvenance->reportedOutcome;
        self::assertSame('files.restored', $toolCallOutcome?->actionKey);
        self::assertSame('drivespaces/record-77/Offers/Offer.pdf', $toolCallOutcome?->target?->label);
        self::assertSame('drive/' . self::TRASHED_NODE_ID, $toolCallOutcome?->target?->reference);
        self::assertSame(1, $toolCallOutcome?->findCountOfUnit('files'));
        self::assertSame(1, $toolCallOutcome?->fileReferences?->count());
    }

    public function testAReadOnlyMountRefuses(): void
    {
        $recordingOwnerConsentsService = new RecordingOwnerConsentsService();

        try {
            $this->restore($this->buildAgentDriveStoresService(AgentDriveMount::MODE_READ_ONLY), $recordingOwnerConsentsService, $this->buildProvenance());
            self::fail('a read-only mount was restored into');
        } catch (ForbiddenException $forbiddenException) {
            self::assertStringContainsString('read-only', $forbiddenException->getMessage());
        }

        self::assertSame([], $this->trashedNodesDriveNodesService->restoredNodeIds);
        self::assertSame([], $recordingOwnerConsentsService->ownerConsentRequests, 'refused before any question');
    }

    public function testTheOwnersClickOnTheStoredStepRunsTheRestore(): void
    {
        // the held try: the step the owner is shown
        $recordingOwnerConsentsService = new RecordingOwnerConsentsService();
        $recordingOwnerConsentsService->isOwnerConsentGiven = false;
        try {
            $this->restore($this->buildAgentDriveStoresService(AgentDriveMount::MODE_READ_WRITE), $recordingOwnerConsentsService, $this->buildProvenance());
        } catch (OwnerConsentMissingException) {
        }
        $shownStep = AgentStepConfirmation::newInstance();
        $shownStep->id = 52;
        $shownStep->linesHash = AgentStepConfirmation::computeLinesHash($recordingOwnerConsentsService->ownerConsentRequests[0]);

        // the click: ddd-agents runs the stored step with a call of its own (buildStoredStepProvenance())
        $clickProvenance = AgentToolCallProvenance::forDirectCallWithoutAgent(AgentSpace::newInstance());
        $clickProvenance->stepConfirmationId = 52;
        $restoreAnswer = $this->restore($this->buildAgentDriveStoresService(AgentDriveMount::MODE_READ_WRITE), new ClickedStepOwnerConsentsService($shownStep), $clickProvenance);

        self::assertNull($clickProvenance->changedStepConsentRequest, 'the step reads as the owner saw it');
        self::assertSame([self::TRASHED_NODE_ID], $this->trashedNodesDriveNodesService->restoredNodeIds);
        self::assertStringContainsString('restored drivespaces/record-77/Offers/Offer.pdf', $restoreAnswer);
    }

    public function testAClickOnAStepThatReadsDifferentlyNowDoesNotRun(): void
    {
        $shownStep = AgentStepConfirmation::newInstance();
        $shownStep->id = 52;
        $shownStep->linesHash = hash('sha256', 'another step');
        $clickProvenance = AgentToolCallProvenance::forDirectCallWithoutAgent(AgentSpace::newInstance());
        $clickProvenance->stepConfirmationId = 52;

        try {
            $this->restore($this->buildAgentDriveStoresService(AgentDriveMount::MODE_READ_WRITE), new ClickedStepOwnerConsentsService($shownStep), $clickProvenance);
            self::fail('a changed step ran');
        } catch (OwnerConsentMissingException) {
        }

        self::assertNotNull($clickProvenance->changedStepConsentRequest);
        self::assertSame([], $this->trashedNodesDriveNodesService->restoredNodeIds);
    }

    public function testAClickOnABulkRestoreStillCoversOnlyTheTargetTheOwnerSawWithBundleKeys(): void
    {
        $furtherTrashedDriveNode = new DriveNode();
        $furtherTrashedDriveNode->id = 813;
        $furtherTrashedDriveNode->driveSpaceId = self::SHARED_SPACE_ID;
        $furtherTrashedDriveNode->name = 'Invoice.pdf';
        $this->trashedNodesDriveNodesService->furtherTrashedDriveNodes = [$furtherTrashedDriveNode];
        $references = ['drive/' . self::TRASHED_NODE_ID, 'drive/813'];

        // the held try stops at the first target: its step carries the space's bundle key
        $recordingOwnerConsentsService = new RecordingOwnerConsentsService();
        $recordingOwnerConsentsService->isOwnerConsentGiven = false;
        try {
            $this->restore($this->buildAgentDriveStoresService(AgentDriveMount::MODE_READ_WRITE), $recordingOwnerConsentsService, $this->buildProvenance(), $references);
            self::fail('the restore ran without the owner');
        } catch (OwnerConsentMissingException) {
        }
        self::assertCount(1, $recordingOwnerConsentsService->ownerConsentRequests);
        self::assertSame(OwnerConsentRequest::buildDriveWriteBundleKey(CloudDriveAgentDriveStoreService::STORE_NAME, (string)self::SHARED_SPACE_ID), $recordingOwnerConsentsService->ownerConsentRequests[0]->bundleKey);
        $shownStep = AgentStepConfirmation::newInstance();
        $shownStep->id = 53;
        $shownStep->linesHash = AgentStepConfirmation::computeLinesHash($recordingOwnerConsentsService->ownerConsentRequests[0]);

        // the click runs the stored call: the first target as shown, the second reads differently and fails closed
        $clickProvenance = AgentToolCallProvenance::forDirectCallWithoutAgent(AgentSpace::newInstance());
        $clickProvenance->stepConfirmationId = 53;
        try {
            $this->restore($this->buildAgentDriveStoresService(AgentDriveMount::MODE_READ_WRITE), new ClickedStepOwnerConsentsService($shownStep), $clickProvenance, $references);
            self::fail('the click covered a target the owner did not see');
        } catch (OwnerConsentMissingException) {
        }

        self::assertSame('Invoice.pdf (drive/813) in Record 77', $clickProvenance->changedStepConsentRequest?->targetLine);
        self::assertSame([self::TRASHED_NODE_ID], $this->trashedNodesDriveNodesService->restoredNodeIds, 'only the target the owner saw');
    }

    /** @param string[]|null $references */
    protected function restore(AgentDriveStoresService $agentDriveStoresService, OwnerConsentsService $ownerConsentsService, AgentToolCallProvenance $callProvenance, ?array $references = null): string
    {
        $restoreRequestDto = new DriveFilesRestoreRequestDto();
        $restoreRequestDto->references = $references ?? ['drive/' . self::TRASHED_NODE_ID];
        /** @var NodeChangesRecordingManagementMCPPackage $managementPackage */
        $managementPackage = (new ReflectionClass(NodeChangesRecordingManagementMCPPackage::class))->newInstanceWithoutConstructor();
        return $managementPackage->restoreDriveFiles(
            $restoreRequestDto,
            $agentDriveStoresService,
            $this->trashedNodesDriveNodesService,
            new DriveSpacesService(),
            $callProvenance,
            $ownerConsentsService
        )->toLlmMarkdown();
    }

    protected function buildAgentDriveStoresService(string $grantedMode, string $audience = DriveSpace::AUDIENCE_SHARED): AgentDriveStoresService
    {
        $driveSpace = DriveSpace::newInstance();
        $driveSpace->id = self::SHARED_SPACE_ID;
        $driveSpace->spaceKey = 'record:' . self::SHARED_SPACE_ID;
        $driveSpace->title = 'Record ' . self::SHARED_SPACE_ID;
        $driveSpace->audience = $audience;
        $sharedSpaceMountingAgentDriveStoreService = new SharedSpaceMountingAgentDriveStoreService();
        $sharedSpaceMountingAgentDriveStoreService->namedDriveSpace = $driveSpace;
        $sharedSpaceMountingAgentDriveStoreService->grantedMode = $grantedMode;
        $agentDriveStoresService = new AgentDriveStoresService();
        $agentDriveStoresService->setAgentDriveStores([$sharedSpaceMountingAgentDriveStoreService]);
        return $agentDriveStoresService;
    }

    protected function buildProvenance(): AgentToolCallProvenance
    {
        return AgentToolCallProvenance::forEvalHarness(AgentSpace::newInstance());
    }
}
