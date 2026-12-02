<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\AI\Browser;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;

/**
 * What one write of the browser's file sink did on the drive service (F5's answer): the file, the version it wrote
 * (null when the content was the file's already), or the lost compare and set with its reason
 */
class DriveSinkWriteResult extends ValueObject
{
    public ?DriveNode $driveNode = null;

    /** @var int|null The version the write made; null when it made none (the same content) */
    public ?int $writtenVersionId = null;

    public bool $isConflict = false;

    public ?string $conflictReason = null;

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic((string)($this->driveNode?->id ?? '') . ':' . (string)$this->writtenVersionId);
    }
}
