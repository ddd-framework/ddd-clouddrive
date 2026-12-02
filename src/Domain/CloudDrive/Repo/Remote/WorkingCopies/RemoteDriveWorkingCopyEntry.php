<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Repo\Remote\WorkingCopies;

use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveWorkingCopyEntry;
use DDD\Domain\CloudDrive\Repo\Remote\DriveRemoteEntity;

/** DriveWorkingCopyEntry has no read-by-id route of its own: it comes inside the answers of its client service */
class RemoteDriveWorkingCopyEntry extends DriveRemoteEntity
{
    public const string BASE_ENTITY_CLASS = DriveWorkingCopyEntry::class;
}
