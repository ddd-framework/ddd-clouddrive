<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Versions;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItem;

/**
 * The answer of a file write (F5 complete, F7 copy) or of a node change shaped like it (C11 metadata): the written
 * node (or the current one when the compare and set was lost), its list item as the service built it (scan status of
 * the shown version; null from a service that answers none), whether it was lost and why
 */
class DriveNodeWriteAnswer extends ValueObject
{
    public ?DriveNode $driveNode = null;

    /** @var DriveNodeListItem|null The node's list item of the same answer (`scanStatus`, …); names and URLs not filled */
    public ?DriveNodeListItem $item = null;

    public bool $isConflict = false;

    public ?string $conflictReason = null;

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic((string)($this->driveNode?->id ?? 0));
    }
}
