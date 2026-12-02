<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Repo\Remote\Changes;

use DDD\Domain\CloudDrive\Entities\Changes\DriveChangeEvent;
use DDD\Domain\CloudDrive\Repo\Remote\DriveRemoteEntity;

/** DriveChangeEvent has no read-by-id route of its own: it comes inside the answers of its client service */
class RemoteDriveChangeEvent extends DriveRemoteEntity
{
    public const string BASE_ENTITY_CLASS = DriveChangeEvent::class;
}
