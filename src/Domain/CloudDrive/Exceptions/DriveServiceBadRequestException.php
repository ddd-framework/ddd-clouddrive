<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Exceptions;

use DDD\Infrastructure\Exceptions\BadRequestException;

/**
 * The drive service answered: 400 the request was refused (quota, type policy, name taken, out of range …).
 *
 * @phpstan-consistent-constructor
 */
class DriveServiceBadRequestException extends BadRequestException
{
    use DriveServiceErrorTrait;
}
