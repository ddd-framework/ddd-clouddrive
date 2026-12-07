<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\AI;

use DDD\Domain\AI\Entities\AgentSpaces\AgentSpace;
use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Conversations\Agent\Decisions\OwnerConsent\OwnerConsentLine;
use DDD\Domain\AI\Entities\Conversations\Agent\Decisions\OwnerConsent\OwnerConsentRequest;
use DDD\Domain\AI\Entities\Drives\AgentDriveMount;
use DDD\Domain\AI\Entities\Drives\AgentDriveMounts;
use DDD\Domain\AI\Entities\Drives\AgentDrivePath;
use DDD\Domain\AI\Services\Drives\AgentDriveStoresService;
use DDD\Domain\CloudDrive\Entities\AI\Mounts\DriveSpaceMount;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\DriveSpacesService;
use DDD\Infrastructure\Libs\Config;
use DDD\Presentation\Mcp\Client\CloudDrive\CloudDriveManagementMCPPackage;
use DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support\NamedSpaceOpeningAgentDriveStoreService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support\RecordingOwnerConsentsService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support\ReferenceOnlyMountingAgentDriveStoreService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support\TemporaryApplicationConfigDirectory;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * A shared space is mounted READ_WRITE and outward-visible, so ddd-agents decides whether its writes ask the owner
 * (`AgentDriveMount::getEffectiveWriteMode()`, the setting `AI.drives.outwardWritesNeedConsent` of ddd-agents 0.27.2).
 * Not decided means consent; the write tools take the consequence line from the mount's text key.
 */
class SharedSpaceOutwardWriteConsentTest extends TestCase
{
    /** The application config of a test that sets `AI.drives.outwardWritesNeedConsent`; removed after it */
    protected ?TemporaryApplicationConfigDirectory $temporaryApplicationConfigDirectory = null;

    protected function tearDown(): void
    {
        $this->temporaryApplicationConfigDirectory?->remove();
        $this->temporaryApplicationConfigDirectory = null;
        parent::tearDown();
    }

    public function testASharedSpaceIsMountedReadWriteAndOutwardVisibleAndAsksWhenNotDecided(): void
    {
        $agentDriveMount = $this->buildSharedSpaceStore()->findNamedMountOfCall($this->buildProvenance(), 'record-77');

        self::assertSame(AgentDriveMount::MODE_READ_WRITE, $agentDriveMount->mode);
        self::assertTrue($agentDriveMount->isOutwardVisible);
        self::assertSame('partner users of the record', $agentDriveMount->audienceDescription);
        self::assertSame(AgentDriveMount::MODE_WRITE_WITH_CONSENT, $agentDriveMount->getEffectiveWriteMode(), 'not decided = consent (and every ddd-agents before 0.27.2)');
    }

    public function testAnExplicitWriteWithConsentStaysAsGranted(): void
    {
        $agentDriveStoreService = $this->buildSharedSpaceStore();
        $agentDriveStoreService->grantedMode = AgentDriveMount::MODE_WRITE_WITH_CONSENT;
        $agentDriveStoreService->namedDriveSpace->audience = DriveSpace::AUDIENCE_INTERNAL;

        $agentDriveMount = $agentDriveStoreService->findNamedMountOfCall($this->buildProvenance(), 'record-77');

        self::assertSame(AgentDriveMount::MODE_WRITE_WITH_CONSENT, $agentDriveMount->mode);
        self::assertSame(AgentDriveMount::MODE_WRITE_WITH_CONSENT, $agentDriveMount->getEffectiveWriteMode());
    }

    public function testByDefaultAWriteIntoASharedSpaceAsksTheOwner(): void
    {
        $agentDriveMount = $this->findDecidedSharedMount();
        $recordingOwnerConsentsService = new RecordingOwnerConsentsService();

        $this->requireWriteAllowed($agentDriveMount, $recordingOwnerConsentsService);

        self::assertSame(AgentDriveMount::MODE_WRITE_WITH_CONSENT, $agentDriveMount->getEffectiveWriteMode());
        self::assertCount(1, $recordingOwnerConsentsService->ownerConsentRequests);
    }

    public function testWithTheSettingFalseAWriteIntoASharedSpaceNeedsNoConsent(): void
    {
        $this->setOutwardWritesNeedConsent(false);
        $agentDriveMount = $this->findDecidedSharedMount();
        $recordingOwnerConsentsService = new RecordingOwnerConsentsService();

        $ownerConsentReservation = $this->requireWriteAllowed($agentDriveMount, $recordingOwnerConsentsService);

        self::assertNull($ownerConsentReservation);
        self::assertSame([], $recordingOwnerConsentsService->ownerConsentRequests, 'no card');
        self::assertSame(AgentDriveMount::MODE_READ_WRITE, $agentDriveMount->getEffectiveWriteMode());
        self::assertTrue($agentDriveMount->isOutwardVisible, 'the mount still says who sees the space');
    }

    public function testTheConsequenceLineComesFromTheMountsTextKey(): void
    {
        $agentDriveMount = $this->findDecidedSharedMount();
        $recordingOwnerConsentsService = new RecordingOwnerConsentsService();

        $this->requireWriteAllowed($agentDriveMount, $recordingOwnerConsentsService);

        $ownerConsentRequest = $recordingOwnerConsentsService->ownerConsentRequests[0];
        self::assertInstanceOf(OwnerConsentLine::class, $ownerConsentRequest->consequenceText);
        self::assertEquals($agentDriveMount->buildWriteConsentConsequenceLine(), $ownerConsentRequest->consequenceText);
        self::assertSame('people of that space (partner users of the record) see the change', $ownerConsentRequest->consequenceLine, 'the English line of stored steps is unchanged');
    }

