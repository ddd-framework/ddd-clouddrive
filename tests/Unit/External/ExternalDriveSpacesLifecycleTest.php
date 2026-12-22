<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\External;

use DDD\Domain\AI\Entities\Connections\AgentConnection;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalRendition;
use DDD\Domain\CloudDrive\Entities\Outbox\DriveOutboxEntry;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveBlobsService;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveSpacesService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\External\ExternalDriveAdminTestCase;

/**
 * The life of a connected drive's spaces in the host: a new root gets its space by K1 under the key
 * `external:<agentConnectionId>:<rootItemId>` and its binding in a host transaction; a revoke deletes binding, mirror
 * items and renditions in one host transaction and puts the erase of the space (K8) into the outbox in that same
 * transaction. No database, no server: the stage of the external drive tests.
 */
class ExternalDriveSpacesLifecycleTest extends ExternalDriveAdminTestCase
{
    public function testANewRootGetsItsSpaceByKeyAndItsBindingInAHostTransaction(): void
    {
        $agentConnection = $this->agentConnectionsService->connectionsById[41];
        $agentConnection->scopeBoundaries = $this->buildFolderBoundaries('root-a', 'root-b', 'root-c', 'clients');
        $transactionsBefore = $this->hostTransactionsService->transactionCount;
        $spaceCountBefore = count($this->driveService->spacesById);

        $driveSpaces = $this->externalDriveSpacesService->syncSpacesOfConnection($agentConnection);
        $newSpaceCount = count($this->driveService->spacesById) - $spaceCountBefore;

        $newSpace = null;
        foreach ($this->driveService->spacesById as $driveSpace) {
            if (($driveSpace->spaceKey ?? null) === ExternalDriveBlobsService::buildSpaceKey(41, 'clients')) {
                $newSpace = $driveSpace;
            }
        }
        self::assertInstanceOf(DriveSpace::class, $newSpace, 'K1 under the key of connection and root');
        self::assertSame('external:41:clients', $newSpace->spaceKey);
        self::assertTrue($newSpace->isExternal());
        self::assertSame(41, $this->externalDriveSpacesService->findBindingOfSpace((int)$newSpace->id)?->agentConnectionId);
        self::assertSame('clients', $this->externalDriveSpacesService->findBindingOfSpace((int)$newSpace->id)->externalRootItemId);
        self::assertGreaterThan(0, $newSpaceCount);
        self::assertSame($transactionsBefore + $newSpaceCount, $this->hostTransactionsService->transactionCount, 'each binding in a host transaction');
        self::assertCount(count($this->externalDriveSpacesService->findBindingsOfConnection(41)), $driveSpaces);

        // idempotent: the key answers the same space, no second binding
        $spaceCount = count($this->driveService->spacesById);
        $this->externalDriveSpacesService->syncSpacesOfConnection($agentConnection);
        self::assertCount($spaceCount, $this->driveService->spacesById);
        self::assertCount($driveSpaces->count(), $this->externalDriveSpacesService->findBindingsOfConnection(41));
        self::assertSame([], $this->driveOutboxService->entriesById);
    }

