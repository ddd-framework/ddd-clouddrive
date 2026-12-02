<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Feed;

use DDD\Domain\Base\Entities\ChangeHistory\ChangeHistoryTrait;
use DDD\Domain\Base\Entities\EntitySet;
use DDD\Domain\Base\Entities\LazyLoad\LazyLoadRepo;
use DDD\Domain\Base\Entities\QueryOptions\QueryOptions;
use DDD\Domain\Base\Entities\QueryOptions\QueryOptionsTrait;
use DDD\Domain\CloudDrive\Repo\DB\Feed\DBDriveFeedConsumerCursors;
use DDD\Domain\CloudDrive\Services\Feed\DriveFeedConsumerService;

/**
 * A list of {@see DriveFeedConsumerCursor}.
 *
 * @property DriveFeedConsumerCursor[] $elements
 * @method DriveFeedConsumerCursor getByUniqueKey(string $uniqueKey)
 * @method DriveFeedConsumerCursor[] getElements()
 * @method DriveFeedConsumerCursor|null first()
 * @method static DriveFeedConsumerService getService()
 * @phpstan-consistent-constructor
 */
#[QueryOptions]
#[LazyLoadRepo(LazyLoadRepo::DB, DBDriveFeedConsumerCursors::class, forceDBEntityModelCreation: true)]
class DriveFeedConsumerCursors extends EntitySet
{
    use ChangeHistoryTrait, QueryOptionsTrait;

    public const string SERVICE_NAME = DriveFeedConsumerService::class;
}
