<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Captions;

use DDD\Domain\Base\Entities\ValueObject;

/** A picture the drive service offers for a caption (K19): its current version, its blob and its caption, if any */
class DriveCaptionCandidate extends ValueObject
{
    public int $driveNodeId = 0;

    public int $driveSpaceId = 0;

    public int $driveFileVersionId = 0;

    /** @var int The blob the caption is written for (K20 refuses another one) */
    public int $driveBlobId = 0;

    /** @var string The file's name (foreign: shown escaped) */
    public string $name = '';

    public string $contentType = '';

    /** @var bool The PREVIEW is READY too */
    public bool $hasPreview = false;

    /** @var DriveCaption|null The caption it has (only with `includeCaptioned`) */
    public ?DriveCaption $caption = null;

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic((string)$this->driveNodeId);
    }
}
