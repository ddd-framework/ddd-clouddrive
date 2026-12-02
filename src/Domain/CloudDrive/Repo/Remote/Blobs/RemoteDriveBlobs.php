<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Repo\Remote\Blobs;

use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlobs;
use DDD\Domain\CloudDrive\Repo\Remote\DriveRemoteEntitySet;

/** DriveBlobs come from the list routes of the drive service through the client services, never from a repository query */
class RemoteDriveBlobs extends DriveRemoteEntitySet
{
    public const string BASE_ENTITY_SET_CLASS = DriveBlobs::class;
}
