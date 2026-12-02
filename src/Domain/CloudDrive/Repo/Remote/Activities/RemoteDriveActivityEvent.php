<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Repo\Remote\Activities;

use DDD\Domain\CloudDrive\Entities\Activities\DriveActivityEvent;
use DDD\Domain\CloudDrive\Repo\Remote\DriveRemoteEntity;

/** DriveActivityEvent has no read-by-id route of its own: it comes inside the answers of its client service */
class RemoteDriveActivityEvent extends DriveRemoteEntity
{
    public const string BASE_ENTITY_CLASS = DriveActivityEvent::class;
}
