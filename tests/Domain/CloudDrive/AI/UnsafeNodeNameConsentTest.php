<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\AI;

use DDD\Domain\AI\Entities\AgentSpaces\AgentSpace;
use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Conversations\Agent\Decisions\OwnerConsent\OwnerConsentLine;
use DDD\Domain\AI\Entities\Conversations\Agent\Decisions\OwnerConsent\OwnerConsentRequest;
use DDD\Domain\AI\Entities\Drives\AgentDriveMount;
use DDD\Domain\AI\Exceptions\Conversations\OwnerConsentMissingException;
use DDD\Domain\AI\Services\Drives\AgentDriveStoresService;
use DDD\Domain\CloudDrive\Entities\AI\ConsentSteps\DriveOrganizeConsentStepTexts;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\DriveSpacesService;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Presentation\Mcp\Client\CloudDrive\CloudDriveManagementMCPPackage;
use DDD\Presentation\Mcp\Client\CloudDrive\Dtos\DriveFilesOrganizeRequestDto;
use DDD\Presentation\Mcp\Client\CloudDrive\Dtos\DriveFilesTrashRequestDto;
use DDD\Presentation\Mcp\Client\CloudDrive\Dtos\DriveFolderCreateRequestDto;
use DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support\FolderTargetAgentDriveStoreService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support\OrganizedNodesDriveNodesService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support\OrganizingManagementMCPPackage;
use DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support\RecordingOwnerConsentsService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Names with control, text-direction or invisible characters (`DriveNode::UNSAFE_NAME_CHARACTERS_PATTERN`): a `rename`
 * or a new folder's `name` holding one is refused before the write gate, so no consent card shows a spoofed name; a
 * stored name holding one is written visibly as `<U+202E>` in the target and consequence lines of a card.
 */
class UnsafeNodeNameConsentTest extends TestCase
{
    public const int SHARED_SPACE_ID = 77;
    public const int LEGACY_NODE_ID = 812;
    public const int LEGACY_FOLDER_NODE_ID = 501;
    /** @var string Shows as `Invoiceexe.pdf` */
    public const string SPOOFED_NAME = "Invoice\u{202E}fdp.exe";
    public const string LEGACY_PATH = "drivespaces/record-77/Brand/Invoice\u{202E}fdp.exe";
    public const string LEGACY_FOLDER_PATH = "drivespaces/record-77/Brand/Ar\u{200B}chive";

    protected OrganizedNodesDriveNodesService $organizedNodesDriveNodesService;

    protected RecordingOwnerConsentsService $recordingOwnerConsentsService;

    protected DriveSpace $sharedDriveSpace;

    protected function setUp(): void
    {
        parent::setUp();
        $this->organizedNodesDriveNodesService = new OrganizedNodesDriveNodesService();
        $this->organizedNodesDriveNodesService->pathsByNodeId = [
            self::LEGACY_NODE_ID => 'Brand/' . self::SPOOFED_NAME,
            self::LEGACY_FOLDER_NODE_ID => "Brand/Ar\u{200B}chive",
            500 => 'Brand',
        ];
        $this->recordingOwnerConsentsService = new RecordingOwnerConsentsService();
        $this->recordingOwnerConsentsService->isOwnerConsentGiven = false;
        $this->sharedDriveSpace = DriveSpace::newInstance();
        $this->sharedDriveSpace->id = self::SHARED_SPACE_ID;
        $this->sharedDriveSpace->spaceKey = 'record:' . self::SHARED_SPACE_ID;
        $this->sharedDriveSpace->title = 'Record ' . self::SHARED_SPACE_ID;
        $this->sharedDriveSpace->audience = DriveSpace::AUDIENCE_SHARED;
    }

