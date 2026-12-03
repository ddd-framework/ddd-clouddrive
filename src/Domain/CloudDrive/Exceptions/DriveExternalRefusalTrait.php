<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Exceptions;

/**
 * The one error shape of a connected drive's place: `{"error": "…", "reasonCode": "…", "agentConnectionId": 41,
 * "driveSpaceId": 101, "driveExternalItemId": 7}` (the item null when the refusal concerns the place). The HTTP status
 * comes from the exception class; a screen decides by `reasonCode` alone ({@see DriveExternalSpaceUnavailableException},
 * {@see DriveExternalNotFoundAtProviderException}, {@see DriveExternalAccessDeniedAtProviderException},
 * {@see DriveExternalProviderUnavailableException}).
 */
trait DriveExternalRefusalTrait
{
    /** @var int|null The connection of the space */
    public ?int $agentConnectionId = null;

    /** @var int|null The external space */
    public ?int $driveSpaceId = null;

    /** @var int|null The mirror item (folder or file) the refusal concerns; null for the place itself */
    public ?int $driveExternalItemId = null;

    public static function forReason(string $reasonCode, string $message, ?int $agentConnectionId, ?int $driveSpaceId, ?int $driveExternalItemId = null): static
    {
        $exception = new static($message);
        $exception->reasonCode = $reasonCode;
        $exception->agentConnectionId = $agentConnectionId;
        $exception->driveSpaceId = $driveSpaceId;
        $exception->driveExternalItemId = $driveExternalItemId;
        return $exception;
    }
}
