<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents;

use DDD\Domain\AI\Entities\Discovery\AgentSourceRoots;
use DDD\Modules\CloudDrive\CloudDriveModule;
use DDD\Testing\Agents\ComposedView\ComposedNodeSchemaTestCase;

/**
 * The drive's part of the `ComposedView` node schema (`web/src/composed-node-schema-part.json`: the widget types
 * `DriveFolder` and `DriveLocation`) is the export of the package's classes. Rewrite it with
 * `REGENERATE_COMPOSED_NODE_SCHEMA=1` and this test. The suite boots no kernel that registers the package as a module,
 * so the registries read this package's and the agent package's source directories.
 */
class ComposedNodeSchemaTest extends ComposedNodeSchemaTestCase
{
    protected function getModuleClass(): string
    {
        return CloudDriveModule::class;
    }

    protected function findSourceRoots(): ?AgentSourceRoots
    {
        return $this->buildPackageSourceRoots();
    }
}
