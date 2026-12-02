<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Repo\DB\Feed;

use DDD\Domain\Base\Repo\DB\DBEntitySet;
use DDD\Domain\Base\Repo\DB\Doctrine\DoctrineQueryBuilder;
use DDD\Domain\CloudDrive\Entities\Feed\DriveFeedConsumerCursors;

/**
 * @method DriveFeedConsumerCursors|null find(DoctrineQueryBuilder $queryBuilder = null, $useEntityRegistrCache = true)
 */
class DBDriveFeedConsumerCursors extends DBEntitySet
{
    public const string BASE_REPO_CLASS = DBDriveFeedConsumerCursor::class;
    public const string BASE_ENTITY_SET_CLASS = DriveFeedConsumerCursors::class;
}
