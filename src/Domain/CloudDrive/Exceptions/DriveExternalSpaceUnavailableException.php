<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Exceptions;

use DDD\Infrastructure\Exceptions\ForbiddenException;

/**
 * An EXTERNAL space whose content cannot be read right now, refused before any provider call: its connection is
 * expired or its grant revoked at the provider (both `CONNECTION_EXPIRED`: the account connects again), paused or in
 * error, or its root is gone at the provider. `reasonCode` is machine-readable, so a screen
 * shows the state of the place (and "connect again" for the owner) instead of a generic refusal. Rendered as
 * `{"reasonCode": "CONNECTION_EXPIRED", "agentConnectionId": 41, "driveSpaceId": 101, "driveExternalItemId": null,
 * "error": "…"}` with status 403 ({@see DriveExternalRefusalTrait}). Also thrown after a provider call during which the
 * connection expired.
 *
 * @phpstan-consistent-constructor
 */
class DriveExternalSpaceUnavailableException extends ForbiddenException
{
    use DriveExternalRefusalTrait;

    /** @var string The account must connect again: the grant expired, or the provider refused its refresh (GRANT_REVOKED) */
    public const string REASON_CONNECTION_EXPIRED = 'CONNECTION_EXPIRED';

    public const string REASON_CONNECTION_PAUSED = 'CONNECTION_PAUSED';

    public const string REASON_CONNECTION_ERROR = 'CONNECTION_ERROR';

    public const string REASON_ROOT_GONE = 'ROOT_GONE';

    public const array REASON_CODES = [self::REASON_CONNECTION_EXPIRED, self::REASON_CONNECTION_PAUSED, self::REASON_CONNECTION_ERROR, self::REASON_ROOT_GONE];

    /** @var string One of REASON_CODES */
    public string $reasonCode = self::REASON_CONNECTION_ERROR;
}
