<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\AI\Transfers;

use DDD\Domain\AI\Entities\Drives\AgentDrivePath;
use DDD\Domain\Base\Entities\ValueObject;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Remote\DriveServiceCall;

/**
 * One Drive→Drive copy of `copyFiles` (F7), checked and ready to send: its source, the target's newest version it is
 * written on top of, and the call that writes it (sent side by side with the other copies of the batch)
 */
class DriveCopyOfSource extends ValueObject
{
    /** The source as the tool named it */
    public AgentDrivePath $sourcePath;

    /** The source's node, with the released version that is copied (`currentVersionId`) */
    public DriveNode $sourceNode;

    /** @var int|null The target's newest version before the copy (compare and swap), null for a new file */
    public ?int $previousVersionId = null;

    /** The F7 call of the copy */
    public DriveServiceCall $driveServiceCall;

    public function uniqueKey(): string
    {
        // two copies of one source in one batch are two copies
        return static::uniqueKeyStatic(spl_object_id($this) . '');
    }
}
