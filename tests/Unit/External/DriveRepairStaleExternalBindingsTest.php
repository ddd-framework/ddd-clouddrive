<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\External;

use DDD\Domain\AI\Entities\Connections\AgentConnection;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Tests\CloudDrive\Domain\CloudDrive\External\ExternalDriveAdminTestCase;
use DDD\Tests\CloudDrive\Unit\External\Fakes\FakeDriveRepairStaleExternalBindings;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * `app:clouddrive:external:repair-stale-bindings`: a connection whose binding names a space that is not its own is
 * synced (the stale binding goes, the root gets its own space again); --dryRun lists it and writes nothing; a
 * connection without a stale binding is left alone.
 */
class DriveRepairStaleExternalBindingsTest extends ExternalDriveAdminTestCase
{
    public function testADryRunListsTheStaleBindingAndWritesNothing(): void
    {
        $this->driveService->addSpace(self::SPACE_REPORTS, 'Own drive of agent space 20786', DriveSpace::OWN_DRIVE_SPACE_KIND, 'agentSpace:20786');
        $commandTester = new CommandTester(new FakeDriveRepairStaleExternalBindings($this->externalDriveSpacesService, $this->agentConnectionsService));

        self::assertSame(Command::SUCCESS, $commandTester->execute(['--dryRun' => true]));

        self::assertStringContainsString(self::SPACE_REPORTS . ' → root-a', $commandTester->getDisplay());
        self::assertStringContainsString('would sync', $commandTester->getDisplay());
        self::assertNotNull($this->externalDriveSpacesService->findBindingOfSpace(self::SPACE_REPORTS), 'nothing written');
        self::assertSame([], $this->externalDriveSpacesService->deletedMirrorSpaceIds);
    }

    public function testARunSyncsOnlyTheConnectionWithAStaleBinding(): void
    {
        $this->driveService->addSpace(self::SPACE_REPORTS, 'Own drive of agent space 20786', DriveSpace::OWN_DRIVE_SPACE_KIND, 'agentSpace:20786');
        $commandTester = new CommandTester(new FakeDriveRepairStaleExternalBindings($this->externalDriveSpacesService, $this->agentConnectionsService));

        self::assertSame(Command::SUCCESS, $commandTester->execute([]));

        self::assertStringContainsString('synced', $commandTester->getDisplay());
        self::assertNull($this->externalDriveSpacesService->findBindingOfSpace(self::SPACE_REPORTS), 'the stale binding went');
        self::assertSame(0, $this->externalDriveSpacesService->findStaleBindingsOfConnection(41)->count());
        self::assertSame('Own drive of agent space 20786', $this->driveService->spacesById[self::SPACE_REPORTS]->title, 'the foreign space untouched');
        self::assertSame([], $this->driveOutboxService->entriesById, 'nothing erased');
        self::assertNotNull($this->externalDriveSpacesService->findBindingOfSpace(self::SPACE_MARKETING), 'connection 42 had nothing stale');
    }

    public function testARevokedConnectionLosesOnlyTheHostRowsOfItsStaleBinding(): void
    {
        $this->driveService->addSpace(self::SPACE_REPORTS, 'Own drive of agent space 20786', DriveSpace::OWN_DRIVE_SPACE_KIND, 'agentSpace:20786');
        $this->agentConnectionsService->connectionsById[41]->status = AgentConnection::STATUS_REVOKED;
        $commandTester = new CommandTester(new FakeDriveRepairStaleExternalBindings($this->externalDriveSpacesService, $this->agentConnectionsService));

        self::assertSame(Command::SUCCESS, $commandTester->execute(['--connection' => '41']));

        self::assertStringContainsString('stale host rows deleted', $commandTester->getDisplay());
        self::assertNull($this->externalDriveSpacesService->findBindingOfSpace(self::SPACE_REPORTS));
        self::assertNotNull($this->externalDriveSpacesService->findBindingOfSpace(self::SPACE_TEAM_B), 'its own spaces are left to the revoke');
        self::assertSame([], $this->driveOutboxService->entriesById, 'nothing erased');
    }

    public function testAConnectionThatIsNoIdIsRefused(): void
    {
        $commandTester = new CommandTester(new FakeDriveRepairStaleExternalBindings($this->externalDriveSpacesService, $this->agentConnectionsService));

        self::assertSame(Command::INVALID, $commandTester->execute(['--connection' => 'abc']));
        self::assertSame([], $this->externalDriveSpacesService->deletedMirrorSpaceIds);
    }
}
