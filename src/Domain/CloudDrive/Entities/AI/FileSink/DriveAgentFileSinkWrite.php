<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\AI\FileSink;

use DDD\Domain\AI\Entities\Files\AgentStoredFile;
use DDD\Domain\Base\Entities\ValueObject;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;

/**
 * One write of the agent file sink: the answer for the tool and the node the drive wrote (null when nothing was
 * written), so the scan wait after it reads the node's state without looking the node up by its path again
 */
class DriveAgentFileSinkWrite extends ValueObject
{
    /** @var AgentStoredFile The answer for the tool */
    public AgentStoredFile $agentStoredFile;

    /** @var DriveNode|null The written node; null when the drive refused the file or kept another version */
    public ?DriveNode $writtenNode = null;

    public static function create(AgentStoredFile $agentStoredFile, ?DriveNode $writtenNode = null): static
    {
        $driveAgentFileSinkWrite = new static();
        $driveAgentFileSinkWrite->agentStoredFile = $agentStoredFile;
        $driveAgentFileSinkWrite->writtenNode = $writtenNode;
        return $driveAgentFileSinkWrite;
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic((string)spl_object_id($this));
    }
}
