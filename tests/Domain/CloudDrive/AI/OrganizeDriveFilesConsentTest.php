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
use DDD\Domain\CloudDrive\Entities\AI\ConsentSteps\DriveOrganizeConsentStepTexts;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Presentation\Mcp\Client\CloudDrive\CloudDriveManagementMCPPackage;
use DDD\Presentation\Mcp\Client\CloudDrive\Dtos\DriveFilesOrganizeRequestDto;
use DDD\Presentation\Mcp\Client\CloudDrive\Dtos\DriveFilesTrashRequestDto;
use DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support\ClickedStepOwnerConsentsService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support\FolderTargetAgentDriveStoreService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support\OrganizedNodesDriveNodesService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support\OrganizingManagementMCPPackage;
use DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support\RecordingOwnerConsentsService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support\StepCardsOwnerConsentsService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * The owner's card of `organizeDriveFiles` in a consent space shows where the file goes and its new name (consequence
 * line), the step's target key is the node (`organizeDriveFiles|<space id>:<node id>|<kind>`), so a path and a
 * `drive/<id>` reference of one file are one target, while a rename and a move of it in two calls are two steps. A step
 * stored before 0.15.7 reads differently now and fails closed.
 */
class OrganizeDriveFilesConsentTest extends TestCase
{
    public const int SHARED_SPACE_ID = 77;
    public const int LOGO_NODE_ID = 812;
    public const int BRAND_FOLDER_NODE_ID = 500;
    public const int ARCHIVE_FOLDER_NODE_ID = 501;
    public const int OLD_FOLDER_NODE_ID = 502;
    public const string LOGO_PATH = 'drivespaces/record-77/Brand/Logo.svg';
    public const string LOGO_REFERENCE = 'drive/812';

    protected OrganizedNodesDriveNodesService $organizedNodesDriveNodesService;

    protected DriveSpace $sharedDriveSpace;

    protected function setUp(): void
    {
        parent::setUp();
        $this->organizedNodesDriveNodesService = new OrganizedNodesDriveNodesService();
        $this->organizedNodesDriveNodesService->pathsByNodeId = [
            self::LOGO_NODE_ID => 'Brand/Logo.svg',
            self::BRAND_FOLDER_NODE_ID => 'Brand',
            self::ARCHIVE_FOLDER_NODE_ID => 'Brand/Archive',
            self::OLD_FOLDER_NODE_ID => 'Brand/Old',
        ];
        $this->sharedDriveSpace = DriveSpace::newInstance();
        $this->sharedDriveSpace->id = self::SHARED_SPACE_ID;
        $this->sharedDriveSpace->spaceKey = 'record:' . self::SHARED_SPACE_ID;
        $this->sharedDriveSpace->title = 'Record ' . self::SHARED_SPACE_ID;
        $this->sharedDriveSpace->audience = DriveSpace::AUDIENCE_SHARED;
    }

    public function testTheCardShowsTheDestinationAndTheNewName(): void
    {
        $ownerConsentRequest = $this->findRequestOfHeldOrganize(self::LOGO_PATH, 'drivespaces/record-77/Brand/Archive', 'Logo 2025.svg');

        self::assertSame('organizeDriveFiles', $ownerConsentRequest->toolName);
        self::assertSame(self::LOGO_PATH . ' in Record 77', $ownerConsentRequest->targetLine);
        self::assertSame(
            'it moves into drivespaces/record-77/Brand/Archive under the new name Logo 2025.svg; people of that space (partner users of the record) see the change',
            $ownerConsentRequest->consequenceLine
        );
        self::assertSame(DriveOrganizeConsentStepTexts::ORGANIZE_MOVE_AND_RENAME_AUDIENCE_CONSEQUENCE_LINE_MESSAGE, $ownerConsentRequest->consequenceText?->template, 'a text key the owner\'s screen translates');
        self::assertSame('organizeDriveFiles|77:812|move+rename', $ownerConsentRequest->targetKey);
        self::assertSame([], $this->organizedNodesDriveNodesService->recordedMoves, 'nothing moved before the owner');
    }

