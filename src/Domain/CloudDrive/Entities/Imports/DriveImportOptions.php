<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Imports;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * What the caller of an import knows and the drive cannot: whether the owner already said yes to this step, and
 * whether the target space is the caller's own drive.
 */
class DriveImportOptions extends ValueObject
{
    /** @var bool True when the owner consented to this copy (an agent's consent step, a person's own click) */
    public bool $hasOwnerConsent = false;

    /** @var bool True when the target space belongs to the caller alone (the own drive of an agent space) */
    public bool $isOwnDrive = false;

    /** @var string|null The working copy to mark for a pull besides the space's newest one */
    public ?string $workingCopyKey = null;

    /**
     * @var float|null Ignored: an import never waits for the malware scan inside its call (the scan is asynchronous; a
     *     file shows as being checked and has no content until the scan released it). Kept for callers that still set it
     */
    public ?float $scanWaitSeconds = null;

    /** @var int|null The connection a copy from a connected drive came through (stored on the version as a snapshot) */
    public ?int $importAgentConnectionId = null;

    /** @var string|null The provider of that connection (`AgentConnection::PROVIDER_*`, a snapshot that outlives it) */
    public ?string $importProvider = null;

    /**
     * @var int|null A copy from a connected drive whose provider checks files for malware itself: the limit to claim
     *     (F5 `providerMalwareScanMaxBytes`, {@see \DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveProviderMalwareScansService});
     *     sent only for the bytes as read (no metadata strip) and only to a service that announces the verdict; null = scanned
     */
    public ?int $providerMalwareScanMaxBytes = null;
}
