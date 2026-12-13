<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive;

use DDD\Modules\CloudDrive\CloudDriveModule;
use DDD\Testing\Isolation\ProcessStateInventoryTestCase;
use ReflectionClass;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * The process state of the package (static properties, function statics and the properties of its services) is
 * classified in `config/process-state-classification.php`, so a worker that switches database scopes never carries
 * one tenant's state into another's job.
 */
class ProcessStateInventoryTest extends ProcessStateInventoryTestCase
{
    protected function getPackageRootDirectory(): string
    {
        return dirname(__DIR__);
    }

    /** The package's own namespaces: classes of other packages loaded by the same run are their packages' business */
    protected function getReflectedNamespacePrefixes(): array
    {
        return CloudDriveModule::getOwnedNamespaces();
    }

    protected function getServiceClassNamesForInventory(): array
    {
        $serviceClassNames = static::findClassNamesBelowServicesDirectories(dirname(__DIR__) . '/src', 'DDD\\');
        // a class of an optional part whose required package is missing is never loaded (as in the module's registration)
        return array_values(array_filter($serviceClassNames, static function (string $serviceClassName): bool {
            foreach (CloudDriveModule::getNamespacesRequiringClasses() as $namespacePrefix => $requiredClassName) {
                if (str_starts_with($serviceClassName, $namespacePrefix) && !class_exists($requiredClassName) && !interface_exists($requiredClassName)) {
                    return false;
                }
            }
            // a value object below a Services directory (#[Exclude]) is no service: it lives in one call
            return !class_exists($serviceClassName) || (new ReflectionClass($serviceClassName))->getAttributes(Exclude::class) === [];
        }));
    }
}
