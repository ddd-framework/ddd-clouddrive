<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Nodes;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * A node a bulk action (move, trash, restore, purge, empty trash, copy, transfer) left as it was: `reasonCode` for a
 * screen to translate, `reason` readable
 */
class DriveNodeBulkSkip extends ValueObject
{
    public const string REASON_NOT_FOUND = 'NOT_FOUND';
    public const string REASON_TRASHED = 'TRASHED';
    public const string REASON_NOT_TRASHED = 'NOT_TRASHED';
    public const string REASON_TRASHED_WITH_FOLDER = 'TRASHED_WITH_FOLDER';
    public const string REASON_INTO_ITSELF = 'INTO_ITSELF';
    public const string REASON_NAME_TAKEN = 'NAME_TAKEN';
    public const string REASON_ROOT_FOLDER = 'ROOT_FOLDER';
    public const string REASON_LOCKED = 'LOCKED';
    public const string REASON_HOLDS_LIVE_NODE = 'HOLDS_LIVE_NODE';
    public const string REASON_NOT_RELEASED = 'NOT_RELEASED';
    public const string REASON_BLOCKED = 'BLOCKED';
    public const string REASON_CONTENT_MISSING = 'CONTENT_MISSING';
    public const string REASON_QUOTA_EXCEEDED = 'QUOTA_EXCEEDED';
    public const string REASON_TOO_LARGE = 'TOO_LARGE';
    public const string REASON_TYPE_POLICY = 'TYPE_POLICY';
    public const string REASON_TOO_MANY = 'TOO_MANY';
    public const string REASON_INVALID = 'INVALID';

    public int $driveNodeId = 0;

    /** @var string|null One of the REASON_* codes (null from a service before 0.1.1) */
    public ?string $reasonCode = null;

    public string $reason = '';

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic((string)$this->driveNodeId);
    }
}
