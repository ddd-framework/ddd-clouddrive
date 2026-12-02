<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Repo\Remote\Blobs;

use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Repo\Remote\DriveRemoteEntity;

/** A blob read over K10 `GET /system/blobs/{id}` (SYSTEM only; a USER caller reads blob facts through D5 and the working copy, contract K10) */
class RemoteDriveBlob extends DriveRemoteEntity
{
    public const string BASE_ENTITY_CLASS = DriveBlob::class;
    public const string FIND_PATH = '/system/blobs/{id}';
    public const string RESPONSE_PROPERTY = 'driveBlob';
}
