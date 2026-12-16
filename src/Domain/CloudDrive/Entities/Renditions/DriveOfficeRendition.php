<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Renditions;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Domain\CloudDrive\Entities\Content\DriveContentGrant;
use DDD\Domain\CloudDrive\Exceptions\DriveExternalContentNotReleasedException;

/**
 * Where the PDF rendition of an Office file stands for a reader: READY with a short-lived content URL, PENDING while
 * a worker converts it (ask again shortly), or FAILED with a short reason a person can read. A connected drive's file
 * whose fetched bytes are still in the malware scan is PENDING too, with `reasonCode` SCAN_PENDING and
 * `retryAfterSeconds` ({@see scanPending()}); one whose bytes are still being fetched from the provider is PENDING with
 * `reasonCode` FETCH_PENDING ({@see fetchPending()}).
 */
class DriveOfficeRendition extends ValueObject
{
    public const string STATE_READY = 'READY';
    public const string STATE_PENDING = 'PENDING';
    public const string STATE_FAILED = 'FAILED';
    public const array STATES = [self::STATE_READY, self::STATE_PENDING, self::STATE_FAILED];

    /** `reasonCode` of a connected drive's file whose bytes are still being fetched from the provider */
    public const string REASON_FETCH_PENDING = 'FETCH_PENDING';

    /** @var string One of {@see STATES} */
    public string $state = self::STATE_PENDING;

    /** @var string|null FAILED only: why there is no rendition (plain words, never the converter's output) */
    public ?string $reason = null;

    /** @var DriveContentGrant|null READY only: the inline URL of the PDF */
    public ?DriveContentGrant $grant = null;

    /**
     * @var string|null PENDING of a connected drive's file only: SCAN_PENDING (the malware scan of its bytes still
     * runs) or FETCH_PENDING (its bytes are still being fetched from the provider)
     */
    public ?string $reasonCode = null;

    /** @var int|null PENDING with a `reasonCode` only: after how many seconds to ask again */
    public ?int $retryAfterSeconds = null;

    public static function create(string $state, ?string $reason = null, ?DriveContentGrant $grant = null): static
    {
        $driveOfficeRendition = new static();
        $driveOfficeRendition->state = $state;
        $driveOfficeRendition->reason = $reason;
        $driveOfficeRendition->grant = $grant;
        return $driveOfficeRendition;
    }

    /** PENDING because the malware scan of the fetched bytes still runs: ask again after `$retryAfterSeconds` */
    public static function scanPending(int $retryAfterSeconds): static
    {
        $driveOfficeRendition = static::create(self::STATE_PENDING);
        $driveOfficeRendition->reasonCode = DriveExternalContentNotReleasedException::REASON_SCAN_PENDING;
        $driveOfficeRendition->retryAfterSeconds = $retryAfterSeconds;
        return $driveOfficeRendition;
    }

    /** PENDING because the bytes are still being fetched from the provider (after the response): ask again after `$retryAfterSeconds` */
    public static function fetchPending(int $retryAfterSeconds): static
    {
        $driveOfficeRendition = static::create(self::STATE_PENDING);
        $driveOfficeRendition->reasonCode = self::REASON_FETCH_PENDING;
        $driveOfficeRendition->retryAfterSeconds = $retryAfterSeconds;
        return $driveOfficeRendition;
    }
}
