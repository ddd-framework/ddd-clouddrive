<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Nodes;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileCopyOrigin;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileVersions;

/**
 * One node as the drive service answers it (C7 and every route answering `DriveNodeGetResponseDto`: C8–C13, D2, F5,
 * F7): the node, its list item (names filled by the client), path, ancestors, newest versions, copy origin and the
 * picture's AI description; a write that lost its compare and swap carries `isConflict` with the reason.
 */
class DriveNodeDetails extends ValueObject
{
    public DriveNode $driveNode;

    public ?DriveNodeListItem $item = null;

    public string $path = '';

    public ?DriveNodes $ancestors = null;

    public ?DriveFileVersions $driveFileVersions = null;

    public ?DriveFileCopyOrigin $copyOrigin = null;

    /** @var DriveNodeAiDescription|null The picture's machine caption (foreign text); null without one */
    public ?DriveNodeAiDescription $aiDescription = null;

    public bool $isConflict = false;

    public ?string $conflictReason = null;
}
