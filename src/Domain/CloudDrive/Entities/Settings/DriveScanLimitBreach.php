<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Settings;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * A version larger than the drive's malware scan takes ({@see DriveServiceSettings::$maxScannableFileBytes}): it is
 * stored but stays locked until a scan with a higher limit, and the version before stays the one people see. Known at
 * once from the size, so the writer (an agent's save, the file sink, showFiles) says so while it can still repair it.
 */
class DriveScanLimitBreach extends ValueObject
{
    /** @var string The sentence (`%1$s` the size, `%2$s` the limit, `%3$s` what the owner sees instead) */
    public const string TEXT = '%1$s is above the scan limit of %2$s: this version stays locked and %3$s. Make the file smaller (downscale the pictures to their printed size) and save again.';

    /** @var string What the owner sees instead when a version before exists (`%d` its number) */
    public const string OWNER_KEEPS_VERSION_TEXT = 'the owner keeps seeing v%d';

    /** @var string What the owner sees instead of a new file */
    public const string OWNER_SEES_NOTHING_TEXT = 'the owner does not see the file';

    /** @var int The size of the version, in bytes */
    public int $sizeBytes = 0;

    /** @var int The scan limit, in bytes */
    public int $maxScannableFileBytes = 0;

    /** @var int|null The number of the version people keep seeing; null for a new file */
    public ?int $previousVersionNumber = null;

    public static function of(int $sizeBytes, int $maxScannableFileBytes, ?int $previousVersionNumber): static
    {
        $driveScanLimitBreach = new static();
        $driveScanLimitBreach->sizeBytes = $sizeBytes;
        $driveScanLimitBreach->maxScannableFileBytes = $maxScannableFileBytes;
        $driveScanLimitBreach->previousVersionNumber = $previousVersionNumber !== null && $previousVersionNumber > 0 ? $previousVersionNumber : null;
        return $driveScanLimitBreach;
    }

    /** The sentence for the writer: `66.6 MB is above the scan limit of 25 MB: this version stays locked and the owner keeps seeing v1. …` */
    public function buildText(): string
    {
        return sprintf(
            self::TEXT,
            static::formatMegabytes($this->sizeBytes),
            static::formatMegabytes($this->maxScannableFileBytes),
            $this->previousVersionNumber !== null ? sprintf(self::OWNER_KEEPS_VERSION_TEXT, $this->previousVersionNumber) : self::OWNER_SEES_NOTHING_TEXT
        );
    }

    /** `26214400` → `25 MB`, `69836185` → `66.6 MB` (1 MB = 1024 × 1024 bytes, one decimal only when it is not zero) */
    public static function formatMegabytes(int $bytes): string
    {
        $megabytes = round($bytes / (1024 * 1024), 1);
        return ($megabytes === floor($megabytes) ? (string)(int)$megabytes : number_format($megabytes, 1, '.', '')) . ' MB';
    }

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic($this->sizeBytes . ':' . $this->maxScannableFileBytes . ':' . ($this->previousVersionNumber ?? 0));
    }
}
