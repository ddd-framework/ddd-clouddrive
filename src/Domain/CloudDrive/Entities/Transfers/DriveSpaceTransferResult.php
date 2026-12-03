<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Transfers;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeBulkSkip;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeBulkSkips;

/**
 * What a transfer to another space did: the nodes it moved (source id → target id), the ones it left with the reason;
 * `isQueued` when it runs as a job (`CloudDrive.settings.asyncTransfer`) and nothing is done yet.
 */
class DriveSpaceTransferResult extends ValueObject
{
    public const string STATE_QUEUED = 'QUEUED';
    public const string STATE_PREPARED = 'PREPARED';
    public const string STATE_FINALIZED = 'FINALIZED';
    public const string STATE_FAILED = 'FAILED';

    /** @var bool The transfer runs as a job of the service (= state QUEUED); TRANSFER_PREPARED follows in the feed */
    public bool $isQueued = false;

    /** @var int|null The transfer's record in the service (H3, H4) */
    public ?int $driveTransferId = null;

    /** @var string|null QUEUED, PREPARED (step 1 done: target written, source locked), FINALIZED, FAILED */
    public ?string $state = null;

    /** @var string|null Why a transfer FAILED */
    public ?string $failureReason = null;

    /** @var int Given nodes moved (not their subtrees) */
    public int $processedCount = 0;

    public int $fileCount = 0;

    public int $folderCount = 0;

    public DriveTransferredNodes $transferredNodes;

    public DriveNodeBulkSkips $skipped;

    public function __construct()
    {
        parent::__construct();
        $this->transferredNodes = new DriveTransferredNodes();
        $this->skipped = new DriveNodeBulkSkips();
    }

    /** @param string|null $reasonCode One of the DriveNodeBulkSkip::REASON_* codes */
    public function addSkip(int $driveNodeId, string $reason, ?string $reasonCode = null): void
    {
        $driveNodeBulkSkip = new DriveNodeBulkSkip();
        $driveNodeBulkSkip->driveNodeId = $driveNodeId;
        $driveNodeBulkSkip->reasonCode = $reasonCode;
        $driveNodeBulkSkip->reason = $reason;
        $this->skipped->add($driveNodeBulkSkip);
    }

    public function addTransferredNode(int $sourceDriveNodeId, int $targetDriveNodeId): void
    {
        $driveTransferredNode = new DriveTransferredNode();
        $driveTransferredNode->sourceDriveNodeId = $sourceDriveNodeId;
        $driveTransferredNode->targetDriveNodeId = $targetDriveNodeId;
        $this->transferredNodes->add($driveTransferredNode);
    }
}
