<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Exceptions;

use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalItem;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalMaterialization;
use DDD\Infrastructure\Exceptions\BadRequestException;

/**
 * 400 of a connected drive's file whose bytes the drive's intake has not released: still in the malware scan
 * (`SCAN_PENDING`, with {@see $retryAfterSeconds}: ask again, nothing is fetched from the provider again), blocked by
 * the scan (`CONTENT_INFECTED`), blocked by the type policy or the scan's limits (`CONTENT_BLOCKED`), or the scan could
 * not run (`CONTENT_SCAN_FAILED`). {@see $stateReasonCode} is the blob's typed reason ({@see DriveBlob::STATE_REASON_CODES}).
 * Shape: {@see DriveExternalRefusalTrait}; a screen decides by `reasonCode`. The content route answers a pending scan
 * as a state (200, `state` PENDING), not with this exception; the agent's reads and the ZIP get it.
 *
 * @phpstan-consistent-constructor
 */
class DriveExternalContentNotReleasedException extends BadRequestException
{
    use DriveExternalRefusalTrait;

    public const string REASON_SCAN_PENDING = 'SCAN_PENDING';
    public const string REASON_CONTENT_INFECTED = 'CONTENT_INFECTED';
    public const string REASON_CONTENT_BLOCKED = 'CONTENT_BLOCKED';
    public const string REASON_CONTENT_SCAN_FAILED = 'CONTENT_SCAN_FAILED';
    public const array REASON_CODES = [self::REASON_SCAN_PENDING, self::REASON_CONTENT_INFECTED, self::REASON_CONTENT_BLOCKED, self::REASON_CONTENT_SCAN_FAILED];

    /** @var string SCAN_PENDING, CONTENT_INFECTED, CONTENT_BLOCKED or CONTENT_SCAN_FAILED */
    public string $reasonCode = self::REASON_CONTENT_BLOCKED;

    /** @var string|null The blob's typed reason (SCAN_INFECTED, TYPE_POLICY, SCAN_TOO_LARGE, …); null while pending */
    public ?string $stateReasonCode = null;

    /** @var int|null SCAN_PENDING only: after how many seconds to ask again */
    public ?int $retryAfterSeconds = null;

    /** The reason code a screen decides by for a blob of this state (pending, infected, blocked, scan failed) */
    public static function findReasonCodeOfBlob(DriveBlob $driveBlob): string
    {
        if (DriveExternalMaterialization::findStateOfBlob($driveBlob) === DriveExternalMaterialization::STATE_SCAN_PENDING) {
            return self::REASON_SCAN_PENDING;
        }
        if ($driveBlob->state === DriveBlob::STATE_BLOCKED) {
            return $driveBlob->findScanStatus() === DriveBlob::SCAN_STATUS_INFECTED ? self::REASON_CONTENT_INFECTED : self::REASON_CONTENT_BLOCKED;
        }
        return self::REASON_CONTENT_SCAN_FAILED;
    }

    /** The refusal of an item whose rendition blob is not released, with a sentence for people (never the raw state) */
    public static function forItemAndBlob(DriveExternalItem $driveExternalItem, DriveBlob $driveBlob, ?int $agentConnectionId, ?int $retryAfterSeconds = null): static
    {
        $reasonCode = static::findReasonCodeOfBlob($driveBlob);
        $name = (string)$driveExternalItem->displayName;
        $message = match ($reasonCode) {
            self::REASON_SCAN_PENDING => sprintf('"%s" is still being checked for malware; ask again in a few seconds.', $name),
            self::REASON_CONTENT_INFECTED => sprintf('"%s" cannot be opened: the malware check found malware in it.', $name),
            self::REASON_CONTENT_BLOCKED => sprintf('"%s" cannot be opened: it was blocked (%s).', $name, $driveBlob->findReadableStateReason() ?? 'refused by the checks of the drive'),
            default => sprintf('"%s" cannot be opened yet: its malware check could not run; it is checked again later.', $name),
        };
        $exception = static::forReason($reasonCode, $message, $agentConnectionId, (int)$driveExternalItem->driveSpaceId, (int)$driveExternalItem->id);
        $exception->stateReasonCode = $reasonCode === self::REASON_SCAN_PENDING ? null : ($driveBlob->stateReasonCode ?? null);
        $exception->retryAfterSeconds = $reasonCode === self::REASON_SCAN_PENDING ? $retryAfterSeconds : null;
        return $exception;
    }
}