    public function testAMoveAloneAndARenameAloneNameTheirChange(): void
    {
        $moveRequest = $this->findRequestOfHeldOrganize(self::LOGO_PATH, 'drivespaces/record-77/Brand/Archive', null);
        $renameRequest = $this->findRequestOfHeldOrganize(self::LOGO_PATH, null, 'Logo 2025.svg');
        $tagsRequest = $this->findRequestOfHeldOrganize(self::LOGO_PATH, null, null, ['logo']);

        self::assertSame('it moves into drivespaces/record-77/Brand/Archive; people of that space (partner users of the record) see the change', $moveRequest->consequenceLine);
        self::assertSame('organizeDriveFiles|77:812|move', $moveRequest->targetKey);
        self::assertSame('its new name is Logo 2025.svg; people of that space (partner users of the record) see the change', $renameRequest->consequenceLine);
        self::assertSame('organizeDriveFiles|77:812|rename', $renameRequest->targetKey);
        self::assertSame('people of that space (partner users of the record) see the change', $tagsRequest->consequenceLine, 'tags keep the mount\'s line');
        self::assertSame('organizeDriveFiles|77:812|metadata', $tagsRequest->targetKey);
    }

    public function testAPathAndAReferenceOfOneFileAreOneTarget(): void
    {
        $requestOfPath = $this->findRequestOfHeldOrganize(self::LOGO_PATH, 'drivespaces/record-77/Brand/Archive', null);
        $requestOfReference = $this->findRequestOfHeldOrganize(self::LOGO_REFERENCE, 'drivespaces/record-77/Brand/Old', null);

        self::assertSame($requestOfPath->targetKey, $requestOfReference->targetKey);
        self::assertSame(self::LOGO_PATH . ' in Record 77', $requestOfReference->targetLine, 'the owner sees the file\'s path, not only its reference');
    }

    public function testAPathAndAReferenceReplaceEachOtherInABundle(): void
    {
        if (!StepCardsOwnerConsentsService::doesAgentsReplaceStepsInBundle()) {
            self::markTestSkipped('needs ddd-agents 0.28.1 (a newer step of the same target replaces the open one in a bundle)');
        }
        $stepCardsOwnerConsentsService = new StepCardsOwnerConsentsService();
        $this->organizeHeldForTheOwner($stepCardsOwnerConsentsService, $this->buildOrganizeRequestDto('drivespaces/record-77/Brand/Report.pdf', null, 'Report 2025.pdf'));

        $this->organizeHeldForTheOwner($stepCardsOwnerConsentsService, $this->buildOrganizeRequestDto(self::LOGO_PATH, 'drivespaces/record-77/Brand/Archive', null));
        $this->organizeHeldForTheOwner($stepCardsOwnerConsentsService, $this->buildOrganizeRequestDto(self::LOGO_REFERENCE, 'drivespaces/record-77/Brand/Old', null));

        $cards = $stepCardsOwnerConsentsService->findCards();
        self::assertCount(1, $cards, 'one card');
        $stepsOfCard = $stepCardsOwnerConsentsService->findStepsOfCard($cards[0]);
        self::assertCount(2, $stepsOfCard, 'the second move of the logo replaced the first');
        $newerMoveRequest = $this->findRequestOfHeldOrganize(self::LOGO_REFERENCE, 'drivespaces/record-77/Brand/Old', null);
        self::assertSame(AgentStepConfirmation::computeLinesHash($newerMoveRequest), $stepsOfCard[1]->linesHash, 'the card shows the newer destination');
    }

    public function testARenameAndAMoveOfOneFileAreTwoSteps(): void
    {
        $stepCardsOwnerConsentsService = new StepCardsOwnerConsentsService();

        $this->organizeHeldForTheOwner($stepCardsOwnerConsentsService, $this->buildOrganizeRequestDto(self::LOGO_PATH, null, 'Logo 2025.svg'));
        $this->organizeHeldForTheOwner($stepCardsOwnerConsentsService, $this->buildOrganizeRequestDto(self::LOGO_REFERENCE, 'drivespaces/record-77/Brand/Archive', null));

        $cards = $stepCardsOwnerConsentsService->findCards();
        self::assertCount(1, $cards);
        $stepsOfCard = $stepCardsOwnerConsentsService->findStepsOfCard($cards[0]);
        self::assertCount(2, $stepsOfCard, 'both stay on the card');
        self::assertSame(['organizeDriveFiles|77:812|rename', 'organizeDriveFiles|77:812|move'], array_map(static fn (AgentStepConfirmation $step): string => (string)$step->targetKey, $stepsOfCard));
    }

