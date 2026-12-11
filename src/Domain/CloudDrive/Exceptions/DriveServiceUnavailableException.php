<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Exceptions;

use DDD\Infrastructure\Exceptions\InternalErrorException;

/**
 * The drive service answered: the drive service is unreachable (`serviceStatus` 0), answered 5xx, a refusal of its web
 * gateway (429 over a limit or no free slot, 408 a body too slow: both transient), 401 (credential or context of this
 * host) or another 4xx without an exception of its own (411, 415, …; those stay the same however often they are sent).
 *
 * @phpstan-consistent-constructor
 */
class DriveServiceUnavailableException extends InternalErrorException
{
    use DriveServiceErrorTrait;
}
