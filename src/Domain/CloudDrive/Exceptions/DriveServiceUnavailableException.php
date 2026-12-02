<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Exceptions;

use DDD\Infrastructure\Exceptions\InternalErrorException;

/**
 * The drive service answered: the drive service is unreachable, answered 401 (credential or context of this host) or 5xx.
 *
 * @phpstan-consistent-constructor
 */
class DriveServiceUnavailableException extends InternalErrorException
{
    use DriveServiceErrorTrait;
}
