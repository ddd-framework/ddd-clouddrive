<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Remote;

use DDD\Domain\CloudDrive\Services\DriveActorNamesService;
use DDD\Domain\CloudDrive\Services\DriveCallContextsService;
use DDD\Infrastructure\Exceptions\Exception;
use DDD\Infrastructure\Services\DDDService;

/**
 * For the client services that call the drive service's routes: one read ({@see self::readFromService()}), one
 * mutating call with an operation key stable across its retries ({@see self::writeToService()}), SYSTEM calls
 * ({@see self::runAsSystem()}) and the services every caller needs.
 */
trait DriveServiceCallsTrait
{
    /**
     * A reading call (no operation key) under the current call context
     *
     * @param array<string, mixed> $query
     * @throws Exception
     */
    public function readFromService(string $method, string $path, array $query = [], mixed $body = null): DriveServiceResponse
    {
        return $this->getDriveServiceClient()->requestJson($method, $path, $query, $body);
    }

    /**
     * A mutating call (contract "Op yes"): `$operationKey` null = one the client makes, stable across the retries
     *
     * @param array<string, mixed> $query
     * @throws Exception
     */
    public function writeToService(string $method, string $path, mixed $body = null, array $query = [], ?string $operationKey = null): DriveServiceResponse
    {
        return $this->getDriveServiceClient()->requestJson($method, $path, $query, $body, $operationKey ?? DriveServiceClient::OPERATION_KEY_AUTO);
    }

    /**
     * Runs `$callback(...$arguments)` with every drive call as SYSTEM (`system:<job>`); pass a method as
     * `$this->method(...)` with its arguments
     *
     * @template T
     * @param callable(mixed ...): T $callback
     * @return T
     */
    public function runAsSystem(string $job, callable $callback, mixed ...$arguments): mixed
    {
        return $this->getDriveCallContextsService()->runAsSystem($job, $callback, ...$arguments);
    }

    /** Whether the drive calls of this moment run as SYSTEM (a context set with runWithContext() counts too) */
    public function isSystemCallContext(): bool
    {
        return $this->getDriveCallContextsService()->buildCurrentCallContext()->isSystem();
    }

    /** The audience the drive calls of this moment carry (a context set with runWithContext() counts too) */
    public function findCallAudience(): string
    {
        return $this->getDriveCallContextsService()->buildCurrentCallContext()->audience;
    }

    public function getDriveServiceClient(): DriveServiceClient
    {
        /** @var DriveServiceClient $driveServiceClient */
        $driveServiceClient = DDDService::instance()->getService(DriveServiceClient::class);
        return $driveServiceClient;
    }

    public function getDriveCallContextsService(): DriveCallContextsService
    {
        /** @var DriveCallContextsService $driveCallContextsService */
        $driveCallContextsService = DDDService::instance()->getService(DriveCallContextsService::class);
        return $driveCallContextsService;
    }

    public function getDriveActorNamesService(): DriveActorNamesService
    {
        /** @var DriveActorNamesService $driveActorNamesService */
        $driveActorNamesService = DDDService::instance()->getService(DriveActorNamesService::class);
        return $driveActorNamesService;
    }
}
