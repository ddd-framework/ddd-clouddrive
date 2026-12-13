<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\AI\FileSink;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * One of the host's write slots of the agent file sink (`CloudDrive.settings.agentFileSink.maxConcurrentWrites`): the
 * cache lock a store holds while it writes to the drive, released with its own token when the store ends
 */
class DriveAgentFileSinkWriteSlot extends ValueObject
{
    /** @var string The lock key of the slot */
    public string $lockKey = '';

    /** @var string The token the lock was taken with (released only with it) */
    public string $lockToken = '';

    public static function create(string $lockKey, string $lockToken): static
    {
        $driveAgentFileSinkWriteSlot = new static();
        $driveAgentFileSinkWriteSlot->lockKey = $lockKey;
        $driveAgentFileSinkWriteSlot->lockToken = $lockToken;
        return $driveAgentFileSinkWriteSlot;
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic($this->lockKey);
    }
}
