<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\AI;

use DDD\Domain\AI\Entities\AgentSpaces\AgentSpace;
use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Conversations\AIConversation;
use DDD\Domain\AI\Entities\Conversations\Messages\RunSettings;
use DDD\Domain\AI\Entities\Drives\AgentDriveMount;
use DDD\Domain\AI\Services\Drives\AgentDriveStoresService;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveStoreService;
use DDD\Domain\CloudDrive\Services\AI\DriveSpaceMountResolverService;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveAgentStoreService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support\NamedSpaceOpeningAgentDriveStoreService;
use PHPUnit\Framework\TestCase;

/**
 * A space a call names by `drivespaces/<name>/` but the agent space does not mount: nothing opens by default; a host's
 * hook opens it and the mount gets the mode rules of every space mount.
 */
class CloudDriveNamedMountTest extends TestCase
{
    public function testNothingOpensByDefault(): void
    {
        $agentDriveStoreService = new NamedSpaceOpeningAgentDriveStoreService();

        self::assertNull($agentDriveStoreService->findNamedMountOfCall($this->buildProvenance(), 'record-77'));
        self::assertSame(['record-77'], $agentDriveStoreService->askedMountNames, 'the host hook is asked');
        self::assertNull($agentDriveStoreService->findNamedMountOfCall(AgentToolCallProvenance::forEvalHarness(null), 'record-77'), 'no agent space, no space mount');
    }

    public function testAConnectedDriveIsNeverOpenedByName(): void
    {
        $externalDriveAgentStoreService = (new \ReflectionClass(ExternalDriveAgentStoreService::class))->newInstanceWithoutConstructor();

        self::assertNull($externalDriveAgentStoreService->findNamedMountOfCall($this->buildProvenance(), 'Sales'));
    }

    public function testAnOpenedInternalSpaceIsMountedAsTheHostGrantsIt(): void
    {
        $agentDriveStoreService = new NamedSpaceOpeningAgentDriveStoreService();
        $agentDriveStoreService->namedDriveSpace = $this->buildDriveSpace(DriveSpace::AUDIENCE_INTERNAL);

        $agentDriveMount = $agentDriveStoreService->findNamedMountOfCall($this->buildProvenance(), 'record-77');

        self::assertSame(CloudDriveAgentDriveStoreService::STORE_NAME, $agentDriveMount->storeName);
        self::assertSame('record-77', $agentDriveMount->mountName, 'the name asked for when the host leaves it empty');
        self::assertSame('77', $agentDriveMount->spaceKey);
        self::assertSame('Record 77', $agentDriveMount->title);
        self::assertFalse($agentDriveMount->isOwnDrive);
        self::assertFalse($agentDriveMount->isOutwardVisible);
        self::assertSame(AgentDriveMount::MODE_READ_WRITE, $agentDriveMount->getEffectiveWriteMode());
    }

    public function testASharedSpaceIsWrittenWithConsent(): void
    {
        $agentDriveStoreService = new NamedSpaceOpeningAgentDriveStoreService();
        $agentDriveStoreService->namedDriveSpace = $this->buildDriveSpace(DriveSpace::AUDIENCE_SHARED);

        $agentDriveMount = $agentDriveStoreService->findNamedMountOfCall($this->buildProvenance(), 'record-77');

        self::assertSame(AgentDriveMount::MODE_READ_WRITE, $agentDriveMount->mode, 'ddd-agents decides the consent of an outward-visible mount');
        self::assertSame(AgentDriveMount::MODE_WRITE_WITH_CONSENT, $agentDriveMount->getEffectiveWriteMode());
        self::assertTrue($agentDriveMount->isOutwardVisible);
        self::assertSame('partner users of the record', $agentDriveMount->audienceDescription);
    }

    public function testTheAudienceWriteLockKeepsItReadOnly(): void
    {
        $agentDriveStoreService = new NamedSpaceOpeningAgentDriveStoreService();
        $agentDriveStoreService->agentAudience = DriveSpace::AUDIENCE_SHARED;
        $agentDriveStoreService->namedDriveSpace = $this->buildDriveSpace(DriveSpace::AUDIENCE_SHARED);
        $agentDriveStoreService->namedDriveSpace->isAudienceWriteLocked = true;

        self::assertSame(AgentDriveMount::MODE_READ_ONLY, $agentDriveStoreService->findNamedMountOfCall($this->buildProvenance(), 'record-77')->mode);
    }

