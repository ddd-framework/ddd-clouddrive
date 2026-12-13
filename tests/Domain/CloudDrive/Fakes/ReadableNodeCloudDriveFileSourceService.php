<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\Fakes;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\Files\CloudDriveFileSourceService;
use DDD\Infrastructure\Exceptions\NotFoundException;

/**
 * The drive file source over one node the caller may read (no node or space lookup at the service); every other id
 * is "not found". The derivative read goes to the drive service as usual.
 */
class ReadableNodeCloudDriveFileSourceService extends CloudDriveFileSourceService
{
    public function __construct(public DriveNode $readableDriveNode)
    {
    }

    protected function requireReadableFileNode(string $id): DriveNode
    {
        if ($id !== (string)$this->readableDriveNode->id) {
            throw new NotFoundException(sprintf('drive/%s was not found.', $id));
        }
        return $this->readableDriveNode;
    }

    protected function requireReadableSpaceOfNode(DriveNode $driveNode, string $id): DriveSpace
    {
        $driveSpace = new DriveSpace();
        $driveSpace->id = (int)$driveNode->driveSpaceId;
        $driveSpace->audience = DriveSpace::AUDIENCE_INTERNAL;
        return $driveSpace;
    }
}