    public function testARenameToASpoofedNameIsRefusedBeforeTheCard(): void
    {
        try {
            $this->organize($this->buildOrganizeRequestDto(self::LEGACY_PATH, null, "Logo\u{2066}gvs.exe"));
            self::fail('a spoofed rename passed');
        } catch (BadRequestException $refusal) {
            self::assertStringContainsString('`rename` refused, nothing was changed', $refusal->getMessage());
            self::assertStringContainsString('<U+2066>', $refusal->getMessage());
            self::assertSame(0, preg_match(DriveNode::UNSAFE_NAME_CHARACTERS_PATTERN, $refusal->getMessage()), 'the refusal shows no raw character');
        }
        self::assertSame([], $this->recordingOwnerConsentsService->ownerConsentRequests, 'no consent card');
        self::assertSame([], $this->organizedNodesDriveNodesService->recordedMoves);
    }

    public function testARenameTheServiceWouldRefuseIsRefusedBeforeTheCard(): void
    {
        foreach (['Archiv/Logo.svg', '..', str_repeat('a', DriveNode::MAX_NAME_LENGTH + 1)] as $invalidName) {
            try {
                $this->organize($this->buildOrganizeRequestDto(self::LEGACY_PATH, null, $invalidName));
                self::fail('an invalid rename passed: ' . $invalidName);
            } catch (BadRequestException $refusal) {
                self::assertStringContainsString('`rename` refused, nothing was changed', $refusal->getMessage());
            }
        }
        self::assertSame([], $this->recordingOwnerConsentsService->ownerConsentRequests, 'no consent card');
    }

    public function testANewFolderWithASpoofedNameIsRefusedBeforeTheCard(): void
    {
        $folderCreateRequestDto = new DriveFolderCreateRequestDto();
        $folderCreateRequestDto->parentPath = 'drivespaces/record-77/Brand';
        $folderCreateRequestDto->name = "Rechnungen\u{200F}";
        /** @var DriveSpacesService $driveSpacesService */
        $driveSpacesService = (new ReflectionClass(DriveSpacesService::class))->newInstanceWithoutConstructor();
        try {
            $this->buildManagementPackage()->createDriveFolder(
                $folderCreateRequestDto,
                $this->buildAgentDriveStoresService(),
                $this->organizedNodesDriveNodesService,
                $driveSpacesService,
                $this->recordingOwnerConsentsService,
                new FolderTargetAgentDriveStoreService($this->organizedNodesDriveNodesService),
                $this->buildProvenance()
            );
            self::fail('a spoofed folder name passed');
        } catch (BadRequestException $refusal) {
            self::assertStringContainsString('`name` refused, nothing was changed', $refusal->getMessage());
            self::assertStringContainsString('<U+200F>', $refusal->getMessage());
        }
        self::assertSame([], $this->recordingOwnerConsentsService->ownerConsentRequests, 'no consent card');
    }

    public function testAStoredSpoofedNameIsWrittenVisiblyOnTheCard(): void
    {
        $ownerConsentRequest = $this->findRequestOfHeldOrganize($this->buildOrganizeRequestDto(self::LEGACY_PATH, self::LEGACY_FOLDER_PATH, null));

        self::assertSame('drivespaces/record-77/Brand/Invoice<U+202E>fdp.exe in Record 77', $ownerConsentRequest->targetLine);
        self::assertSame(
            'it moves into drivespaces/record-77/Brand/Ar<U+200B>chive; people of that space (partner users of the record) see the change',
            $ownerConsentRequest->consequenceLine
        );
        self::assertSame(DriveOrganizeConsentStepTexts::ORGANIZE_MOVE_AUDIENCE_CONSEQUENCE_LINE_MESSAGE, $ownerConsentRequest->consequenceText?->template, 'still the text key the owner\'s screen translates');
        self::assertSame('drivespaces/record-77/Brand/Ar<U+200B>chive', $ownerConsentRequest->consequenceText?->replacements['destination'] ?? null);
        self::assertSame('organizeDriveFiles|77:812|move', $ownerConsentRequest->targetKey, 'the target key is the node, unchanged');
        self::assertSame([], $this->organizedNodesDriveNodesService->recordedMoves);
    }

