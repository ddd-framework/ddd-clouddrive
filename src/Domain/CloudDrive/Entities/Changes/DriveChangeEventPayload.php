<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Changes;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Domain\CloudDrive\Entities\Transfers\DriveTransferredNodes;

/**
 * The payload of the two change events that carry more than a node: TRANSFER_PREPARED (the transfer
 * and its id mapping) and SPACE_ERASED (the space key and the ids of the erased nodes, kept after the space's rows are
 * gone). The host's feed consumer reads it; every other event has none.
 */
class DriveChangeEventPayload extends ValueObject
{
    /** @var int|null TRANSFER_PREPARED: the transfer */
    public ?int $driveTransferId = null;

    /** @var int|null TRANSFER_PREPARED: the space the nodes come from */
    public ?int $sourceDriveSpaceId = null;

    /** @var int|null TRANSFER_PREPARED: the space the nodes were written into */
    public ?int $targetDriveSpaceId = null;

    /** @var DriveTransferredNodes|null TRANSFER_PREPARED: `{sourceDriveNodeId, targetDriveNodeId}` per node */
    public ?DriveTransferredNodes $transferredNodes = null;

    /** @var string|null SPACE_ERASED: the key of the erased space */
    public ?string $spaceKey = null;

    /** @var int|null SPACE_ERASED: the erased space */
    public ?int $driveSpaceId = null;

    /** @var int[]|null SPACE_ERASED: every node the space held */
    public ?array $driveNodeIds = null;
}
