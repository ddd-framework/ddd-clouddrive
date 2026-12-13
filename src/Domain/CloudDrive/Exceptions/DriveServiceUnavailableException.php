<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Exceptions;

use DDD\Infrastructure\Exceptions\ServiceUnavailableException;

/**
 * The drive service answered: the drive service is unreachable (`serviceStatus` 0), answered 5xx, a refusal of its web
 * gateway (429 over a limit or no free slot, 408 a body too slow: both transient), 401 (credential or context of this
 * host; a 403 `TRANSFER_CREDENTIAL`: this host's credential is a transfer proxy's) or another 4xx without an exception
 * of its own (411, 415, …; those stay the same however often they are sent).
 * A multi-tenant service's 503 `TENANT_UNAVAILABLE` is the subclass {@see DriveTenantUnavailableException}.
 *
 * Also thrown before any call when this host's configuration of the client is missing
 * ({@see self::REASON_SERVICE_NOT_CONFIGURED}). A {@see ServiceUnavailableException}: the host's routes answer 503,
 * with `Retry-After` when the service sent one on a 429 or 503 ({@see ServiceUnavailableException::getRetryAfterSeconds()}).
 *
 * @phpstan-consistent-constructor
 */
class DriveServiceUnavailableException extends ServiceUnavailableException
{
    use DriveServiceErrorTrait;

    /** @var string This host's configuration of the client is missing (an env variable, an extra header): nothing was sent */
    public const string REASON_SERVICE_NOT_CONFIGURED = 'SERVICE_NOT_CONFIGURED';

    /** @var string No answer: the connection failed or timed out */
    public const string REASON_SERVICE_UNREACHABLE = 'SERVICE_UNREACHABLE';

    /**
     * @var string A multi-tenant service refused this host's credential with 403: it is of kind `TRANSFER` (made for the
     *     sandbox broker's transfer role, valid only on the working-copy byte routes); the host needs its own credential
     */
    public const string REASON_TRANSFER_CREDENTIAL = 'TRANSFER_CREDENTIAL';

    /**
     * @var string The web gateway's 429 for a tenant whose requests of this minute are used up (`X-Drive-Refusal:
     *     rate`): a refusal for the rest of the minute, `Retry-After` names the seconds until the next one
     */
    public const string REASON_REQUEST_RATE_EXCEEDED = 'REQUEST_RATE_EXCEEDED';

    /**
     * @var string This process sent more drive calls than its request budget allows
     *     ({@see \DDD\Domain\CloudDrive\Services\Remote\DriveServiceClient::countRequestAgainstBudget()}): nothing was
     *     sent; the message names the routes of the loop
     */
    public const string REASON_REQUEST_BUDGET_EXCEEDED = 'REQUEST_BUDGET_EXCEEDED';

    /**
     * @var int|null The service's `Retry-After` in whole seconds when it sent one with a 429 or 503 (null otherwise); the
     *     host's routes pass it on as their own `Retry-After` ({@see ServiceUnavailableException::getResponseHeaders()})
     */
    public ?int $retryAfterSeconds = null;

    /**
     * Whether the service is busy or restarting and the same call may succeed in a moment (a 429 for no free slot, a
     * 502/503/504, a 408, no answer): the client set a retry hint ({@see self::$retryAfterSeconds}). False for a
     * refusal that stays the same however often it is sent (missing configuration, a transfer credential, 401, 411,
     * 415): it needs a fix, not time.
     */
    public function isTransientRefusal(): bool
    {
        return $this->retryAfterSeconds !== null && !$this->isServiceNotConfigured() && $this->reasonCode !== self::REASON_TRANSFER_CREDENTIAL;
    }

    /** Whether the drive's request budget of the minute is used up (the gateway's or this process's own) */
    public function isRequestRateRefusal(): bool
    {
        return in_array($this->reasonCode, [self::REASON_REQUEST_RATE_EXCEEDED, self::REASON_REQUEST_BUDGET_EXCEEDED], true);
    }

    /** Whether this host's configuration of the client is missing (a setup step, nothing was sent) */
    public function isServiceNotConfigured(): bool
    {
        return $this->reasonCode === self::REASON_SERVICE_NOT_CONFIGURED;
    }
}