    public function testATrashOfAStoredSpoofedNameShowsItVisibly(): void
    {
        $trashRequestDto = new DriveFilesTrashRequestDto();
        $trashRequestDto->paths = [self::LEGACY_PATH];
        try {
            $this->buildManagementPackage()->trashDriveFiles(
                $trashRequestDto,
                $this->buildAgentDriveStoresService(),
                $this->organizedNodesDriveNodesService,
                $this->recordingOwnerConsentsService,
                new FolderTargetAgentDriveStoreService($this->organizedNodesDriveNodesService),
                $this->buildProvenance()
            );
            self::fail('trashed without the owner');
        } catch (OwnerConsentMissingException) {
        }
        self::assertSame('drivespaces/record-77/Brand/Invoice<U+202E>fdp.exe in Record 77', $this->recordingOwnerConsentsService->ownerConsentRequests[0]->targetLine);
        self::assertSame(0, preg_match(DriveNode::UNSAFE_NAME_CHARACTERS_PATTERN, $this->recordingOwnerConsentsService->ownerConsentRequests[0]->targetLine));
    }

    public function testCleanLinesStayAsTheyWere(): void
    {
        $consentLine = OwnerConsentLine::of(DriveOrganizeConsentStepTexts::ORGANIZE_RENAME_CONSEQUENCE_LINE_MESSAGE, ['newName' => 'Logo 2025.svg']);

        self::assertSame($consentLine, CloudDriveManagementMCPPackage::buildDisplaySafeConsentLine($consentLine), 'the same line: its lines hash does not change');
        self::assertSame('people of that space see the change', CloudDriveManagementMCPPackage::buildDisplaySafeConsentLine('people of that space see the change'));
        $escapedLine = CloudDriveManagementMCPPackage::buildDisplaySafeConsentLine(OwnerConsentLine::of(DriveOrganizeConsentStepTexts::ORGANIZE_RENAME_CONSEQUENCE_LINE_MESSAGE, ['newName' => self::SPOOFED_NAME]));
        self::assertInstanceOf(OwnerConsentLine::class, $escapedLine);
        self::assertSame(['newName' => 'Invoice<U+202E>fdp.exe'], $escapedLine->replacements);
    }

    public function testTheRuleMatchesTheServiceList(): void
    {
        foreach ([0x0000, 0x001F, 0x007F, 0x0085, 0x009F, 0x061C, 0x180E, 0x200B, 0x200E, 0x200F, 0x2028, 0x2029, 0x202A, 0x202E, 0x2060, 0x2066, 0x2069, 0xFEFF, 0xE0000, 0xE0041, 0xE007F] as $codePoint) {
            self::assertNotNull(DriveNode::findUnsafeNameCharactersReason('a' . mb_chr($codePoint, 'UTF-8') . 'b'), sprintf('U+%04X', $codePoint));
        }
        foreach (['Rechnung März.pdf', 'عربي.txt', 'שלום.docx', '日本語.xlsx', 'emoji 🎉.png'] as $name) {
            self::assertNull(DriveNode::findUnsafeNameCharactersReason($name), $name);
        }
        self::assertSame('a name must be valid UTF-8', DriveNode::findUnsafeNameCharactersReason("bad\xC3\x28"));
        self::assertNull(DriveNode::findInvalidNameReason(self::SPOOFED_NAME), 'a stored name stays valid for listing and moves');
    }

    public function testJoinersAreAllowedInsideANameButNotAlone(): void
    {
        // Persian with a ZWNJ, a family emoji ZWJ sequence, emoji variation selectors
        foreach (["\u{0645}\u{06CC}\u{200C}\u{062E}\u{0648}\u{0627}\u{0647}\u{0645}.txt", "family \u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}\u{200D}\u{1F466}.png", "heart \u{2764}\u{FE0F}\u{2764}\u{FE0E}.png"] as $name) {
            self::assertNull(DriveNode::findUnsafeNameCharactersReason($name), bin2hex($name));
        }
        foreach (["\u{200D}", "\u{200C} \u{200D}"] as $name) {
            self::assertStringContainsString('joiners', (string)DriveNode::findUnsafeNameCharactersReason($name), bin2hex($name));
        }
    }

