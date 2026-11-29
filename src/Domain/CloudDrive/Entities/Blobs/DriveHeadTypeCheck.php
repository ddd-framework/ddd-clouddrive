<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Blobs;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * The content type of a file from its first bytes and the type policy's refusal of it.
 */
class DriveHeadTypeCheck extends ValueObject
{
    /** @var string The detected content type */
    public string $contentType = '';

    /** @var string|null Why the type policy refuses the file; null = allowed */
    public ?string $refusalReason = null;

    public static function create(string $contentType, ?string $refusalReason): static
    {
        $driveHeadTypeCheck = new static();
        $driveHeadTypeCheck->contentType = $contentType;
        $driveHeadTypeCheck->refusalReason = $refusalReason;
        return $driveHeadTypeCheck;
    }
}