    public function testARevokeDeletesTheMirrorAndPutsTheEraseIntoTheOutboxInOneTransaction(): void
    {
        $notes = $this->findListItem($this->listRoot(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID), 'Notes.txt');
        $this->externalDriveAdminService->createContentGrant($notes->id, self::MEMBER_ACCOUNT_ID);
        $notesItem = $this->mirrorItem(self::SPACE_REPORTS, 'file-notes');
        // a view of a connected drive's file keeps its bytes under the unscanned view format (the default setting)
        self::assertNotNull($this->externalDriveContentService->findRendition($notesItem, DriveExternalRendition::buildUnscannedViewFormat(DriveExternalRendition::FORMAT_ORIGINAL)));
        self::assertNotSame([], $this->externalDriveContentService->renditionsById);
        $transactionsBefore = $this->hostTransactionsService->transactionCount;

        $agentConnection = $this->agentConnectionsService->connectionsById[41];
        $agentConnection->status = AgentConnection::STATUS_REVOKED;
        self::assertCount(0, $this->externalDriveSpacesService->syncSpacesOfConnection($agentConnection));

        self::assertCount(0, $this->externalDriveSpacesService->findBindingsOfConnection(41), 'the bindings went');
        self::assertNotNull($this->externalDriveSpacesService->findBindingOfSpace(self::SPACE_MARKETING), 'another connection is untouched');
        foreach ($this->externalDriveContentService->itemsById as $driveExternalItem) {
            self::assertNotContains((int)$driveExternalItem->driveSpaceId, [self::SPACE_REPORTS, self::SPACE_TEAM_B, self::SPACE_TEAM_C], 'no mirror item of a revoked space stays');
        }
        self::assertSame([], $this->externalDriveContentService->renditionsById, 'no rendition stays');
        self::assertSame($transactionsBefore + 3, $this->hostTransactionsService->transactionCount, 'one host transaction per revoked space');

        $eraseEntries = [];
        foreach ($this->driveOutboxService->entriesById as $driveOutboxEntry) {
            $eraseEntries[(string)$driveOutboxEntry->operationKey] = $driveOutboxEntry;
        }
        ksort($eraseEntries);
        self::assertSame(['outbox-erase-space-101', 'outbox-erase-space-102', 'outbox-erase-space-104'], array_keys($eraseEntries));
        $eraseEntry = $eraseEntries['outbox-erase-space-101'];
        self::assertSame('POST', $eraseEntry->method);
        self::assertSame('/system/spaces/101/erase', $eraseEntry->path);
        self::assertSame('system:' . ExternalDriveBlobsService::SYSTEM_JOB, $eraseEntry->principalKey);
        self::assertSame(DriveOutboxEntry::STATE_PENDING, $eraseEntry->state);
        self::assertArrayHasKey(self::SPACE_REPORTS, $this->driveService->spacesById, 'the space itself is erased by the service, through the outbox');

        // repeated (a second sync, a crash before the outbox sent): nothing twice
        $this->externalDriveSpacesService->syncSpacesOfConnection($agentConnection);
        self::assertCount(3, $this->driveOutboxService->entriesById);
    }

    public function testAMirrorErasedInTheServiceIsDeletedOnTheNextSync(): void
    {
        unset($this->driveService->spacesById[self::SPACE_TEAM_C]);
        $this->externalDriveSpacesService->syncSpacesOfConnection($this->agentConnectionsService->connectionsById[41]);
        self::assertNull($this->externalDriveSpacesService->findBindingOfSpace(self::SPACE_TEAM_C));
        self::assertContains(self::SPACE_TEAM_C, $this->externalDriveSpacesService->deletedMirrorSpaceIds);
        self::assertSame([], $this->driveOutboxService->entriesById, 'nothing to erase in the service');
    }

    public function testAnEraseNamesTheKeyItsSpaceMustCarry(): void
    {
        $agentConnection = $this->agentConnectionsService->connectionsById[41];
        $agentConnection->status = AgentConnection::STATUS_REVOKED;
        $this->externalDriveSpacesService->syncSpacesOfConnection($agentConnection);

        $eraseBodiesByOperationKey = [];
        foreach ($this->driveOutboxService->entriesById as $driveOutboxEntry) {
            $eraseBodiesByOperationKey[(string)$driveOutboxEntry->operationKey] = json_decode((string)$driveOutboxEntry->body, true);
        }
        self::assertSame(['expectedSpaceKey' => 'external:41:root-a'], $eraseBodiesByOperationKey['outbox-erase-space-101'] ?? null);
    }

    public function testABindingWhoseIdNowNamesAnotherSpaceNeverErasesOrRenamesIt(): void
    {
        // the service's ids were given anew: 101 is now the own drive of an agent space
        $foreignSpace = $this->driveService->addSpace(self::SPACE_REPORTS, 'Own drive of agent space 20786', DriveSpace::OWN_DRIVE_SPACE_KIND, 'agentSpace:20786');
        $agentConnection = $this->agentConnectionsService->connectionsById[41];
        $agentConnection->status = AgentConnection::STATUS_REVOKED;

        $this->externalDriveSpacesService->syncSpacesOfConnection($agentConnection);

        $eraseKeys = [];
        foreach ($this->driveOutboxService->entriesById as $driveOutboxEntry) {
            $eraseKeys[] = (string)$driveOutboxEntry->operationKey;
        }
        sort($eraseKeys);
        self::assertSame(['outbox-erase-space-102', 'outbox-erase-space-104'], $eraseKeys, 'no erase of the foreign space');
        self::assertNull($this->externalDriveSpacesService->findBindingOfSpace(self::SPACE_REPORTS), 'the stale binding and its mirror go');
        self::assertContains(self::SPACE_REPORTS, $this->externalDriveSpacesService->deletedMirrorSpaceIds);
        self::assertSame('Own drive of agent space 20786', $this->driveService->spacesById[self::SPACE_REPORTS]->title);
        self::assertSame($foreignSpace, $this->driveService->spacesById[self::SPACE_REPORTS]);
    }

