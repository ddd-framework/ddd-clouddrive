<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Versions;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;

/**
 * The answer of a file write (F5 complete, F7 copy): the written node (or the current one when the compare and set was
 * lost), whether it was lost and why
 */
class DriveNodeWriteAnswer extends ValueObject
{
    public ?DriveNode $driveNode = null;

    public bool $isConflict = false;

    public ?string $conflictReason = null;

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic((string)($this->driveNode?->id ?? 0));
    }
}
