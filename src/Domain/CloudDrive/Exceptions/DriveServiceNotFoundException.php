<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Exceptions;

use DDD\Infrastructure\Exceptions\NotFoundException;

/**
 * The drive service answered: 404 the space, node, version or blob does not exist or the caller cannot read it.
 *
 * @phpstan-consistent-constructor
 */
class DriveServiceNotFoundException extends NotFoundException
{
    use DriveServiceErrorTrait;
}
