<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Repo\Remote\Activities;

use DDD\Domain\CloudDrive\Entities\Activities\DriveActivityEvents;
use DDD\Domain\CloudDrive\Repo\Remote\DriveRemoteEntitySet;

/** DriveActivityEvents come from the list routes of the drive service through the client services, never from a repository query */
class RemoteDriveActivityEvents extends DriveRemoteEntitySet
{
    public const string BASE_ENTITY_SET_CLASS = DriveActivityEvents::class;
}
