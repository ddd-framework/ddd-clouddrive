<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Repo\DB\Outbox;

use DDD\Domain\Base\Repo\DB\DBEntity;
use DDD\Domain\Base\Repo\DB\Doctrine\DoctrineModel;
use DDD\Domain\Base\Repo\DB\Doctrine\DoctrineQueryBuilder;
use DDD\Domain\CloudDrive\Entities\Outbox\DriveOutboxEntry;

/**
 * Host rows of the drive client (no user ever reads them: written and read by the client's services and commands,
 * which run with the rights restrictions switched off).
 *
 * @method DriveOutboxEntry find(DoctrineQueryBuilder|string|int $idOrQueryBuilder, bool $useEntityRegistrCache = true, ?DoctrineModel &$loadedOrmInstance = null, bool $deferredCaching = false)
 * @method DriveOutboxEntry update(DriveOutboxEntry &$entity, int $depth = 1)
 * @property DBDriveOutboxEntryModel $ormObject
 */
class DBDriveOutboxEntry extends DBEntity
{
    public const string BASE_ENTITY_CLASS = DriveOutboxEntry::class;
    public const string BASE_ORM_MODEL = DBDriveOutboxEntryModel::class;

    public static function applyReadRightsQuery(DoctrineQueryBuilder &$queryBuilder): bool
    {
        if (!self::$applyRightsRestrictions) {
            return false;
        }
        $queryBuilder->andWhere(static::getBaseModelAlias() . '.id IS NULL');
        return true;
    }

    public static function applyUpdateRightsQuery(DoctrineQueryBuilder &$queryBuilder): bool
    {
        return static::applyReadRightsQuery($queryBuilder);
    }

    public static function applyDeleteRightsQuery(DoctrineQueryBuilder &$queryBuilder): bool
    {
        return static::applyReadRightsQuery($queryBuilder);
    }

    public static function applyCreateRightsQuery(DoctrineQueryBuilder &$queryBuilder): bool
    {
        if (!self::$applyRightsRestrictions) {
            return false;
        }
        $queryBuilder->andWhere('1 = 0');
        return true;
    }
}