    public function testTheOwnersClickRunsTheStepAsShown(): void
    {
        $shownStep = $this->buildStoredStep($this->findRequestOfHeldOrganize(self::LOGO_PATH, 'drivespaces/record-77/Brand/Archive', 'Logo 2025.svg'));
        $clickProvenance = $this->buildClickProvenance($shownStep);

        $this->organize(new ClickedStepOwnerConsentsService($shownStep), $this->buildOrganizeRequestDto(self::LOGO_PATH, 'drivespaces/record-77/Brand/Archive', 'Logo 2025.svg'), $clickProvenance);

        self::assertNull($clickProvenance->changedStepConsentRequest);
        self::assertSame(['move 812 into 501 as Logo 2025.svg'], $this->organizedNodesDriveNodesService->recordedMoves);
    }

    public function testAStepStoredWithTheOldLinesFailsClosed(): void
    {
        $agentDriveMount = $this->findSharedMount();
        // a step stored by 0.15.6: the path as target key, the mount's line without destination and name
        $storedRequest = OwnerConsentRequest::forAction(
            'organizeDriveFiles',
            'organize a file in a shared drive space',
            self::LOGO_PATH . ' in Record 77',
            CloudDriveManagementMCPPackage::buildWriteConsentConsequenceLine($agentDriveMount),
            'organizeDriveFiles|' . self::LOGO_PATH
        );
        $shownStep = $this->buildStoredStep($storedRequest);
        $clickProvenance = $this->buildClickProvenance($shownStep);

        try {
            $this->organize(new ClickedStepOwnerConsentsService($shownStep), $this->buildOrganizeRequestDto(self::LOGO_PATH, 'drivespaces/record-77/Brand/Archive', null), $clickProvenance);
            self::fail('a step stored with the old lines ran');
        } catch (OwnerConsentMissingException) {
        }

        self::assertSame([], $this->organizedNodesDriveNodesService->recordedMoves, 'nothing moved');
        self::assertSame('organizeDriveFiles|77:812|move', $clickProvenance->changedStepConsentRequest?->targetKey, 'the step is asked again as it reads now');
    }

    public function testATrashOfAPathAndOfAReferenceIsOneTarget(): void
    {
        $recordingOwnerConsentsService = new RecordingOwnerConsentsService();
        $recordingOwnerConsentsService->isOwnerConsentGiven = false;

        foreach ([self::LOGO_PATH, self::LOGO_REFERENCE] as $argument) {
            $trashRequestDto = new DriveFilesTrashRequestDto();
            $trashRequestDto->paths = [$argument];
            try {
                $this->buildManagementPackage()->trashDriveFiles(
                    $trashRequestDto,
                    $this->buildAgentDriveStoresService(),
                    $this->organizedNodesDriveNodesService,
                    $recordingOwnerConsentsService,
                    new FolderTargetAgentDriveStoreService($this->organizedNodesDriveNodesService),
                    $this->buildProvenance()
                );
                self::fail('trashed without the owner');
            } catch (OwnerConsentMissingException) {
            }
        }

        [$requestOfPath, $requestOfReference] = $recordingOwnerConsentsService->ownerConsentRequests;
        self::assertSame('trashDriveFiles|77:812', $requestOfPath->targetKey);
        self::assertSame($requestOfPath->targetKey, $requestOfReference->targetKey);
        self::assertSame(self::LOGO_PATH . ' in Record 77', $requestOfReference->targetLine);
        self::assertSame([], $this->organizedNodesDriveNodesService->trashedNodeIds);
    }

    public function testANodeWithoutIdsKeepsTheOldKeyForm(): void
    {
        $driveNode = DriveNode::newInstance();

        self::assertSame('trashDriveFiles|Brand/Logo.svg', CloudDriveManagementMCPPackage::buildNodeTargetKey('trashDriveFiles', $driveNode, 'Brand/Logo.svg'));
        self::assertSame('organizeDriveFiles|Brand/Logo.svg|move', CloudDriveManagementMCPPackage::buildNodeTargetKey('organizeDriveFiles', $driveNode, 'Brand/Logo.svg', 'move'));
    }

    /** @param string[]|null $tags */
    protected function findRequestOfHeldOrganize(string $path, ?string $moveTo, ?string $rename, ?array $tags = null): OwnerConsentRequest
    {
        $recordingOwnerConsentsService = new RecordingOwnerConsentsService();
        $recordingOwnerConsentsService->isOwnerConsentGiven = false;
        $this->organizeHeldForTheOwner($recordingOwnerConsentsService, $this->buildOrganizeRequestDto($path, $moveTo, $rename, $tags));
        self::assertCount(1, $recordingOwnerConsentsService->ownerConsentRequests);
        return $recordingOwnerConsentsService->ownerConsentRequests[0];
    }

