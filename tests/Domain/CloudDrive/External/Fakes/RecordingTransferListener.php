<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\External\Fakes;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodes;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\Transfers\DriveTransferLostLinks;
use DDD\Domain\CloudDrive\Entities\Transfers\DriveTransferredNodes;
use DDD\Domain\CloudDrive\Services\DriveSpaceTransferListener;
use RuntimeException;

/** A host's transfer listener: records the re-links, fails when the test says so */
class RecordingTransferListener implements DriveSpaceTransferListener
{
    /** @var string[] `<source space>-><target space> <source node>:<target node>,…` */
    public array $transferCalls = [];

    public bool $isFailing = false;

    /** @var \Throwable|null Thrown instead of the failure above (e.g. a busy drive service) */
    public ?\Throwable $failure = null;

    public function findLinksLostOnTransfer(DriveNodes $driveNodes, DriveSpace $targetDriveSpace): DriveTransferLostLinks
    {
        return new DriveTransferLostLinks();
    }

    public function onNodesTransferred(DriveNodes $driveNodes, DriveSpace $sourceDriveSpace, DriveSpace $targetDriveSpace, DriveTransferredNodes $driveTransferredNodes): void
    {
        if ($this->isFailing) {
            throw $this->failure ?? new RuntimeException('the host could not re-link');
        }
        $pairs = [];
        foreach ($driveTransferredNodes->getElements() as $driveTransferredNode) {
            $pairs[] = $driveTransferredNode->sourceDriveNodeId . ':' . $driveTransferredNode->targetDriveNodeId;
        }
        $this->transferCalls[] = (int)$sourceDriveSpace->id . '->' . (int)$targetDriveSpace->id . ' ' . implode(',', $pairs);
    }
}
