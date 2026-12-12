<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Exceptions;

use DDD\Infrastructure\Exceptions\InternalErrorException;

/**
 * The drive service answered: the drive service is unreachable (`serviceStatus` 0), answered 5xx, a refusal of its web
 * gateway (429 over a limit or no free slot, 408 a body too slow: both transient), 401 (credential or context of this
 * host) or another 4xx without an exception of its own (411, 415, …; those stay the same however often they are sent).
 * A multi-tenant service's 503 `TENANT_UNAVAILABLE` is the subclass {@see DriveTenantUnavailableException}.
 *
 * @phpstan-consistent-constructor
 */
class DriveServiceUnavailableException extends InternalErrorException
{
    use DriveServiceErrorTrait;

    /** @var string This host's configuration of the client is missing (an env variable, an extra header): nothing was sent */
    public const string REASON_SERVICE_NOT_CONFIGURED = 'SERVICE_NOT_CONFIGURED';

    /** @var string No answer: the connection failed or timed out */
    public const string REASON_SERVICE_UNREACHABLE = 'SERVICE_UNREACHABLE';
}