    public function testAnEvalCaseKeepsItReadOnlyUnlessItsWritableMountsNameIt(): void
    {
        $agentDriveStoreService = new NamedSpaceOpeningAgentDriveStoreService();
        $agentDriveStoreService->namedDriveSpace = $this->buildDriveSpace(DriveSpace::AUDIENCE_INTERNAL);
        $agentDriveStoreService->scratchDriveSpace = DriveSpace::newInstance();

        self::assertSame(AgentDriveMount::MODE_READ_ONLY, $agentDriveStoreService->findNamedMountOfCall($this->buildEvalProvenance([]), 'record-77')->mode);
        self::assertSame(AgentDriveMount::MODE_READ_WRITE, $agentDriveStoreService->findNamedMountOfCall($this->buildEvalProvenance(['record-*']), 'record-77')->mode);
    }

    public function testAnOwnDriveIsNeverAFurtherMount(): void
    {
        $agentDriveStoreService = new NamedSpaceOpeningAgentDriveStoreService();
        $agentDriveStoreService->namedDriveSpace = $this->buildDriveSpace(DriveSpace::AUDIENCE_INTERNAL);
        $agentDriveStoreService->namedDriveSpace->spaceKey = DriveSpaceMountResolverService::buildOwnDriveSpaceKey(5);

        self::assertNull($agentDriveStoreService->findNamedMountOfCall($this->buildProvenance(), 'record-77'));
    }

    public function testThePathOfTheNamedSpaceResolvesThroughTheAgentsRegistry(): void
    {
        if (!method_exists(AgentDriveStoresService::class, 'findNamedMountOfCall')) {
            self::markTestSkipped('ddd-agents without named mounts (AgentDriveNamedMountFinder)');
        }
        $agentDriveStoreService = new NamedSpaceOpeningAgentDriveStoreService();
        $agentDriveStoreService->namedDriveSpace = $this->buildDriveSpace(DriveSpace::AUDIENCE_INTERNAL);
        $agentDriveStoresService = new AgentDriveStoresService();
        $agentDriveStoresService->setAgentDriveStores([$agentDriveStoreService]);
        $callProvenance = $this->buildProvenance();
        $agentDriveMounts = $agentDriveStoresService->findMountsOfCall($callProvenance);

        $agentDrivePath = $agentDriveStoresService->resolveDrivePath($agentDriveMounts, 'drivespaces/record-77/Offers/Offer.pdf', $callProvenance);

        self::assertSame('77', $agentDrivePath->agentDriveMount->spaceKey);
        self::assertSame('Offers/Offer.pdf', $agentDrivePath->pathInMount);
        self::assertNotNull($agentDriveMounts->findByMountName('record-77'), 'the mount joins the call');
    }

    protected function buildDriveSpace(string $audience): DriveSpace
    {
        $driveSpace = DriveSpace::newInstance();
        $driveSpace->id = 77;
        $driveSpace->spaceKey = 'record:77';
        $driveSpace->title = 'Record 77';
        $driveSpace->audience = $audience;
        return $driveSpace;
    }

    protected function buildProvenance(): AgentToolCallProvenance
    {
        return AgentToolCallProvenance::forEvalHarness(AgentSpace::newInstance());
    }

    /** @param string[] $patterns */
    protected function buildEvalProvenance(array $patterns): AgentToolCallProvenance
    {
        $conversation = AIConversation::newInstance();
        $conversation->runSettings = RunSettings::newInstance();
        $conversation->runSettings->workspaceKey = 'eval-case-r1-abc';
        $conversation->runSettings->writableMountNamePatterns = $patterns;
        return AgentToolCallProvenance::forEvalHarness(AgentSpace::newInstance(), $conversation, 'eval-case-r1-abc');
    }
}
