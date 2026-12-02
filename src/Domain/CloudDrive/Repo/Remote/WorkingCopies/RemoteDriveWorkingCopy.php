<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Repo\Remote\WorkingCopies;

use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveWorkingCopy;
use DDD\Domain\CloudDrive\Repo\Remote\DriveRemoteEntity;

/** A working copy read over I5 `GET /workingCopies/{id}` (write right on its space; 404 = null) */
class RemoteDriveWorkingCopy extends DriveRemoteEntity
{
    public const string BASE_ENTITY_CLASS = DriveWorkingCopy::class;
    public const string FIND_PATH = '/workingCopies/{id}';
    public const string RESPONSE_PROPERTY = 'driveWorkingCopy';
}
