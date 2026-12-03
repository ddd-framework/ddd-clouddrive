<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Exceptions;

use DDD\Infrastructure\Exceptions\BadGatewayException;

/**
 * 502 of a connected drive: the provider did not answer or failed (network, 5xx); trying again later may work.
 * Repeated failures pause the connection (then 403 `CONNECTION_PAUSED` / `CONNECTION_ERROR`). Shape:
 * {@see DriveExternalRefusalTrait}.
 *
 * @phpstan-consistent-constructor
 */
class DriveExternalProviderUnavailableException extends BadGatewayException
{
    use DriveExternalRefusalTrait;

    public const string REASON_PROVIDER_UNAVAILABLE = 'PROVIDER_UNAVAILABLE';

    /** @var string Always REASON_PROVIDER_UNAVAILABLE */
    public string $reasonCode = self::REASON_PROVIDER_UNAVAILABLE;
}
