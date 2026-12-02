<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\AI\Transfers;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use stdClass;

/**
 * A file of our drive as the source of a transfer into an external drive: its name, the node and the released version
 * whose bytes go (read them with D4 `GET /nodes/{driveNodeId}/bytes?versionId=…`), and the facts of its blob as D5
 * answers them (`driveBlob` carries id, state, size and hash; no storage key: the client never reads the store).
 */
class DriveTransferSource extends ValueObject
{
    public string $name = '';

    public ?int $driveNodeId = null;

    public ?int $driveFileVersionId = null;

    public ?DriveBlob $driveBlob = null;

    public static function of(string $name, DriveBlob $driveBlob, ?int $driveNodeId = null, ?int $driveFileVersionId = null): static
    {
        $driveTransferSource = new static();
        $driveTransferSource->name = $name;
        $driveTransferSource->driveBlob = $driveBlob;
        $driveTransferSource->driveNodeId = $driveNodeId;
        $driveTransferSource->driveFileVersionId = $driveFileVersionId;
        return $driveTransferSource;
    }

    /** From a version state of D5 (`driveFileVersion`, `blobState`, `blobStateReasonCode`) */
    public static function ofVersionState(string $name, int $driveNodeId, stdClass $versionState): static
    {
        $driveFileVersion = $versionState->driveFileVersion ?? new stdClass();
        $driveBlob = new DriveBlob();
        $driveBlob->id = (int)($driveFileVersion->driveBlobId ?? 0);
        $driveBlob->driveSpaceId = isset($driveFileVersion->driveSpaceId) ? (int)$driveFileVersion->driveSpaceId : null;
        $driveBlob->state = isset($versionState->blobState) ? (string)$versionState->blobState : null;
        $driveBlob->stateReasonCode = isset($versionState->blobStateReasonCode) ? (string)$versionState->blobStateReasonCode : null;
        $driveBlob->sizeBytes = isset($driveFileVersion->sizeBytes) ? (int)$driveFileVersion->sizeBytes : null;
        $driveBlob->sha256 = isset($driveFileVersion->sha256) ? (string)$driveFileVersion->sha256 : null;
        $driveBlob->contentType = isset($driveFileVersion->contentType) ? (string)$driveFileVersion->contentType : null;
        return static::of($name, $driveBlob, $driveNodeId, (int)($driveFileVersion->id ?? 0) ?: null);
    }
}