    public function testTheCardOfAStoredNameWithAJoinerReadsAsBefore(): void
    {
        $consentLine = OwnerConsentLine::of(DriveOrganizeConsentStepTexts::ORGANIZE_RENAME_CONSEQUENCE_LINE_MESSAGE, ['newName' => "Ar\u{200D}chive"]);
        $escapedLine = CloudDriveManagementMCPPackage::buildDisplaySafeConsentLine($consentLine);
        self::assertInstanceOf(OwnerConsentLine::class, $escapedLine);
        self::assertSame(['newName' => 'Ar<U+200D>chive'], $escapedLine->replacements, 'the escape of 0.15.8 before the joiners were allowed');
        self::assertSame("tag<U+E0041> line<U+2028>", DriveNode::escapeUnsafeNameCharacters("tag\u{E0041} line\u{2028}"));
    }

    protected function findRequestOfHeldOrganize(DriveFilesOrganizeRequestDto $organizeRequestDto): OwnerConsentRequest
    {
        try {
            $this->organize($organizeRequestDto);
            self::fail('organized without the owner');
        } catch (OwnerConsentMissingException) {
        }
        self::assertCount(1, $this->recordingOwnerConsentsService->ownerConsentRequests);
        return $this->recordingOwnerConsentsService->ownerConsentRequests[0];
    }

    protected function organize(DriveFilesOrganizeRequestDto $organizeRequestDto): string
    {
        return $this->buildManagementPackage()->organizeDriveFiles(
            $organizeRequestDto,
            $this->buildAgentDriveStoresService(),
            $this->organizedNodesDriveNodesService,
            $this->recordingOwnerConsentsService,
            new FolderTargetAgentDriveStoreService($this->organizedNodesDriveNodesService),
            $this->buildProvenance()
        )->toLlmMarkdown();
    }

    protected function buildOrganizeRequestDto(string $path, ?string $moveTo, ?string $rename): DriveFilesOrganizeRequestDto
    {
        $organizeRequestDto = new DriveFilesOrganizeRequestDto();
        $organizeRequestDto->path = $path;
        $organizeRequestDto->moveTo = $moveTo;
        $organizeRequestDto->rename = $rename;
        return $organizeRequestDto;
    }

    protected function buildManagementPackage(): OrganizingManagementMCPPackage
    {
        /** @var OrganizingManagementMCPPackage $managementPackage */
        $managementPackage = (new ReflectionClass(OrganizingManagementMCPPackage::class))->newInstanceWithoutConstructor();
        $managementPackage->nodesByArgument = [
            self::LEGACY_PATH => $this->buildNode(self::LEGACY_NODE_ID, self::SPOOFED_NAME, DriveNode::NODE_TYPE_FILE),
            self::LEGACY_FOLDER_PATH => $this->buildNode(self::LEGACY_FOLDER_NODE_ID, "Ar\u{200B}chive", DriveNode::NODE_TYPE_FOLDER),
            'drivespaces/record-77/Brand' => $this->buildNode(500, 'Brand', DriveNode::NODE_TYPE_FOLDER),
        ];
        return $managementPackage;
    }

    protected function buildNode(int $driveNodeId, string $name, string $nodeType): DriveNode
    {
        $driveNode = DriveNode::newInstance();
        $driveNode->id = $driveNodeId;
        $driveNode->driveSpaceId = self::SHARED_SPACE_ID;
        $driveNode->parentNodeId = 500;
        $driveNode->nodeType = $nodeType;
        $driveNode->name = $name;
        return $driveNode;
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
