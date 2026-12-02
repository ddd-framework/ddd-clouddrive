<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Repo\Remote\Versions;

use DDD\Domain\Base\Entities\DefaultObject;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileVersion;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileVersionStates;
use DDD\Domain\CloudDrive\Repo\Remote\DriveRemoteEntity;

/**
 * A version read over D5 `POST /versions/query` (versions by id across nodes and spaces): a version of a space the
 * current call context cannot read is left out of the answer, so it is null here.
 */
class RemoteDriveFileVersion extends DriveRemoteEntity
{
    public const string BASE_ENTITY_CLASS = DriveFileVersion::class;

    public function find(int|string $id, bool $useEntityRegistryCache = true): ?DefaultObject
    {
        $driveServiceResponse = static::getDriveServiceClient()->requestJson('POST', '/versions/query', [], ['driveFileVersionIds' => [(int)$id]]);
        $driveFileVersionStates = $driveServiceResponse->hydrate('items', DriveFileVersionStates::class);
        foreach ($driveFileVersionStates?->getElements() ?? [] as $driveFileVersionState) {
            $driveFileVersion = $driveFileVersionState->driveFileVersion ?? null;
            if ($driveFileVersion instanceof DriveFileVersion && (int)$driveFileVersion->id === (int)$id) {
                return $driveFileVersion;
            }
        }
        return null;
    }
}
