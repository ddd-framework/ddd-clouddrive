<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Repo\Remote\Nodes;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Repo\Remote\DriveRemoteEntity;

/** A node read over C7 `GET /nodes/{id}` under the current call context (404 = not readable: null) */
class RemoteDriveNode extends DriveRemoteEntity
{
    public const string BASE_ENTITY_CLASS = DriveNode::class;
    public const string FIND_PATH = '/nodes/{id}';
    public const string RESPONSE_PROPERTY = 'driveNode';
}
