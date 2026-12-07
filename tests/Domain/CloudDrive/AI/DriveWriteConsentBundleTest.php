<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\AI;

use DDD\Domain\AI\Entities\AgentSpaces\AgentSpace;
use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Conversations\Agent\Decisions\OwnerConsent\OwnerConsentRequest;
use DDD\Domain\AI\Entities\Conversations\StepConfirmations\AgentStepConfirmation;
use DDD\Domain\AI\Entities\Drives\AgentDriveMount;
use DDD\Domain\AI\Exceptions\Conversations\OwnerConsentMissingException;
use DDD\Domain\AI\Services\Conversations\Agent\OwnerConsentsService;
use DDD\Domain\AI\Services\Drives\AgentDriveStoresService;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveStoreService;
use DDD\Presentation\Mcp\Client\CloudDrive\CloudDriveManagementMCPPackage;
use DDD\Presentation\Mcp\Client\CloudDrive\Dtos\DriveFolderCreateRequestDto;
use DDD\Presentation\Mcp\Client\CloudDrive\Dtos\DriveSpaceSettingsSetRequestDto;
use DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support\FixedSpaceDriveSpacesService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support\FolderCreatingManagementMCPPackage;
use DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support\FolderTargetAgentDriveStoreService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support\OlderAgentsFolderCreatingManagementMCPPackage;
use DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support\RecordingFoldersDriveNodesService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support\RecordingOwnerConsentsService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support\StepCardsOwnerConsentsService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * The gated writes of one turn into one consent space share one owner card (ddd-agents 0.28.0): the write tools put the
 * mount's bundle key (`AgentDriveMount::buildWriteBundleKey()`) on their consent requests. Every step keeps its own
 * lines; the owner's click runs each stored step, a discard runs none; without the key (older ddd-agents) every step
 * is a card of its own; the settings of a space are never bundled.
 */
class DriveWriteConsentBundleTest extends TestCase
{
    public const int SHARED_SPACE_ID = 77;
    public const array FOLDER_NAMES = ['2025', '2026', '2027'];

    protected RecordingFoldersDriveNodesService $recordingFoldersDriveNodesService;

    protected DriveSpace $sharedDriveSpace;

    protected function setUp(): void
    {
        parent::setUp();
        $this->recordingFoldersDriveNodesService = new RecordingFoldersDriveNodesService();
        $this->sharedDriveSpace = DriveSpace::newInstance();
        $this->sharedDriveSpace->id = self::SHARED_SPACE_ID;
        $this->sharedDriveSpace->spaceKey = 'record:' . self::SHARED_SPACE_ID;
        $this->sharedDriveSpace->title = 'Record ' . self::SHARED_SPACE_ID;
        $this->sharedDriveSpace->audience = DriveSpace::AUDIENCE_SHARED;
        // own limits: no drive service is asked for the defaults of the space's kind
        $this->sharedDriveSpace->quotaBytes = 1024 * 1024 * 1024;
        $this->sharedDriveSpace->maxFileSizeBytes = 100 * 1024 * 1024;
    }

    public function testThreeFoldersOfOneTurnAreOneCardWithThreeSteps(): void
    {
        $stepCardsOwnerConsentsService = new StepCardsOwnerConsentsService();

        $heldAnswers = $this->createFoldersHeldForTheOwner(FolderCreatingManagementMCPPackage::class, $stepCardsOwnerConsentsService);

        self::assertSame([], $this->recordingFoldersDriveNodesService->createdFolderNames, 'nothing created before the click');
        $cards = $stepCardsOwnerConsentsService->findCards();
        self::assertCount(1, $cards, 'one card');
        $stepsOfCard = $stepCardsOwnerConsentsService->findStepsOfCard($cards[0]);
        self::assertCount(3, $stepsOfCard, 'three steps on it');
        self::assertSame(OwnerConsentRequest::buildDriveWriteBundleKey(CloudDriveAgentDriveStoreService::STORE_NAME, (string)self::SHARED_SPACE_ID), $cards[0]->bundleKey);
        self::assertCount(3, array_unique(array_map(static fn (AgentStepConfirmation $step): string => (string)$step->linesHash, $stepsOfCard)), 'every step keeps its own lines hash');
        self::assertStringContainsString('added to step #' . $cards[0]->id, $heldAnswers[1]);
        self::assertStringContainsString('3 steps', $heldAnswers[2]);
    }

