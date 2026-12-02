<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Outbox;

use DDD\Domain\Base\Entities\ChangeHistory\ChangeHistoryTrait;
use DDD\Domain\Base\Entities\EntitySet;
use DDD\Domain\Base\Entities\LazyLoad\LazyLoadRepo;
use DDD\Domain\Base\Entities\QueryOptions\QueryOptions;
use DDD\Domain\Base\Entities\QueryOptions\QueryOptionsTrait;
use DDD\Domain\CloudDrive\Repo\DB\Outbox\DBDriveOutboxEntries;
use DDD\Domain\CloudDrive\Services\Outbox\DriveOutboxService;

/**
 * A list of {@see DriveOutboxEntry}.
 *
 * @property DriveOutboxEntry[] $elements
 * @method DriveOutboxEntry getByUniqueKey(string $uniqueKey)
 * @method DriveOutboxEntry[] getElements()
 * @method DriveOutboxEntry|null first()
 * @method static DriveOutboxService getService()
 * @phpstan-consistent-constructor
 */
#[QueryOptions]
#[LazyLoadRepo(LazyLoadRepo::DB, DBDriveOutboxEntries::class, forceDBEntityModelCreation: true)]
class DriveOutboxEntries extends EntitySet
{
    use ChangeHistoryTrait, QueryOptionsTrait;

    public const string SERVICE_NAME = DriveOutboxService::class;
}
