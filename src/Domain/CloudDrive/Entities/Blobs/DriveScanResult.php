<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Blobs;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * The malware scan of one blob: CLEAN, INFECTED (blocked for good), TOO_LARGE (above the scanner's limits, so not
 * checked: blocked with {@see DriveBlob::STATE_REASON_CODE_SCAN_TOO_LARGE}, scanned again by `app:drive:maintain` once
 * the limit allows the file) or FAILED (the scanner could not run: missing, no signatures; the blob waits in SCAN_FAILED
 * and `app:drive:maintain` scans it again).
 */
class DriveScanResult extends ValueObject
{
    public const string OUTCOME_CLEAN = 'CLEAN';
    public const string OUTCOME_INFECTED = 'INFECTED';
    public const string OUTCOME_TOO_LARGE = 'TOO_LARGE';
    public const string OUTCOME_FAILED = 'FAILED';

    public string $outcome = self::OUTCOME_CLEAN;

    /** @var string|null The scanner's finding or error */
    public ?string $detail = null;

    /** @var int|null The scanner's limit in bytes for this scan; null = unknown */
    public ?int $scanLimitBytes = null;

    /**
     * @var string|null A more precise typed reason than the outcome's own ({@see DriveBlob::STATE_REASON_CODES}), e.g.
     *     SCAN_TIME_LIMIT for a FAILED scan; null = the outcome's code
     */
    public ?string $stateReasonCode = null;

    public static function create(string $outcome, ?string $detail = null, ?int $scanLimitBytes = null, ?string $stateReasonCode = null): static
    {
        $driveScanResult = new static();
        $driveScanResult->outcome = $outcome;
        $driveScanResult->detail = $detail !== null ? mb_substr($detail, 0, 1000) : null;
        $driveScanResult->scanLimitBytes = $scanLimitBytes;
        $driveScanResult->stateReasonCode = $stateReasonCode;
        return $driveScanResult;
    }

    /**
     * A scan that hit the scanner's time limit: FAILED with {@see DriveBlob::STATE_REASON_CODE_SCAN_TIME_LIMIT} (the
     * maintenance scans it again), never TOO_LARGE or INFECTED.
     */
    public static function createScanTimeLimit(string $scannerOutput): static
    {
        return static::create(
            self::OUTCOME_FAILED,
            DriveBlob::STATE_REASON_SCAN_TIME_LIMIT_PREFIX . 'the scan ran longer than the scanner allows; scanned again by the maintenance (' . $scannerOutput . ')',
            null,
            DriveBlob::STATE_REASON_CODE_SCAN_TIME_LIMIT
        );
    }

    /** The blob's typed state reason for this outcome ({@see DriveBlob::STATE_REASON_CODES}); null when clean */
    public function findStateReasonCode(): ?string
    {
        if ($this->outcome !== self::OUTCOME_CLEAN && $this->stateReasonCode !== null) {
            return $this->stateReasonCode;
        }
        return match ($this->outcome) {
            self::OUTCOME_CLEAN => null,
            self::OUTCOME_INFECTED => DriveBlob::STATE_REASON_CODE_SCAN_INFECTED,
            self::OUTCOME_TOO_LARGE => DriveBlob::STATE_REASON_CODE_SCAN_TOO_LARGE,
            default => DriveBlob::STATE_REASON_CODE_SCAN_FAILED,
        };
    }
}
