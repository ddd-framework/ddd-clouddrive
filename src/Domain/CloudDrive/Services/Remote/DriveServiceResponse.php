<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Remote;

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use DDD\Domain\Base\Entities\DefaultObject;
use DDD\Infrastructure\Services\DDDService;
use stdClass;

/**
 * One answer of the drive service: status, headers, the decoded JSON body (objects as `stdClass`, `objectType` of
 * the service's derived classes already mapped to the client's, {@see DriveServiceClient::mapObjectTypes()}) or the
 * raw bytes of a byte route.
 */
#[Exclude]
class DriveServiceResponse
{
    /**
     * @param array<string, string[]> $headers lower-case names
     */
    public function __construct(
        public readonly int $statusCode,
        public readonly array $headers,
        public readonly ?stdClass $data,
        public readonly ?string $bytes = null
    ) {
    }

    public function getHeader(string $name): ?string
    {
        return $this->headers[strtolower($name)][0] ?? null;
    }

    public function isReplayed(): bool
    {
        return $this->getHeader(DriveServiceClient::HEADER_REPLAYED) === 'true';
    }

    public function get(string $propertyName): mixed
    {
        return $this->data?->$propertyName ?? null;
    }

    /**
     * The property `$propertyName` of the body as an instance of `$className` (the container's class for it, so a
     * host subclass is honoured); null when the body has no such object
     *
     * @template T of DefaultObject
     * @param class-string<T> $className
     * @return T|null
     */
    public function hydrate(string $propertyName, string $className): ?DefaultObject
    {
        $value = $this->data?->$propertyName ?? null;
        return $value instanceof stdClass ? static::hydrateObject($value, $className) : null;
    }

    /**
     * The whole body as an instance of `$className`
     *
     * @template T of DefaultObject
     * @param class-string<T> $className
     * @return T
     */
    public function hydrateBody(string $className): DefaultObject
    {
        return static::hydrateObject($this->data ?? new stdClass(), $className);
    }

    /**
     * @template T of DefaultObject
     * @param class-string<T> $className
     * @return T
     */
    public static function hydrateObject(stdClass $value, string $className): DefaultObject
    {
        $resolvedClassName = DDDService::instance()->getContainerServiceClassNameForClass($className);
        /** @var T $instance */
        $instance = new $resolvedClassName();
        $instance->setPropertiesFromObject($value, false);
        return $instance;
    }
}