    public function testTheOwnersClickRunsEveryStepOfTheCard(): void
    {
        $stepCardsOwnerConsentsService = new StepCardsOwnerConsentsService();
        $this->createFoldersHeldForTheOwner(FolderCreatingManagementMCPPackage::class, $stepCardsOwnerConsentsService);
        $stepsOfCard = $stepCardsOwnerConsentsService->findStepsOfCard($stepCardsOwnerConsentsService->findCards()[0]);

        // the click: ddd-agents runs each stored step with a call of its own (buildStoredStepProvenance())
        foreach ($stepsOfCard as $stepIndex => $storedStep) {
            $clickProvenance = AgentToolCallProvenance::forDirectCallWithoutAgent(AgentSpace::newInstance());
            $clickProvenance->stepConfirmationId = (int)$storedStep->id;
            $folderAnswer = $this->createFolder(FolderCreatingManagementMCPPackage::class, $stepCardsOwnerConsentsService, self::FOLDER_NAMES[$stepIndex], $clickProvenance);
            self::assertNull($clickProvenance->changedStepConsentRequest, 'the step reads as the owner saw it');
            self::assertStringContainsString('Created the folder.', $folderAnswer);
        }

        self::assertSame(self::FOLDER_NAMES, $this->recordingFoldersDriveNodesService->createdFolderNames);
    }

    public function testAClickRunsAStepOnlyAsItWasStored(): void
    {
        $stepCardsOwnerConsentsService = new StepCardsOwnerConsentsService();
        $this->createFoldersHeldForTheOwner(FolderCreatingManagementMCPPackage::class, $stepCardsOwnerConsentsService);
        $stepsOfCard = $stepCardsOwnerConsentsService->findStepsOfCard($stepCardsOwnerConsentsService->findCards()[0]);
        $clickProvenance = AgentToolCallProvenance::forDirectCallWithoutAgent(AgentSpace::newInstance());
        $clickProvenance->stepConfirmationId = (int)$stepsOfCard[1]->id;

        try {
            // the second step's id with the third step's folder: another target than the owner saw on that line
            $this->createFolder(FolderCreatingManagementMCPPackage::class, $stepCardsOwnerConsentsService, self::FOLDER_NAMES[2], $clickProvenance);
            self::fail('a step ran for a target the owner did not see on it');
        } catch (OwnerConsentMissingException) {
        }

        self::assertNotNull($clickProvenance->changedStepConsentRequest);
        self::assertSame([], $this->recordingFoldersDriveNodesService->createdFolderNames);
    }

    public function testADiscardedCardRunsNoStep(): void
    {
        $stepCardsOwnerConsentsService = new StepCardsOwnerConsentsService();
        $this->createFoldersHeldForTheOwner(FolderCreatingManagementMCPPackage::class, $stepCardsOwnerConsentsService);

        // the owner discards the card: ddd-agents runs none of its stored steps, and the agent's held calls stay held
        self::assertCount(1, $stepCardsOwnerConsentsService->findCards());
        self::assertSame([], $this->recordingFoldersDriveNodesService->createdFolderNames);
    }

    public function testANewTurnStartsANewCard(): void
    {
        $stepCardsOwnerConsentsService = new StepCardsOwnerConsentsService();
        $this->createFoldersHeldForTheOwner(FolderCreatingManagementMCPPackage::class, $stepCardsOwnerConsentsService);
        $stepCardsOwnerConsentsService->currentTurnKey = 'turn-2';

        $this->createFolderHeldForTheOwner(FolderCreatingManagementMCPPackage::class, $stepCardsOwnerConsentsService, '2028');

        self::assertCount(2, $stepCardsOwnerConsentsService->findCards());
    }

    public function testWithAnOlderAgentsEveryStepIsACardOfItsOwn(): void
    {
        $stepCardsOwnerConsentsService = new StepCardsOwnerConsentsService();

        $this->createFoldersHeldForTheOwner(OlderAgentsFolderCreatingManagementMCPPackage::class, $stepCardsOwnerConsentsService);

        self::assertCount(3, $stepCardsOwnerConsentsService->findCards(), 'one card per step, as before');
        foreach ($stepCardsOwnerConsentsService->findCards() as $card) {
            self::assertNull($card->bundleKey);
        }
        $agentDriveMount = $this->buildAgentDriveStoresService()->findMountsOfCall($this->buildProvenance())->getElements();
        $sharedMount = array_values(array_filter($agentDriveMount, static fn (AgentDriveMount $mount): bool => !$mount->isOwnDrive))[0];
        self::assertNull(OlderAgentsFolderCreatingManagementMCPPackage::buildWriteConsentBundleKey($sharedMount));
        self::assertSame(OwnerConsentRequest::buildDriveWriteBundleKey(CloudDriveAgentDriveStoreService::STORE_NAME, '77'), CloudDriveManagementMCPPackage::buildWriteConsentBundleKey($sharedMount));
    }

