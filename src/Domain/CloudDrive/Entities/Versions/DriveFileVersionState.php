<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Versions;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Infrastructure\Base\DateTime\DateTime;

/**
 * A version with the state of its blob (D5 `POST /versions/query`): what a caller polls instead of reading the blob
 * itself (blobs are SYSTEM only, K10)
 */
class DriveFileVersionState extends ValueObject
{
    public DriveFileVersion $driveFileVersion;

    public int $driveNodeId = 0;

    /** @var string|null {@see \DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob} STATE_* */
    public ?string $blobState = null;

    /** @var string|null Why the blob is in its state (`SCAN_INFECTED`, `TYPE_POLICY` …) */
    public ?string $blobStateReasonCode = null;

    /**
     * @var string|null Which verdict released the blob: `OWN_SCAN` (the drive's malware scan), `PROVIDER` (the
     *     provider's check of a copy from a connected drive), null (not released, released without a verdict, or a
     *     drive service before the field)
     */
    public ?string $scanVerdictOrigin = null;

    /** @var DateTime|null When the blob was created */
    public ?DateTime $blobCreatedAt = null;

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic((string)($this->driveFileVersion->id ?? 0));
    }
}
