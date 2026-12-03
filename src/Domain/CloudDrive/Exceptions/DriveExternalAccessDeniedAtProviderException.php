<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Exceptions;

use DDD\Infrastructure\Exceptions\ForbiddenException;

/**
 * 403 of a connected drive: the provider refuses the connected account this folder or file (no longer shared with
 * it, permission removed). Shape: {@see DriveExternalRefusalTrait}.
 *
 * @phpstan-consistent-constructor
 */
class DriveExternalAccessDeniedAtProviderException extends ForbiddenException
{
    use DriveExternalRefusalTrait;

    public const string REASON_ACCESS_DENIED_AT_PROVIDER = 'ACCESS_DENIED_AT_PROVIDER';

    /** @var string Always REASON_ACCESS_DENIED_AT_PROVIDER */
    public string $reasonCode = self::REASON_ACCESS_DENIED_AT_PROVIDER;
}
