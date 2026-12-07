<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support;

use DDD\Domain\AI\Entities\Drives\AgentDriveMount;

/** The drive management tools as with a ddd-agents before 0.28.0: the mount builds no bundle key */
class OlderAgentsFolderCreatingManagementMCPPackage extends FolderCreatingManagementMCPPackage
{
    protected static function canMountBuildBundleKey(AgentDriveMount $agentDriveMount): bool
    {
        return false;
    }
}
