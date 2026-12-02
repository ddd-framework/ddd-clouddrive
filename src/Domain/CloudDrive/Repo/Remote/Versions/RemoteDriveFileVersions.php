<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Repo\Remote\Versions;

use DDD\Domain\CloudDrive\Entities\Versions\DriveFileVersions;
use DDD\Domain\CloudDrive\Repo\Remote\DriveRemoteEntitySet;

/** DriveFileVersions come from the list routes of the drive service through the client services, never from a repository query */
class RemoteDriveFileVersions extends DriveRemoteEntitySet
{
    public const string BASE_ENTITY_SET_CLASS = DriveFileVersions::class;
}
