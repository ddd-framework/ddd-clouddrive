<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive;

use DDD\Domain\Base\Entities\LazyLoad\LazyLoad;
use DDD\Domain\Base\Entities\Entity;
use DDD\Infrastructure\Traits\Serializer\Attributes\HideProperty;
use DDD\Presentation\Base\OpenApi\Attributes\Ignore;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionNamedType;

/**
 * A drive entity holds no lazy relation to an entity outside the drive (0.10: principal keys instead of the host's
 * Account); should one come back, it must never be serialized nor part of the API schema.
 */
class DriveHostEntityRelationsTest extends TestCase
{
    public function testEveryLazyRelationToANonDriveEntityIsHiddenAndIgnored(): void
    {
        $entityDirectory = dirname(__DIR__, 3) . '/src/Domain/CloudDrive/Entities';
        $checkedRelationCount = 0;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($entityDirectory)) as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $relativeClassPath = substr($file->getPathname(), strlen($entityDirectory) + 1, -4);
            $className = 'DDD\\Domain\\CloudDrive\\Entities\\' . str_replace('/', '\\', $relativeClassPath);
            if (!class_exists($className)) {
                continue;
            }
            $reflectionClass = new ReflectionClass($className);
            foreach ($reflectionClass->getProperties() as $reflectionProperty) {
                if ($reflectionProperty->getDeclaringClass()->getName() !== $className || $reflectionProperty->getAttributes(LazyLoad::class) === []) {
                    continue;
                }
                $propertyType = $reflectionProperty->getType();
                if (!$propertyType instanceof ReflectionNamedType || $propertyType->isBuiltin()) {
                    continue;
                }
                $relatedClassName = $propertyType->getName();
                if (str_starts_with($relatedClassName, 'DDD\\Domain\\CloudDrive\\') || !is_subclass_of($relatedClassName, Entity::class)) {
                    continue;
                }
                $checkedRelationCount++;
                $propertyLabel = $className . '::$' . $reflectionProperty->getName();
                self::assertNotSame([], $reflectionProperty->getAttributes(HideProperty::class), $propertyLabel . ' lacks HideProperty');
                self::assertNotSame([], $reflectionProperty->getAttributes(Ignore::class), $propertyLabel . ' lacks Ignore');
            }
        }
        // 0.10: the drive entities carry principal keys (`ownerPrincipalKey`, `createdByPrincipalKey` …), no relation to a host entity
        self::assertSame(0, $checkedRelationCount, 'A drive entity holds a lazy relation to a host entity');
    }
}
