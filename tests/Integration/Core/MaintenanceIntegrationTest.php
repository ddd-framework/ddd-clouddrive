<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Integration\Core;

use DDD\Domain\CloudDrive\Entities\Contexts\DriveScopeGrant;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceForbiddenException;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceNotFoundException;
use DDD\Infrastructure\Base\DateTime\DateTime;

/**
 * The SYSTEM maintenance routes against the real server: K6 (expiring nodes), K7 (purge without trash), K8 (erase), and
 * 403 `SYSTEM_ONLY` for a USER on K5-K8 and L1.
 */
class MaintenanceIntegrationTest extends DriveCoreIntegrationTestCase
{
    public function testASystemPurgeDeletesALiveNodeForGood(): void
    {
        $driveSpace = $this->createSpace('maint');
        $driveCommitResult = $this->writeFiles($driveSpace, ['gone.txt' => static::uniqueContent('gone'), 'stays.txt' => static::uniqueContent('stays')]);
        $driveNode = new DriveNode();
        $driveNode->id = (int)$this->findCommittedFile($driveCommitResult, 'gone.txt')->driveNodeId;
        $this->asSystem(fn() => static::getDriveMaintenanceService()->purgeNode($driveNode));
        $this->asWriterOf($driveSpace, function () use ($driveSpace): void {
            $driveWorkingCopiesService = static::getDriveWorkingCopiesService();
            $baseMap = $driveWorkingCopiesService->buildBaseMap($driveWorkingCopiesService->findOrCreateWorkingCopy($driveSpace, 'check'));
            $this->assertNull($baseMap->findByPath('gone.txt'));
            $this->assertNotNull($baseMap->findByPath('stays.txt'));
        });
        $this->assertSame(1, $this->asSystem(fn() => static::getDriveMaintenanceService()->purgeNodes([(int)$driveNode->id]))->skipped->count(), 'A purged node is skipped the second time.');
    }

    public function testExpiringNodesAreQueriedAsSystem(): void
    {
        $driveNodes = $this->asSystem(fn() => static::getDriveMaintenanceService()->findNodesExpiringBefore(DateTime::fromTimestamp(time() - 86400 * 3650), 10));
        $this->assertSame(0, $driveNodes->count(), 'No node expired ten years ago.');
    }

    public function testASpaceIsErased(): void
    {
        $driveSpace = $this->createSpace('erase');
        $this->writeFiles($driveSpace, ['a.txt' => static::uniqueContent('a')]);
        $resultLines = $this->asSystem(fn() => static::getDriveMaintenanceService()->eraseSpace($driveSpace));
        $this->assertNotSame([], $resultLines);
        $this->asWriterOf($driveSpace, function () use ($driveSpace): void {
            $this->expectException(DriveServiceNotFoundException::class);
            static::getDriveWorkingCopiesService()->findOrCreateWorkingCopy($driveSpace, 'after-erase');
        });
    }

    public function testAUserIsRefusedOnTheSystemRoutes(): void
    {
        $driveSpace = $this->createSpace('maint');
        $this->asUser('account:9001', [static::buildScopeKey($driveSpace)], [DriveScopeGrant::RIGHT_MANAGE], function () use ($driveSpace): void {
            $driveMaintenanceService = static::getDriveMaintenanceService();
            $driveNode = new DriveNode();
            $driveNode->id = 1;
            foreach ([
                'K5' => fn() => static::getDriveServiceClient()->requestJson('POST', '/system/spaces/query', [], ['driveSpaceIds' => [(int)$driveSpace->id]]),
                'K6' => fn() => $driveMaintenanceService->findNodesExpiringBefore(DateTime::fromTimestamp(time())),
                'K7' => fn() => $driveMaintenanceService->purgeNode($driveNode),
                'K8' => fn() => $driveMaintenanceService->eraseSpace($driveSpace),
                'L1' => fn() => static::getDriveServiceClient()->requestJson('GET', '/system/status'),
            ] as $routeName => $call) {
                try {
                    $call();
                    $this->fail(sprintf('%s as USER must answer 403 SYSTEM_ONLY.', $routeName));
                } catch (DriveServiceForbiddenException $exception) {
                    $this->assertSame('SYSTEM_ONLY', $exception->reasonCode, $routeName);
                }
            }
        });
    }
}
