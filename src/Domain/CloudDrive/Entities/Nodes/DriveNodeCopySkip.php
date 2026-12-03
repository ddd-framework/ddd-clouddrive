<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Nodes;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * A node inside a copied folder that was left out, and why.
 */
class DriveNodeCopySkip extends ValueObject
{
    public int $driveNodeId = 0;

    /** @var string Its path in the source space */
    public string $path = '';

    /** @var string One of `DriveNodeCopyResult::REASON_*` */
    public string $reasonCode = '';

    public string $reason = '';

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic((string)$this->driveNodeId);
    }
}
