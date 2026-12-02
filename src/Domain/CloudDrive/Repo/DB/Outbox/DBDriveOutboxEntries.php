<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Repo\DB\Outbox;

use DDD\Domain\Base\Repo\DB\DBEntitySet;
use DDD\Domain\Base\Repo\DB\Doctrine\DoctrineQueryBuilder;
use DDD\Domain\CloudDrive\Entities\Outbox\DriveOutboxEntries;

/**
 * @method DriveOutboxEntries|null find(DoctrineQueryBuilder $queryBuilder = null, $useEntityRegistrCache = true)
 */
class DBDriveOutboxEntries extends DBEntitySet
{
    public const string BASE_REPO_CLASS = DBDriveOutboxEntry::class;
    public const string BASE_ENTITY_SET_CLASS = DriveOutboxEntries::class;
}
