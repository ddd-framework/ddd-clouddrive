<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Repo\DB\Feed;

use DDD\Domain\Base\Repo\DB\DBEntity;
use DDD\Domain\Base\Repo\DB\Doctrine\DoctrineModel;
use DDD\Domain\Base\Repo\DB\Doctrine\DoctrineQueryBuilder;
use DDD\Domain\CloudDrive\Entities\Feed\DriveFeedConsumerCursor;

/**
 * Host rows of the drive client (no user ever reads them: written and read by the client's services and commands,
 * which run with the rights restrictions switched off).
 *
 * @method DriveFeedConsumerCursor find(DoctrineQueryBuilder|string|int $idOrQueryBuilder, bool $useEntityRegistrCache = true, ?DoctrineModel &$loadedOrmInstance = null, bool $deferredCaching = false)
 * @method DriveFeedConsumerCursor update(DriveFeedConsumerCursor &$entity, int $depth = 1)
 * @property DBDriveFeedConsumerCursorModel $ormObject
 */
class DBDriveFeedConsumerCursor extends DBEntity
{
    public const string BASE_ENTITY_CLASS = DriveFeedConsumerCursor::class;
    public const string BASE_ORM_MODEL = DBDriveFeedConsumerCursorModel::class;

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
