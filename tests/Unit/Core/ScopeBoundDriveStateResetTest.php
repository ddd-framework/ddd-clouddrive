<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Core;

use DDD\Domain\Base\Repo\DB\Doctrine\Scopes\ScopeBoundServiceStateInterface;
use DDD\Infrastructure\Services\DDDService;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Every service property `config/process-state-classification.php` lists under `resetOnScopeChange` is back at its
 * default after the service's `resetStateForScopeChange()`: no tenant's cache survives a switch of the database scope
 */
class ScopeBoundDriveStateResetTest extends TestCase
{
    public function testEveryPropertyResetOnAScopeChangeIsBackAtItsDefault(): void
    {
        $classification = require dirname(__DIR__, 3) . '/config/process-state-classification.php';
        $propertyNamesByClassName = [];
        foreach (array_keys($classification['resetOnScopeChange']) as $identifier) {
            [$className, $propertyName] = explode('->$', $identifier);
            $propertyNamesByClassName[$className][] = $propertyName;
        }
        self::assertNotSame([], $propertyNamesByClassName);
        foreach ($propertyNamesByClassName as $className => $propertyNames) {
            if (!class_exists($className)) {
                continue;
            }
            $service = DDDService::instance()->getService($className);
            self::assertInstanceOf(ScopeBoundServiceStateInterface::class, $service, $className);
            $defaultsByPropertyName = [];
            foreach ($propertyNames as $propertyName) {
                $reflectionProperty = new ReflectionProperty($className, $propertyName);
                $defaultsByPropertyName[$propertyName] = $reflectionProperty->getDefaultValue();
                if ($reflectionProperty->getType()?->allowsNull() && $defaultsByPropertyName[$propertyName] === null) {
                    continue;
                }
                $filledValue = match (true) {
                    is_array($defaultsByPropertyName[$propertyName]) => [1 => 'kept by the previous tenant'],
                    is_int($defaultsByPropertyName[$propertyName]) => 12345,
                    default => null,
                };
                if ($filledValue !== null) {
                    $reflectionProperty->setValue($service, $filledValue);
                }
            }
            $service->resetStateForScopeChange();
            foreach ($propertyNames as $propertyName) {
                $reflectionProperty = new ReflectionProperty($className, $propertyName);
                self::assertSame($defaultsByPropertyName[$propertyName], $reflectionProperty->getValue($service), $className . '->$' . $propertyName);
            }
        }
    }
}
