<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Exceptions;

use DDD\Infrastructure\Exceptions\ForbiddenException;

/**
 * The drive service answered: 403 the caller lacks the right (WRITE, MANAGE), a SYSTEM-only route, a read-only credential.
 *
 * @phpstan-consistent-constructor
 */
class DriveServiceForbiddenException extends ForbiddenException
{
    use DriveServiceErrorTrait;
}