    protected function organizeHeldForTheOwner(OwnerConsentsService $ownerConsentsService, DriveFilesOrganizeRequestDto $organizeRequestDto): void
    {
        try {
            $this->organize($ownerConsentsService, $organizeRequestDto, $this->buildProvenance());
        } catch (OwnerConsentMissingException) {
            return;
        }
        self::fail('organized without the owner');
    }

    protected function organize(OwnerConsentsService $ownerConsentsService, DriveFilesOrganizeRequestDto $organizeRequestDto, AgentToolCallProvenance $callProvenance): string
    {
        return $this->buildManagementPackage()->organizeDriveFiles(
            $organizeRequestDto,
            $this->buildAgentDriveStoresService(),
            $this->organizedNodesDriveNodesService,
            $ownerConsentsService,
            new FolderTargetAgentDriveStoreService($this->organizedNodesDriveNodesService),
            $callProvenance
        )->toLlmMarkdown();
    }

    /** @param string[]|null $tags */
    protected function buildOrganizeRequestDto(string $path, ?string $moveTo, ?string $rename, ?array $tags = null): DriveFilesOrganizeRequestDto
    {
        $organizeRequestDto = new DriveFilesOrganizeRequestDto();
        $organizeRequestDto->path = $path;
        $organizeRequestDto->moveTo = $moveTo;
        $organizeRequestDto->rename = $rename;
        $organizeRequestDto->tags = $tags;
        return $organizeRequestDto;
    }

    protected function buildManagementPackage(): OrganizingManagementMCPPackage
    {
        /** @var OrganizingManagementMCPPackage $managementPackage */
        $managementPackage = (new ReflectionClass(OrganizingManagementMCPPackage::class))->newInstanceWithoutConstructor();
        $logoNode = $this->buildNode(self::LOGO_NODE_ID, 'Logo.svg', DriveNode::NODE_TYPE_FILE);
        $managementPackage->nodesByArgument = [
            self::LOGO_PATH => $logoNode,
            self::LOGO_REFERENCE => $logoNode,
            'drivespaces/record-77/Brand/Report.pdf' => $this->buildNode(813, 'Report.pdf', DriveNode::NODE_TYPE_FILE),
            'drivespaces/record-77/Brand/Archive' => $this->buildNode(self::ARCHIVE_FOLDER_NODE_ID, 'Archive', DriveNode::NODE_TYPE_FOLDER),
            'drivespaces/record-77/Brand/Old' => $this->buildNode(self::OLD_FOLDER_NODE_ID, 'Old', DriveNode::NODE_TYPE_FOLDER),
        ];
        $this->organizedNodesDriveNodesService->pathsByNodeId[813] = 'Brand/Report.pdf';
        return $managementPackage;
    }

    protected function buildNode(int $driveNodeId, string $name, string $nodeType): DriveNode
    {
        $driveNode = DriveNode::newInstance();
        $driveNode->id = $driveNodeId;
        $driveNode->driveSpaceId = self::SHARED_SPACE_ID;
        $driveNode->parentNodeId = self::BRAND_FOLDER_NODE_ID;
        $driveNode->nodeType = $nodeType;
        $driveNode->name = $name;
        return $driveNode;
    }

    protected function buildStoredStep(OwnerConsentRequest $ownerConsentRequest): AgentStepConfirmation
    {
        $storedStep = AgentStepConfirmation::newInstance();
        $storedStep->id = 61;
        $storedStep->linesHash = AgentStepConfirmation::computeLinesHash($ownerConsentRequest);
        return $storedStep;
    }

    protected function buildClickProvenance(AgentStepConfirmation $shownStep): AgentToolCallProvenance
    {
        // the click: ddd-agents runs the stored step with a call of its own (buildStoredStepProvenance())
        $clickProvenance = AgentToolCallProvenance::forDirectCallWithoutAgent(AgentSpace::newInstance());
        $clickProvenance->stepConfirmationId = (int)$shownStep->id;
        return $clickProvenance;
    }

    protected function findSharedMount(): AgentDriveMount
    {
        foreach ($this->buildAgentDriveStoresService()->findMountsOfCall($this->buildProvenance())->getElements() as $agentDriveMount) {
            if (!$agentDriveMount->isOwnDrive) {
                return $agentDriveMount;
            }
        }
        self::fail('no shared mount');
    }

    /** A shared space mounted READ_WRITE: outward-visible, so its writes ask the owner */
    protected function buildAgentDriveStoresService(): AgentDriveStoresService
    {
        $folderTargetAgentDriveStoreService = new FolderTargetAgentDriveStoreService($this->organizedNodesDriveNodesService);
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
