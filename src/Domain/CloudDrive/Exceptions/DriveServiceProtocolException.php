<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Exceptions;

use DDD\Infrastructure\Exceptions\InternalErrorException;

/**
 * The drive service does not know the call: an unknown route (404 with the service's route sentence, or a 404 that is
 * no JSON answer of the service, e.g. a gateway's page) or a method the route does not take (405). Never a "not
 * found" of a node: client and service releases do not match, or the base URL is wrong. Compare
 * {@see self::$serviceRelease}. The outbox retries it (a rollout may be under way).
 *
 * @phpstan-consistent-constructor
 */
class DriveServiceProtocolException extends InternalErrorException
{
    use DriveServiceErrorTrait;

    public const string REASON_ROUTE_NOT_FOUND = 'ROUTE_NOT_FOUND';

    public const string REASON_METHOD_NOT_ALLOWED = 'METHOD_NOT_ALLOWED';

    /** @var string The service's sentence for an unknown route (docs/api.md, error format) */
    public const string ROUTE_NOT_FOUND_MESSAGE = 'The route does not exist.';
}
