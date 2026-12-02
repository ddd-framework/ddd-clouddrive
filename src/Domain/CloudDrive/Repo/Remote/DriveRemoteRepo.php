<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Repo\Remote;

/**
 * The repository type of the drive's entities in a host: they live in the drive service (`mgamadeus/ddd-clouddrive-server`)
 * and are loaded over its HTTP API. The value equals Core's `LazyLoadRepo::REMOTE` (Core
 * 3.53.0): until the host pins that version, the entities name this constant, which the framework treats like any repo
 * type outside `LazyLoadRepo::DATABASE_REPOS` (no Doctrine model, no foreign key to the entity). With Core 3.53.0 in the
 * lock this constant points at `LazyLoadRepo::REMOTE` and nothing else changes.
 */
class DriveRemoteRepo
{
    /** @var string Equals `\DDD\Domain\Base\Entities\LazyLoad\LazyLoadRepo::REMOTE` of Core 3.53.0 */
    public const string TYPE = 'REMOTE';
}
