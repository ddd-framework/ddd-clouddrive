<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\External;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;

/**
 * Where the bytes of one external item at its current revision in one format stand in our store
 * ({@see \DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveContentService::findOrStartMaterialization()}): the
 * rendition row that points at the blob of the intake, and that blob's state. RELEASED: the bytes may be served;
 * SCAN_PENDING: the intake still checks them (the bytes are stored, nothing is fetched from the provider again; ask
 * again); REFUSED: the intake blocked them or its scan could not run ({@see $driveBlob} says why).
 */
class DriveExternalMaterialization extends ValueObject
{
    public const string STATE_RELEASED = 'RELEASED';
    public const string STATE_SCAN_PENDING = 'SCAN_PENDING';
    public const string STATE_REFUSED = 'REFUSED';

    /** @var string[] The blob states the intake has not decided yet: the scan is still to come or running */
    public const array UNDECIDED_BLOB_STATES = [DriveBlob::STATE_UPLOADING, DriveBlob::STATE_STAGED, DriveBlob::STATE_PENDING];

    /** @var string RELEASED, SCAN_PENDING or REFUSED */
    public string $state = self::STATE_SCAN_PENDING;

    /** @var DriveExternalRendition The rendition row of the item, revision and format (written at the first fetch) */
    public DriveExternalRendition $driveExternalRendition;

    /** @var DriveBlob|null The blob the rendition points at, as the drive service answered it just now */
    public ?DriveBlob $driveBlob = null;

    /** @var bool True when this call fetched the bytes from the provider; false when a stored rendition answered */
    public bool $isFetchedNow = false;

    public static function fromRenditionAndBlob(DriveExternalRendition $driveExternalRendition, DriveBlob $driveBlob, bool $isFetchedNow): static
    {
        $driveExternalMaterialization = new static();
        $driveExternalMaterialization->driveExternalRendition = $driveExternalRendition;
        $driveExternalMaterialization->driveBlob = $driveBlob;
        $driveExternalMaterialization->isFetchedNow = $isFetchedNow;
        $driveExternalMaterialization->state = static::findStateOfBlob($driveBlob);
        return $driveExternalMaterialization;
    }

    /** RELEASED for a released blob, SCAN_PENDING while the intake has not decided, REFUSED otherwise */
    public static function findStateOfBlob(DriveBlob $driveBlob): string
    {
        if ($driveBlob->isReadableByPeople()) {
            return self::STATE_RELEASED;
        }
        return in_array((string)$driveBlob->state, self::UNDECIDED_BLOB_STATES, true) ? self::STATE_SCAN_PENDING : self::STATE_REFUSED;
    }

    /**
     * Whether a blob in this state is kept as the item's rendition: released, still in its scan, blocked (the same
     * bytes would be blocked again) or waiting for a scan the maintenance repeats. An upload that failed or a blob
     * being purged is not kept: the next call fetches the bytes again.
     */
    public static function isBlobKeptAsRendition(DriveBlob $driveBlob): bool
    {
        return !in_array((string)$driveBlob->state, [DriveBlob::STATE_FAILED, DriveBlob::STATE_PURGING], true);
    }

    public function isReleased(): bool
    {
        return $this->state === self::STATE_RELEASED;
    }

    public function isScanPending(): bool
    {
        return $this->state === self::STATE_SCAN_PENDING;
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic((string)spl_object_id($this));
    }
}
