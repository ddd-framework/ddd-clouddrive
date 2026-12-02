<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Repo\Remote\Spaces;

use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpaces;
use DDD\Domain\CloudDrive\Repo\Remote\DriveRemoteEntitySet;

class RemoteDriveSpaces extends DriveRemoteEntitySet
{
    public const string BASE_ENTITY_SET_CLASS = DriveSpaces::class;
}
