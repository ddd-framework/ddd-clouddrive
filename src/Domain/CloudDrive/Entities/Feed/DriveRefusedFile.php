<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Feed;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;

/**
 * A version the drive refused after its write (the feed's `BLOCKED` event: malware found, the type rules, too large for
 * the scan), as the host's {@see \DDD\Domain\CloudDrive\Services\DriveRefusedFileListenerInterface} gets it to tell the owner.
 * The scan runs after every write into the drive, so a refusal is known only later.
 */
class DriveRefusedFile extends ValueObject
{
    public int $driveSpaceId = 0;

    public ?int $driveNodeId = null;

    public int $driveFileVersionId = 0;

    public ?int $versionNumber = null;

    /** @var string|null The file's path in its space (written by people, also by third parties: show it escaped) */
    public ?string $path = null;

    /** @var string|null Who wrote the version (principal key `account:<id>`, `system:<job>`) */
    public ?string $authorPrincipalKey = null;

    /** @var string|null The person an agent wrote it for (the owner to tell), null when the author acted for itself */
    public ?string $onBehalfOfPrincipalKey = null;

    /** @var string|null Why: `SCAN_INFECTED`, `TYPE_POLICY`, `SCAN_TOO_LARGE` … ({@see DriveBlob::STATE_REASON_CODES}); null when it could not be read */
    public ?string $reasonCode = null;

    /** @var string|null The origin of the version (UPLOAD, AGENT, COPY, IMPORT, MIGRATED) */
    public ?string $origin = null;

    /** The principal to tell: the person an agent wrote it for, else its author */
    public function findOwnerPrincipalKey(): ?string
    {
        return $this->onBehalfOfPrincipalKey ?? $this->authorPrincipalKey;
    }

    /** Why the file was refused, for people ({@see DriveBlob::buildReadableStateReason()}) */
    public function findReadableReason(): string
    {
        return DriveBlob::buildReadableStateReason(null, $this->reasonCode) ?? 'refused by the drive';
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic((string)$this->driveFileVersionId);
    }
}
