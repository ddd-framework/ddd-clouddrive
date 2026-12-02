<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Repo\Remote;

use DDD\Domain\Base\Entities\DefaultObject;
use DDD\Domain\Base\Entities\LazyLoad\LazyLoad;
use DDD\Domain\Base\Repo\RepoEntity;
use DDD\Infrastructure\Exceptions\BadRequestException;

/**
 * The repository of a drive entity set in a host: sets come from the list routes of the drive service
 * through the client services, never from a repository query. A lazy-loaded set property stays empty (null).
 */
abstract class DriveRemoteEntitySet extends RepoEntity
{
    /** @var string The client entity set class */
    public const string BASE_ENTITY_SET_CLASS = '';

    public function lazyload(DefaultObject &$initiatingEntity, LazyLoad &$lazyloadAttributeInstance): ?DefaultObject
    {
        return null;
    }

    public function mapToEntity(bool $useEntityRegistryCache = true): DefaultObject|null
    {
        return null;
    }

    /** @throws BadRequestException */
    protected function mapToRepository(DefaultObject &$entity, ?array $restrictToPropertyNames = null): bool
    {
        throw new BadRequestException(static::BASE_ENTITY_SET_CLASS . ' is written through its drive service, not through a repository.');
    }
}
