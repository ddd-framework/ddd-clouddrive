<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Blobs;

use DDD\Domain\Base\Entities\EntitySet;
use DDD\Domain\Base\Entities\LazyLoad\LazyLoadRepo;
use DDD\Domain\Base\Entities\QueryOptions\QueryOptions;
use DDD\Domain\Base\Entities\QueryOptions\QueryOptionsTrait;
use DDD\Domain\CloudDrive\Repo\Remote\DriveRemoteRepo;
use DDD\Domain\CloudDrive\Repo\Remote\Blobs\RemoteDriveBlobs;
use DDD\Domain\CloudDrive\Services\DriveBlobsService;

/**
 * @property DriveBlob[] $elements
 * @method DriveBlob|null getByUniqueKey(string $uniqueKey)
 * @method DriveBlob[] getElements()
 * @method DriveBlob|null first()
 * @method static DriveBlobsService getService()
 */
#[QueryOptions]
#[LazyLoadRepo(DriveRemoteRepo::TYPE, RemoteDriveBlobs::class, isDefault: true)]
class DriveBlobs extends EntitySet
{
    use QueryOptionsTrait;

    public const string SERVICE_NAME = DriveBlobsService::class;
}
