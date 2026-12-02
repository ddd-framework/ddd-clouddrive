<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Repo\Remote\Changes;

use DDD\Domain\CloudDrive\Entities\Changes\DriveChangeEvents;
use DDD\Domain\CloudDrive\Repo\Remote\DriveRemoteEntitySet;

/** DriveChangeEvents come from the list routes of the drive service through the client services, never from a repository query */
class RemoteDriveChangeEvents extends DriveRemoteEntitySet
{
    public const string BASE_ENTITY_SET_CLASS = DriveChangeEvents::class;
}
