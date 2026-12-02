<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Repo\Remote\WorkingCopies;

use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveWorkingCopyEntries;
use DDD\Domain\CloudDrive\Repo\Remote\DriveRemoteEntitySet;

/** DriveWorkingCopyEntries come from the list routes of the drive service through the client services, never from a repository query */
class RemoteDriveWorkingCopyEntries extends DriveRemoteEntitySet
{
    public const string BASE_ENTITY_SET_CLASS = DriveWorkingCopyEntries::class;
}
