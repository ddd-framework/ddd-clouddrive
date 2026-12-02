<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Core;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\DriveMaintenanceService;
use DDD\Infrastructure\Base\DateTime\DateTime;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Services\DDDService;

/**
 * The maintenance client without a server: the routes of G4, G5, K6, K7, K8, ids cleaned before a call, a skipped
 * single purge as an exception.
 */
class MaintenanceServiceTest extends DriveClientServicesTestCase
{
    public function testThePurgesAndTheEraseCallTheirRoutes(): void
    {
        $driveSpace = new DriveSpace();
        $driveSpace->id = 8;
        $this->queueJson(
            '{"result":{"processedCount":2,"fileCount":2,"skipped":{"elements":[]},"hasMore":false}}',
            '{"result":{"processedCount":1,"fileCount":1,"skipped":{"elements":[]},"hasMore":true}}',
            '{"result":{"processedCount":1,"fileCount":1,"skipped":{"elements":[]},"hasMore":false}}',
            '{"driveSpaceId":8,"driveNodeIds":[1,2],"resultLines":["2 nodes","3 objects"]}'
        );
        $driveMaintenanceService = static::getDriveMaintenanceService();
        $purgedTrash = $this->asSystem(fn() => $driveMaintenanceService->purgeTrashedNodes($driveSpace, [3, '3', 4, 0]));
        $emptiedTrash = $this->asSystem(fn() => $driveMaintenanceService->emptyTrash($driveSpace));
        $purgedNodes = $this->asSystem(fn() => $driveMaintenanceService->purgeNodes([9]));
        $resultLines = $this->asSystem(fn() => $driveMaintenanceService->eraseSpace($driveSpace));

        $this->assertSame('/api/drive/spaces/8/nodes/purge', $this->findRequestPath(0));
        $this->assertSame(['driveNodeIds' => [3, 4]], $this->findRequestBody(0));
        $this->assertSame(2, $purgedTrash->processedCount);
        $this->assertSame('/api/drive/spaces/8/trash/empty', $this->findRequestPath(1));
        $this->assertTrue($emptiedTrash->hasMore);
        $this->assertSame('/api/drive/system/nodes/purge', $this->findRequestPath(2));
        $this->assertSame(1, $purgedNodes->processedCount);
        $this->assertSame('/api/drive/system/spaces/8/erase', $this->findRequestPath(3));
        $this->assertSame(['2 nodes', '3 objects'], $resultLines);
        foreach ($this->requests as $request) {
            $this->assertArrayHasKey('x-drive-operation-key', $request['headers']);
        }
    }

    public function testEveryPurgeHandsTheSkipsWithTheirReasonsOn(): void
    {
        $driveSpace = new DriveSpace();
        $driveSpace->id = 8;
        $skipped = '{"elements":[{"driveNodeId":5,"reason":"holds a live node that is not in the trash: move it out first"},{"driveNodeId":6,"reason":"held by a transfer until it is finalized"}]}';
        $this->queueJson(
            '{"result":{"processedCount":0,"skipped":' . $skipped . '}}',
            '{"result":{"processedCount":0,"skipped":' . $skipped . ',"hasMore":false}}',
            '{"result":{"processedCount":0,"skipped":' . $skipped . '}}'
        );
        $driveMaintenanceService = static::getDriveMaintenanceService();
        foreach ([
            'G4' => $this->asSystem(fn() => $driveMaintenanceService->purgeTrashedNodes($driveSpace, [5, 6])),
            'G5' => $this->asSystem(fn() => $driveMaintenanceService->emptyTrash($driveSpace)),
            'K7' => $this->asSystem(fn() => $driveMaintenanceService->purgeNodes([5, 6])),
        ] as $route => $driveNodeBulkResult) {
            $reasons = [];
            foreach ($driveNodeBulkResult->skipped->getElements() as $driveNodeBulkSkip) {
                $reasons[(int)$driveNodeBulkSkip->driveNodeId] = $driveNodeBulkSkip->reason;
            }
            $this->assertSame([5 => 'holds a live node that is not in the trash: move it out first', 6 => 'held by a transfer until it is finalized'], $reasons, $route);
        }
    }

    public function testAPurgeOfNoNodeSendsNothingAndASkippedSinglePurgeThrows(): void
    {
        $this->assertSame(0, static::getDriveMaintenanceService()->purgeNodes([0, -1])->processedCount);
        $this->assertSame([], $this->requests);
        $this->queueJson('{"result":{"processedCount":0,"skipped":{"elements":[{"driveNodeId":5,"reason":"held by transfer 3"}]}}}');
        $driveNode = new DriveNode();
        $driveNode->id = 5;
        $this->expectException(BadRequestException::class);
        $this->expectExceptionMessage('held by transfer 3');
        $this->asSystem(fn() => static::getDriveMaintenanceService()->purgeNode($driveNode));
    }

    public function testExpiringNodesAreQueriedByDate(): void
    {
        $this->queueJson('{"driveNodes":{"elements":[{"id":41,"driveSpaceId":2,"name":"copy.pdf"}]},"items":{"elements":[]}}');
        $driveNodes = $this->asSystem(fn() => static::getDriveMaintenanceService()->findNodesExpiringBefore(DateTime::fromString('2026-12-01 10:00:00'), 50));
        $this->assertSame('/api/drive/system/nodes/query', $this->findRequestPath(0));
        $this->assertSame(50, $this->findRequestBody(0)['limit']);
        $this->assertStringStartsWith('2026-12-01T10:00:00', $this->findRequestBody(0)['expiresBefore']);
        $this->assertSame(41, (int)$driveNodes->first()->id);
    }

    public static function getDriveMaintenanceService(): DriveMaintenanceService
    {
        /** @var DriveMaintenanceService $driveMaintenanceService */
        $driveMaintenanceService = DDDService::instance()->getService(DriveMaintenanceService::class);
        return $driveMaintenanceService;
    }
}
