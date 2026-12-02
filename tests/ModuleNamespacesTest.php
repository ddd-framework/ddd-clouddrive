<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive;

use DDD\Modules\CloudDrive\CloudDriveModule;
use DDD\Testing\Modules\ModuleNamespacesTestCase;
use DDD\Testing\Modules\ModuleNamespaceViolation;

/**
 * No class or config file of the client is shipped by Core or another module, and every class of the client lies in
 * its owned namespaces ({@see CloudDriveModule::OWNED_NAMESPACES}). Built in place inside a host's
 * vendor/ the host's installed packages are checked; the owned-namespace check then judges only this package (another
 * package's work in the host's vendor/ is not this package's finding).
 */
class ModuleNamespacesTest extends ModuleNamespacesTestCase
{
    protected function getProjectDirectory(): string
    {
        return is_dir(dirname(__DIR__) . '/vendor') ? dirname(__DIR__) : dirname(__DIR__, 4);
    }

    public function testEveryClassLiesInItsPackagesOwnedNamespaces(): void
    {
        $descriptions = [];
        foreach ($this->checkPackages()->filterByKind(ModuleNamespaceViolation::KIND_CLASS_OUTSIDE_OWNED_NAMESPACES)->getElements() as $moduleNamespaceViolation) {
            if (in_array(CloudDriveModule::class, $moduleNamespaceViolation->packageNames, true) || str_contains($moduleNamespaceViolation->describe(), CloudDriveModule::class)) {
                $descriptions[] = $moduleNamespaceViolation->describe();
            }
        }
        self::assertSame([], $descriptions, "Move the class below one of the package's owned namespaces, or declare the namespace in getOwnedNamespaces():\n" . implode("\n", $descriptions));
    }
}
