<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Integration\Core;

use DDD\Domain\CloudDrive\Entities\Contexts\DriveScopeGrant;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeBulkResult;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceForbiddenException;

/**
 * The bulk purges of the trash against the real server: G4 (trashed nodes, a live node skipped), G5 (empty the
 * trash), both refused without MANAGE.
 */
class BulkIntegrationTest extends DriveCoreIntegrationTestCase
{
    public function testTrashedNodesArePurgedAndALiveNodeIsSkipped(): void
    {
        $driveSpace = $this->createSpace('bulk');
        $driveCommitResult = $this->writeFiles($driveSpace, ['trashed.txt' => static::uniqueContent('t'), 'live.txt' => static::uniqueContent('l')]);
        $trashedNodeId = (int)$this->findCommittedFile($driveCommitResult, 'trashed.txt')->driveNodeId;
        $liveNodeId = (int)$this->findCommittedFile($driveCommitResult, 'live.txt')->driveNodeId;
        $this->trashNodes($driveSpace, [$trashedNodeId]);
        $driveNodeBulkResult = $this->asWriterOf($driveSpace, fn() => static::getDriveMaintenanceService()->purgeTrashedNodes($driveSpace, [$trashedNodeId, $liveNodeId]), DriveScopeGrant::RIGHT_MANAGE);
        $this->assertSame(1, $driveNodeBulkResult->processedCount);
        $this->assertSame(1, $driveNodeBulkResult->skipped->count());
        $this->assertSame($liveNodeId, (int)$driveNodeBulkResult->skipped->first()->driveNodeId);
    }

    public function testTheTrashIsEmptied(): void
    {
        $driveSpace = $this->createSpace('bulk');
        $driveCommitResult = $this->writeFiles($driveSpace, ['one.txt' => static::uniqueContent('1'), 'two.txt' => static::uniqueContent('2')]);
        $this->trashNodes($driveSpace, [(int)$this->findCommittedFile($driveCommitResult, 'one.txt')->driveNodeId, (int)$this->findCommittedFile($driveCommitResult, 'two.txt')->driveNodeId]);
        $driveNodeBulkResult = $this->asWriterOf($driveSpace, fn() => static::getDriveMaintenanceService()->emptyTrash($driveSpace), DriveScopeGrant::RIGHT_MANAGE);
        $this->assertSame(2, $driveNodeBulkResult->processedCount);
        $this->assertFalse($driveNodeBulkResult->hasMore);
        $this->assertSame(0, $this->asWriterOf($driveSpace, fn() => static::getDriveMaintenanceService()->emptyTrash($driveSpace), DriveScopeGrant::RIGHT_MANAGE)->processedCount);
    }

    public function testTheSkipsOfThePurgesCarryTheirReasons(): void
    {
        $driveSpace = $this->createSpace('bulk');
        $targetDriveSpace = $this->createSpace('bulk-target');
        $driveCommitResult = $this->writeFiles($driveSpace, ['live.txt' => static::uniqueContent('l'), 'held.txt' => static::uniqueContent('h')]);
        $liveNodeId = (int)$this->findCommittedFile($driveCommitResult, 'live.txt')->driveNodeId;
        $heldNodeId = (int)$this->findCommittedFile($driveCommitResult, 'held.txt')->driveNodeId;
        // step 1 of a transfer without step 2: the source node stays held by the transfer
        $this->asWriterOf($driveSpace, fn() => static::getDriveServiceClient()->requestJson('POST', '/spaces/' . $driveSpace->id . '/nodes/transfer', [], ['driveNodeIds' => [$heldNodeId], 'targetDriveSpaceId' => (int)$targetDriveSpace->id], '*'), DriveScopeGrant::RIGHT_WRITE, $targetDriveSpace);

        $purgedTrash = $this->asWriterOf($driveSpace, fn() => static::getDriveMaintenanceService()->purgeTrashedNodes($driveSpace, [$liveNodeId]), DriveScopeGrant::RIGHT_MANAGE);
        $this->assertSame([$liveNodeId], array_keys($this->findSkipReasons($purgedTrash)), 'G4: a live node is no trashed node');
        $this->assertNotSame('', $this->findSkipReasons($purgedTrash)[$liveNodeId]);

        $purgedNodes = $this->asSystem(fn() => static::getDriveMaintenanceService()->purgeNodes([$heldNodeId]));
        $this->assertSame(0, $purgedNodes->processedCount);
        $this->assertStringContainsString('transfer', $this->findSkipReasons($purgedNodes)[$heldNodeId] ?? '', 'K7: the transfer lock is the reason');
    }

    /** @return array<int, string> the reason of every skipped node, by node id */
    protected function findSkipReasons(DriveNodeBulkResult $driveNodeBulkResult): array
    {
        $skipReasons = [];
        foreach ($driveNodeBulkResult->skipped->getElements() as $driveNodeBulkSkip) {
            $skipReasons[(int)$driveNodeBulkSkip->driveNodeId] = (string)$driveNodeBulkSkip->reason;
        }
        return $skipReasons;
    }

    public function testAWriterWithoutManageIsRefused(): void
    {
        $driveSpace = $this->createSpace('bulk');
        $this->asWriterOf($driveSpace, function () use ($driveSpace): void {
            try {
                static::getDriveMaintenanceService()->emptyTrash($driveSpace);
                $this->fail('G5 without MANAGE must be refused.');
            } catch (DriveServiceForbiddenException $exception) {
                $this->assertSame(403, $exception->serviceStatus);
            }
            $this->expectException(DriveServiceForbiddenException::class);
            static::getDriveMaintenanceService()->purgeTrashedNodes($driveSpace, [1]);
        });
    }

    /** @param int[] $driveNodeIds */
    protected function trashNodes(DriveSpace $driveSpace, array $driveNodeIds): void
    {
        $this->asWriterOf($driveSpace, fn() => static::getDriveServiceClient()->requestJson('POST', '/spaces/' . $driveSpace->id . '/nodes/trash', [], ['driveNodeIds' => $driveNodeIds], '*'));
    }
}
