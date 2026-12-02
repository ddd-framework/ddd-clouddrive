<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Repo\Remote\WorkingCopies;

use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveWorkingCopies;
use DDD\Domain\CloudDrive\Repo\Remote\DriveRemoteEntitySet;

/** DriveWorkingCopies come from the list routes of the drive service through the client services, never from a repository query */
class RemoteDriveWorkingCopies extends DriveRemoteEntitySet
{
    public const string BASE_ENTITY_SET_CLASS = DriveWorkingCopies::class;
}
