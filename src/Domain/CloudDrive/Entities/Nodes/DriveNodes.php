<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Nodes;

use DDD\Domain\Base\Entities\EntitySet;
use DDD\Domain\Base\Entities\LazyLoad\LazyLoadRepo;
use DDD\Domain\Base\Entities\QueryOptions\QueryOptions;
use DDD\Domain\Base\Entities\QueryOptions\QueryOptionsTrait;
use DDD\Domain\CloudDrive\Repo\Remote\DriveRemoteRepo;
use DDD\Domain\CloudDrive\Repo\Remote\Nodes\RemoteDriveNodes;
use DDD\Domain\CloudDrive\Services\DriveNodesService;

/**
 * @property DriveNode[] $elements
 * @method DriveNode|null getByUniqueKey(string $uniqueKey)
 * @method DriveNode[] getElements()
 * @method DriveNode|null first()
 * @method static DriveNodesService getService()
 */
#[QueryOptions]
#[LazyLoadRepo(DriveRemoteRepo::TYPE, RemoteDriveNodes::class, isDefault: true)]
class DriveNodes extends EntitySet
{
    use QueryOptionsTrait;

    public const string SERVICE_NAME = DriveNodesService::class;
}
