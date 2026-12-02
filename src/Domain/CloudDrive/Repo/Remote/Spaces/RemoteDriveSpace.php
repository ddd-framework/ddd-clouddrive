<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Repo\Remote\Spaces;

use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Repo\Remote\DriveRemoteEntity;

/** A space read over B2 `GET /spaces/{id}` under the current call context */
class RemoteDriveSpace extends DriveRemoteEntity
{
    public const string BASE_ENTITY_CLASS = DriveSpace::class;
    public const string FIND_PATH = '/spaces/{id}';
    public const string RESPONSE_PROPERTY = 'driveSpace';
}