    public function testTheSettingsOfASpaceAreNeverBundled(): void
    {
        $recordingOwnerConsentsService = new RecordingOwnerConsentsService();
        $settingsRequestDto = new DriveSpaceSettingsSetRequestDto();
        $settingsRequestDto->space = 'record-77';
        $settingsRequestDto->isAudienceWriteLocked = true;
        $fixedSpaceDriveSpacesService = new FixedSpaceDriveSpacesService($this->sharedDriveSpace);

        $this->buildManagementPackage(FolderCreatingManagementMCPPackage::class)->setDriveSpaceSettings(
            $settingsRequestDto,
            $this->buildAgentDriveStoresService(),
            $fixedSpaceDriveSpacesService,
            $recordingOwnerConsentsService,
            $this->buildProvenance()
        );

        self::assertCount(1, $recordingOwnerConsentsService->ownerConsentRequests);
        self::assertSame('setDriveSpaceSettings', $recordingOwnerConsentsService->ownerConsentRequests[0]->toolName);
        self::assertNull($recordingOwnerConsentsService->ownerConsentRequests[0]->bundleKey, 'a settings change is a card of its own');
        self::assertSame(1, $fixedSpaceDriveSpacesService->savedSettingsChanges);
    }

    /**
     * The three folders of one turn, each held for the owner.
     *
     * @param class-string<FolderCreatingManagementMCPPackage> $managementPackageClass
     * @return string[] The tool's answer to each call
     */
    protected function createFoldersHeldForTheOwner(string $managementPackageClass, OwnerConsentsService $ownerConsentsService): array
    {
        $heldAnswers = [];
        foreach (self::FOLDER_NAMES as $folderName) {
            $heldAnswers[] = $this->createFolderHeldForTheOwner($managementPackageClass, $ownerConsentsService, $folderName);
        }
        return $heldAnswers;
    }

    /** @param class-string<FolderCreatingManagementMCPPackage> $managementPackageClass */
    protected function createFolderHeldForTheOwner(string $managementPackageClass, OwnerConsentsService $ownerConsentsService, string $folderName): string
    {
        try {
            $this->createFolder($managementPackageClass, $ownerConsentsService, $folderName, $this->buildProvenance());
        } catch (OwnerConsentMissingException $ownerConsentMissingException) {
            return $ownerConsentMissingException->getMessage();
        }
        self::fail('the folder was created without the owner');
    }

    /** @param class-string<FolderCreatingManagementMCPPackage> $managementPackageClass */
    protected function createFolder(string $managementPackageClass, OwnerConsentsService $ownerConsentsService, string $folderName, AgentToolCallProvenance $callProvenance): string
    {
        $folderRequestDto = new DriveFolderCreateRequestDto();
        $folderRequestDto->parentPath = 'drivespaces/record-77';
        $folderRequestDto->name = $folderName;
        return $this->buildManagementPackage($managementPackageClass)->createDriveFolder(
            $folderRequestDto,
            $this->buildAgentDriveStoresService(),
            $this->recordingFoldersDriveNodesService,
            new FixedSpaceDriveSpacesService($this->sharedDriveSpace),
            $ownerConsentsService,
            new FolderTargetAgentDriveStoreService($this->recordingFoldersDriveNodesService),
            $callProvenance
        )->toLlmMarkdown();
    }

    /** @param class-string<FolderCreatingManagementMCPPackage> $managementPackageClass */
    protected function buildManagementPackage(string $managementPackageClass): FolderCreatingManagementMCPPackage
    {
        /** @var FolderCreatingManagementMCPPackage $managementPackage */
        $managementPackage = (new ReflectionClass($managementPackageClass))->newInstanceWithoutConstructor();
        return $managementPackage;
    }

    /** A shared space mounted READ_WRITE: outward-visible, so its writes ask the owner */
    protected function buildAgentDriveStoresService(): AgentDriveStoresService
    {
        $folderTargetAgentDriveStoreService = new FolderTargetAgentDriveStoreService($this->recordingFoldersDriveNodesService);
        $folderTargetAgentDriveStoreService->namedDriveSpace = $this->sharedDriveSpace;
        $folderTargetAgentDriveStoreService->grantedMode = AgentDriveMount::MODE_READ_WRITE;
        $agentDriveStoresService = new AgentDriveStoresService();
        $agentDriveStoresService->setAgentDriveStores([$folderTargetAgentDriveStoreService]);
        return $agentDriveStoresService;
    }

    protected function buildProvenance(): AgentToolCallProvenance
    {
        return AgentToolCallProvenance::forEvalHarness(AgentSpace::newInstance());
    }
}
