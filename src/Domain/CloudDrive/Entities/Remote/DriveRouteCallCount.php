<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Remote;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * The drive calls of one route this process made ({@see \DDD\Domain\CloudDrive\Services\Remote\DriveServiceClient::findCallCountsOfProcess()}):
 * the attempts sent (retries included) and the reads the client's read memo answered without a call
 */
class DriveRouteCallCount extends ValueObject
{
    /** @var string The route as the request budget counts it (`GET /nodes/{id}`, {@see \DDD\Domain\CloudDrive\Services\Remote\DriveServiceClient::buildRouteTemplate()}) */
    public string $routeTemplate = '';

    /** @var int The attempts sent to the service */
    public int $sentCount = 0;

    /** @var int The reads the read memo answered (nothing sent) */
    public int $memoHitCount = 0;

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic($this->routeTemplate);
    }
}
