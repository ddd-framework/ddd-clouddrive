<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\External;

use DDD\Domain\AI\Entities\Connections\AgentConnection;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalRendition;
use DDD\Domain\CloudDrive\Entities\Outbox\DriveOutboxEntry;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveBlobsService;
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
}
