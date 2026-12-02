<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Repo\Remote\Nodes;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodes;
use DDD\Domain\CloudDrive\Repo\Remote\DriveRemoteEntitySet;

/** DriveNodes come from the list routes of the drive service through the client services, never from a repository query */
class RemoteDriveNodes extends DriveRemoteEntitySet
{
    public const string BASE_ENTITY_SET_CLASS = DriveNodes::class;
}