    public function testAStaleBindingOfAUsableConnectionGetsItsOwnSpaceAgain(): void
    {
        $this->driveService->addSpace(self::SPACE_REPORTS, 'Own drive of agent space 20786', DriveSpace::OWN_DRIVE_SPACE_KIND, 'agentSpace:20786');
        $agentConnection = $this->agentConnectionsService->connectionsById[41];

        $driveSpaces = $this->externalDriveSpacesService->syncSpacesOfConnection($agentConnection);

        self::assertSame('Own drive of agent space 20786', $this->driveService->spacesById[self::SPACE_REPORTS]->title, 'never renamed');
        self::assertNull($this->externalDriveSpacesService->findBindingOfSpace(self::SPACE_REPORTS));
        $rootASpace = null;
        foreach ($driveSpaces->getElements() as $driveSpace) {
            if ($driveSpace->spaceKey === 'external:41:root-a') {
                $rootASpace = $driveSpace;
            }
        }
        self::assertInstanceOf(DriveSpace::class, $rootASpace, 'the root gets its own space by key');
        self::assertNotSame(self::SPACE_REPORTS, (int)$rootASpace->id);
        self::assertSame('root-a', $this->externalDriveSpacesService->findBindingOfSpace((int)$rootASpace->id)?->externalRootItemId);
        self::assertSame([], $this->driveOutboxService->entriesById, 'nothing erased');
    }

    public function testAnExternalSpaceOfAnotherConnectionUnderTheIdIsNotTheBindingsSpace(): void
    {
        // the id now names an EXTERNAL space of another connection: same kind, other key
        $this->driveService->addSpace(self::SPACE_REPORTS, 'Other connection', DriveSpace::EXTERNAL_SPACE_KIND, 'external:99:elsewhere');
        $binding = $this->externalDriveSpacesService->findBindingOfSpace(self::SPACE_REPORTS);
        self::assertNotNull($binding);
        self::assertFalse(ExternalDriveSpacesService::isSpaceOfBinding($this->driveService->spacesById[self::SPACE_REPORTS], $binding));
        self::assertNull($this->externalDriveSpacesService->findBindingOfDriveSpace($this->driveService->spacesById[self::SPACE_REPORTS]));

        $agentConnection = $this->agentConnectionsService->connectionsById[41];
        $agentConnection->status = AgentConnection::STATUS_REVOKED;
        $this->externalDriveSpacesService->syncSpacesOfConnection($agentConnection);
        self::assertArrayNotHasKey('outbox-erase-space-101', array_flip(array_map(static fn ($entry): string => (string)$entry->operationKey, $this->driveOutboxService->entriesById)));
    }

    public function testASpaceWithoutAKeyCountsByItsKindAlone(): void
    {
        $this->driveService->addSpace(self::SPACE_REPORTS, 'Team drive · Reports', DriveSpace::EXTERNAL_SPACE_KIND, null);
        $binding = $this->externalDriveSpacesService->findBindingOfSpace(self::SPACE_REPORTS);
        self::assertTrue(ExternalDriveSpacesService::isSpaceOfBinding($this->driveService->spacesById[self::SPACE_REPORTS], $binding), 'an older service sends no key');
    }

    public function testANewSpaceWhoseIdAStaleBindingHoldsIsBoundToItsOwnRoot(): void
    {
        // a binding of a connection gone long ago still names the id the service gives a new space of connection 41
        $this->driveService->nextSpaceId = 800;
        $this->externalDriveSpacesService->addBinding(800, 99, 'gone');
        $agentConnection = $this->agentConnectionsService->connectionsById[41];
        $agentConnection->scopeBoundaries = $this->buildFolderBoundaries('root-a', 'root-b', 'root-c', 'clients');

        $this->externalDriveSpacesService->syncSpacesOfConnection($agentConnection);

        // the first new root of connection 41 got the id 800: bound to it, the stale binding replaced
        $binding = $this->externalDriveSpacesService->findBindingOfSpace(800);
        self::assertSame(41, (int)$binding?->agentConnectionId);
        self::assertNotSame('gone', $binding->externalRootItemId);
        self::assertSame('external:41:' . $binding->externalRootItemId, $this->driveService->spacesById[800]->spaceKey);
        self::assertContains(800, $this->externalDriveSpacesService->deletedMirrorSpaceIds, 'the stale binding\'s host rows went first');
    }
}
