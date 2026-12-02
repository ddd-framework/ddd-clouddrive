<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\External\Fakes;

use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\DriveNodeLifecycleListenersService;

/** The purge port of the test: records which nodes of which space were handed on */
class RecordingNodeLifecycleListenersService extends DriveNodeLifecycleListenersService
{
    /** @var string[] `<space id> <space key or -> <node ids comma-separated>` */
    public array $purgedNodeCalls = [];

    public function notifyNodesPurged(DriveSpace $driveSpace, array $driveNodeIds): void
    {
        $this->purgedNodeCalls[] = (int)$driveSpace->id . ' ' . ($driveSpace->spaceKey ?? '-') . ' ' . implode(',', $driveNodeIds);
    }
}
