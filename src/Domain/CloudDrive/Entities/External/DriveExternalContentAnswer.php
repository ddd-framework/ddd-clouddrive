<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\External;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Domain\CloudDrive\Entities\Content\DriveContentGrant;
use DDD\Domain\CloudDrive\Exceptions\DriveExternalContentNotReleasedException;

/**
 * What the content route of a connected drive's file answers
 * ({@see \DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveAdminService::requestContentGrant()}): READY with the
 * short-lived content URL, or PENDING while the drive's malware scan of the fetched bytes still runs (`reasonCode`
 * SCAN_PENDING, ask again after `retryAfterSeconds`; the bytes are not fetched from the provider again). A blocked or
 * unscanned file is no answer but a refusal ({@see DriveExternalContentNotReleasedException}).
 */
class DriveExternalContentAnswer extends ValueObject
{
    public const string STATE_READY = 'READY';
    public const string STATE_PENDING = 'PENDING';
    public const array STATES = [self::STATE_READY, self::STATE_PENDING];

    /** @var string READY (the grant opens the file) or PENDING (still being checked: ask again after retryAfterSeconds) */
    public string $state = self::STATE_READY;

    /** @var string|null PENDING only: why ({@see DriveExternalContentNotReleasedException::REASON_SCAN_PENDING}) */
    public ?string $reasonCode = null;

    /** @var int|null PENDING only: after how many seconds to ask again */
    public ?int $retryAfterSeconds = null;

    /** @var DriveContentGrant|null READY only: the short-lived content URL and its facts */
    public ?DriveContentGrant $grant = null;

    public static function ready(DriveContentGrant $driveContentGrant): static
    {
        $driveExternalContentAnswer = new static();
        $driveExternalContentAnswer->state = self::STATE_READY;
        $driveExternalContentAnswer->grant = $driveContentGrant;
        return $driveExternalContentAnswer;
    }

    public static function scanPending(int $retryAfterSeconds): static
    {
        $driveExternalContentAnswer = new static();
        $driveExternalContentAnswer->state = self::STATE_PENDING;
        $driveExternalContentAnswer->reasonCode = DriveExternalContentNotReleasedException::REASON_SCAN_PENDING;
        $driveExternalContentAnswer->retryAfterSeconds = $retryAfterSeconds;
        return $driveExternalContentAnswer;
    }

    public function isReady(): bool
    {
        return $this->state === self::STATE_READY && $this->grant !== null;
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic((string)spl_object_id($this));
    }
}
