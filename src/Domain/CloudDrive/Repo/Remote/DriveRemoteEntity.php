<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Repo\Remote;

use DDD\Domain\Base\Entities\DefaultObject;
use DDD\Domain\Base\Entities\LazyLoad\LazyLoad;
use DDD\Domain\Base\Repo\RepoEntity;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceNotFoundException;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceClient;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Services\DDDService;

/**
 * A drive entity's repository in a host: the entity lives in the drive service and is read over its API (
 * {@see DriveRemoteRepo::TYPE}). A subclass names the entity class, the route that reads one entity by id
 * (`{id}` in {@see static::FIND_PATH}) and the property of the answer that carries it. Writes never go through a
 * repository: the client services call the mutating routes (with operation keys) and map their answers.
 *
 * Loading follows Core's normal path: `Entity::getRepoClassInstance()` and `#[LazyLoad]` relations land in
 * {@see self::find()} and {@see self::lazyload()}; a 404 (unknown or not readable for the current context) is null.
 */
abstract class DriveRemoteEntity extends RepoEntity
{
    /** @var string The client entity class this repository loads */
    public const string BASE_ENTITY_CLASS = '';

    /** @var string The read route of one entity, `{id}` replaced by the id; '' = the entity has no read-by-id route */
    public const string FIND_PATH = '';

    /** @var string The property of the answer that carries the entity */
    public const string RESPONSE_PROPERTY = '';

    /**
     * The entity with `$id` as the current call context may read it; null when the service answers 404
     *
     * @throws BadRequestException when the entity has no read-by-id route
     */
    public function find(int|string $id, bool $useEntityRegistryCache = true): ?DefaultObject
    {
        if (static::FIND_PATH === '') {
            throw new BadRequestException(static::BASE_ENTITY_CLASS . ' is read only through the routes of its service, not by id.');
        }
        try {
            $driveServiceResponse = static::getDriveServiceClient()->requestJson('GET', str_replace('{id}', rawurlencode((string)$id), static::FIND_PATH));
        } catch (DriveServiceNotFoundException) {
            return null;
        }
        return $driveServiceResponse->hydrate(static::RESPONSE_PROPERTY, static::BASE_ENTITY_CLASS);
    }

    /** Core's lazy load of a relation: the id from the property beside it (`driveSpaceId` for `driveSpace`) */
    public function lazyload(DefaultObject &$initiatingEntity, LazyLoad &$lazyloadAttributeInstance): ?DefaultObject
    {
        $propertyContainingId = $lazyloadAttributeInstance->getPropertyContainingId();
        $id = $propertyContainingId !== null ? ($initiatingEntity->$propertyContainingId ?? null) : null;
        if (!$id) {
            return null;
        }
        return $this->find($id, $lazyloadAttributeInstance->useCache);
    }

    public function mapToEntity(bool $useEntityRegistryCache = true): DefaultObject|null
    {
        return null;
    }

    /** @throws BadRequestException a drive entity is written through its client service, never a repository */
    protected function mapToRepository(DefaultObject &$entity, ?array $restrictToPropertyNames = null): bool
    {
        throw new BadRequestException(static::BASE_ENTITY_CLASS . ' is written through its drive service (mgamadeus/ddd-clouddrive-server), not through a repository.');
    }

    public static function getDriveServiceClient(): DriveServiceClient
    {
        /** @var DriveServiceClient $driveServiceClient */
        $driveServiceClient = DDDService::instance()->getService(DriveServiceClient::class);
        return $driveServiceClient;
    }
}
