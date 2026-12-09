<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\AI\Mounts;

use DDD\Domain\AI\Entities\Drives\AgentDriveMount;
use DDD\Domain\Base\Entities\ValueObject;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;

/** A node a drive tool changed, with the mount it was reached through and its path in the space (for the call's outcome) */
class DriveChangedNode extends ValueObject
{
    public ?AgentDriveMount $agentDriveMount = null;

    public ?DriveNode $driveNode = null;

    /** @var string The node's path in its space */
    public string $nodePath = '';

    public static function of(AgentDriveMount $agentDriveMount, DriveNode $driveNode, string $nodePath): static
    {
        $driveChangedNode = new static();
        $driveChangedNode->agentDriveMount = $agentDriveMount;
        $driveChangedNode->driveNode = $driveNode;
        $driveChangedNode->nodePath = $nodePath;
        return $driveChangedNode;
    }

    public function uniqueKey(): string
    {
        // one call may change the same node twice (both changes are counted)
        return self::uniqueKeyStatic((string)spl_object_id($this));
    }
}
