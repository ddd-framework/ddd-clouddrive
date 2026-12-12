<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Exceptions;

use Symfony\Component\HttpFoundation\Response;

/**
 * A multi-tenant drive service answered 503 `TENANT_UNAVAILABLE`: this host's tenant is out of service for a while
 * (its database is unreachable, its breaker is open, its secrets do not match yet). Transient, but not within one call:
 * the service keeps the tenant out for at least half a minute and probes it itself, so the client never repeats such a
 * call inside the call (no retry storm); the outbox and the feed wait and try again later.
 *
 * Distinct from `SERVICE_NOT_CONFIGURED` (this host's configuration is missing, nothing was sent) and from a 503 of the
 * web gateway (`GATEWAY_UNAVAILABLE`, another pod may take the call at once). A subclass of
 * {@see DriveServiceUnavailableException}, so every catch of that class still catches it; the host's own routes answer
 * it as 503.
 *
 * @phpstan-consistent-constructor
 */
class DriveTenantUnavailableException extends DriveServiceUnavailableException
{
    public const string REASON_TENANT_UNAVAILABLE = 'TENANT_UNAVAILABLE';

    protected static int $defaultCode = Response::HTTP_SERVICE_UNAVAILABLE;

    /** @var int|null The service's `Retry-After` in whole seconds, when it sent one */
    public ?int $retryAfterSeconds = null;
}
