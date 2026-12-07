<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\AI;

use DDD\Domain\AI\Entities\AgentSpaces\AgentSpace;
use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Drives\AgentDriveMount;
use DDD\Domain\AI\Entities\Drives\AgentDrivePath;
use DDD\Domain\AI\Services\Drives\AgentDriveFindService;
use DDD\Domain\CloudDrive\Entities\AI\Mounts\DriveSpaceMount;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support\FurtherSpaceMountingAgentDriveStoreService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support\ReferenceOnlyMountingAgentDriveStoreService;
use PHPUnit\Framework\TestCase;

/**
 * A further drive a host mounts for the call (a person's own drive) through `addSpaceMountsOfCall()` is one of the
 * mounts of the call: ddd-agents' `findFiles` without `in` searches it (its places are the mounts of the call), and a
 * reference into it resolves to it. A mount added only where references are resolved (`findMountsOfReference()`, the
 * choice for a personal drive in a shared space) is read when a reference names it and is no place of the unscoped
 * search.
 */
class CloudDriveFurtherMountsOfCallTest extends TestCase
{
    public const int OWN_SPACE_ID = 7;
    public const int PERSONAL_SPACE_ID = 44;

    public function testTheUnscopedSearchCoversAFurtherDriveTheHostMountsForTheCall(): void
    {
        $store = $this->buildStore();
        $callProvenance = AgentToolCallProvenance::forEvalHarness(AgentSpace::newInstance());

        $agentDriveMounts = $store->findMountsOfCall($callProvenance);
        $searchedMounts = (new AgentDriveFindService())->findSearchedMounts($agentDriveMounts, null);

        self::assertSame(['7', '44'], array_map(static fn(AgentDriveMount $mount): string => $mount->spaceKey, array_values($searchedMounts->getElements())));
        $personalDriveMount = array_values($searchedMounts->getElements())[1];
        self::assertSame('drivespaces/my-drive/', $personalDriveMount->getPathPrefix());
        self::assertSame(AgentDriveMount::MODE_READ_ONLY, $personalDriveMount->mode, 'the mode the host grants, under the mode rules of every space mount');
    }

    public function testAReferenceIntoTheFurtherDriveResolvesToItsMount(): void
    {
        $store = $this->buildStore();
        $agentDrivePath = new AgentDrivePath();
        $agentDrivePath->argument = 'drive/900';
        $agentDrivePath->reference = 'drive/900';
        $driveNode = new DriveNode();
        $driveNode->id = 900;
        $driveNode->driveSpaceId = self::PERSONAL_SPACE_ID;

        $agentDriveMount = $store->requireMountOfNodeOfCall(AgentToolCallProvenance::forEvalHarness(AgentSpace::newInstance()), $agentDrivePath, $driveNode);

        self::assertSame('my-drive', $agentDriveMount->mountName);
    }

    public function testAReferenceOnlyDriveIsReadByReferenceAndNeverSearchedUnscoped(): void
    {
        $callProvenance = AgentToolCallProvenance::forEvalHarness(AgentSpace::newInstance());
        $store = new ReferenceOnlyMountingAgentDriveStoreService($this->buildOwnDriveSpace(), $this->buildFurtherDriveSpaceMount());

        $searchedMounts = (new AgentDriveFindService())->findSearchedMounts($store->findMountsOfCall($callProvenance), null);
        self::assertSame(['7'], array_map(static fn(AgentDriveMount $mount): string => $mount->spaceKey, array_values($searchedMounts->getElements())));

        $agentDrivePath = new AgentDrivePath();
        $agentDrivePath->argument = 'drive/900';
        $agentDrivePath->reference = 'drive/900';
        $driveNode = new DriveNode();
        $driveNode->id = 900;
        $driveNode->driveSpaceId = self::PERSONAL_SPACE_ID;
        $agentDriveMount = $store->requireMountOfNodeOfCall($callProvenance, $agentDrivePath, $driveNode);

        self::assertSame('my-drive', $agentDriveMount->mountName);
        self::assertSame(AgentDriveMount::MODE_READ_ONLY, $agentDriveMount->mode, 'built by buildSpaceMountOfCall() like every space mount');
    }

    protected function buildOwnDriveSpace(): DriveSpace
    {
        $ownDriveSpace = DriveSpace::newInstance();
        $ownDriveSpace->id = self::OWN_SPACE_ID;
        $ownDriveSpace->title = 'Agent drive';
        return $ownDriveSpace;
    }

    protected function buildFurtherDriveSpaceMount(): DriveSpaceMount
    {
        $personalDriveSpace = DriveSpace::newInstance();
        $personalDriveSpace->id = self::PERSONAL_SPACE_ID;
        $personalDriveSpace->title = 'My drive';
        $furtherDriveSpaceMount = new DriveSpaceMount();
        $furtherDriveSpaceMount->driveSpace = $personalDriveSpace;
        $furtherDriveSpaceMount->mountName = 'my-drive';
        $furtherDriveSpaceMount->mode = AgentDriveMount::MODE_READ_ONLY;
        return $furtherDriveSpaceMount;
    }

    protected function buildStore(): FurtherSpaceMountingAgentDriveStoreService
    {
        $personalDriveSpace = DriveSpace::newInstance();
        $personalDriveSpace->id = self::PERSONAL_SPACE_ID;
        $personalDriveSpace->title = 'My drive';
        $furtherDriveSpaceMount = new DriveSpaceMount();
        $furtherDriveSpaceMount->driveSpace = $personalDriveSpace;
        $furtherDriveSpaceMount->mountName = 'my-drive';
        $furtherDriveSpaceMount->mode = AgentDriveMount::MODE_READ_ONLY;
        $ownDriveSpace = DriveSpace::newInstance();
        $ownDriveSpace->id = self::OWN_SPACE_ID;
        $ownDriveSpace->title = 'Agent drive';
        return new FurtherSpaceMountingAgentDriveStoreService($ownDriveSpace, $furtherDriveSpaceMount);
    }
}