    public function testAReferenceMountOfASharedSpaceStaysFailClosed(): void
    {
        $this->setOutwardWritesNeedConsent(false);
        $ownDriveSpace = $this->buildDriveSpace(7, DriveSpace::AUDIENCE_INTERNAL);
        $ownDriveSpace->spaceKey = 'agentSpace:1';
        $furtherDriveSpaceMount = new DriveSpaceMount();
        $furtherDriveSpaceMount->driveSpace = $this->buildDriveSpace(12, DriveSpace::AUDIENCE_SHARED);
        $furtherDriveSpaceMount->mountName = 'space-12';
        $furtherDriveSpaceMount->mode = AgentDriveMount::MODE_READ_WRITE;
        $agentDriveStoreService = new class ($ownDriveSpace, $furtherDriveSpaceMount) extends ReferenceOnlyMountingAgentDriveStoreService {
            protected function getDriveSpacesService(): DriveSpacesService
            {
                return new DriveSpacesService();
            }
        };
        $agentDrivePath = new AgentDrivePath();
        $agentDrivePath->argument = 'drive/812';
        $agentDrivePath->reference = 'drive/812';
        /** @var DriveNode $driveNode */
        $driveNode = (new ReflectionClass(DriveNode::class))->newInstanceWithoutConstructor();
        $driveNode->id = 812;
        $driveNode->driveSpaceId = 12;

        $referenceMount = $agentDriveStoreService->requireMountOfNodeOfCall($this->buildProvenance(), $agentDrivePath, $driveNode);

        self::assertSame('12', $referenceMount->spaceKey);
        self::assertTrue($referenceMount->isOutwardVisible);
        self::assertNull($referenceMount->isOutwardWriteConsentRequired, 'built by the store, not decided by the registry');
        self::assertSame(AgentDriveMount::MODE_WRITE_WITH_CONSENT, $referenceMount->getEffectiveWriteMode(), 'not decided = consent, whatever the setting');
    }

    protected function findDecidedSharedMount(): AgentDriveMount
    {
        $agentDriveStoresService = new AgentDriveStoresService();
        $agentDriveStoresService->setAgentDriveStores([$this->buildSharedSpaceStore()]);
        $agentDriveMount = $agentDriveStoresService->findNamedMountOfCall(new AgentDriveMounts(), $this->buildProvenance(), 'record-77');
        self::assertInstanceOf(AgentDriveMount::class, $agentDriveMount);
        return $agentDriveMount;
    }

    protected function requireWriteAllowed(AgentDriveMount $agentDriveMount, RecordingOwnerConsentsService $recordingOwnerConsentsService): mixed
    {
        $managementPackage = (new ReflectionClass(CloudDriveManagementMCPPackage::class))->newInstanceWithoutConstructor();
        return (new ReflectionMethod(CloudDriveManagementMCPPackage::class, 'requireWriteAllowed'))->invoke(
            $managementPackage,
            $agentDriveMount,
            $recordingOwnerConsentsService,
            $this->buildProvenance(),
            'createDriveFolder',
            'create a folder in a shared drive space',
            'Offers/2027'
        );
    }

    protected function buildSharedSpaceStore(): NamedSpaceOpeningAgentDriveStoreService
    {
        $agentDriveStoreService = new NamedSpaceOpeningAgentDriveStoreService();
        $agentDriveStoreService->namedDriveSpace = $this->buildDriveSpace(77, DriveSpace::AUDIENCE_SHARED);
        return $agentDriveStoreService;
    }

    protected function buildDriveSpace(int $driveSpaceId, string $audience): DriveSpace
    {
        $driveSpace = DriveSpace::newInstance();
        $driveSpace->id = $driveSpaceId;
        $driveSpace->spaceKey = 'record:' . $driveSpaceId;
        $driveSpace->title = 'Record ' . $driveSpaceId;
        $driveSpace->audience = $audience;
        return $driveSpace;
    }

    protected function buildProvenance(): AgentToolCallProvenance
    {
        return AgentToolCallProvenance::forEvalHarness(AgentSpace::newInstance());
    }

    /**
     * The application's own value of the setting, as an application sets it: `config/app/AI/drives.php` in an
     * application config root (read by `Config::getSetting()` from the application tier)
     */
    protected function setOutwardWritesNeedConsent(bool $outwardWritesNeedConsent): void
    {
        $this->temporaryApplicationConfigDirectory?->remove();
        $this->temporaryApplicationConfigDirectory = TemporaryApplicationConfigDirectory::create([
            'AI/drives' => ['outwardWritesNeedConsent' => $outwardWritesNeedConsent],
        ]);
        // Config::getSetting() exists from Core 3.60.0; before, ddd-agents reads Config::get()
        $settingValue = method_exists(Config::class, 'getSetting')
            ? Config::getSetting(AgentDriveStoresService::OUTWARD_WRITES_NEED_CONSENT_SETTING)
            : Config::get(AgentDriveStoresService::OUTWARD_WRITES_NEED_CONSENT_SETTING);
        self::assertSame($outwardWritesNeedConsent, $settingValue, 'the application config is read');
    }
}
