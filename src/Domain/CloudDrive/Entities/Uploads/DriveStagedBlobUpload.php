<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Uploads;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Infrastructure\Base\DateTime\DateTime;

/**
 * The upload of one staged blob of a working copy (I8): the runner PUTs to I16 (whole) or I17 (parts) and completes
 * with I18, each with the working-copy token in `X-Drive-Token` (its transfer proxy adds the host's credential).
 */
class DriveStagedBlobUpload extends ValueObject
{
    public int $driveBlobId = 0;

    public int $sizeBytes = 0;

    /** @var bool The bytes are known already (same SHA-256 released in the space): nothing to send */
    public bool $isContentKnown = false;

    public bool $isMultipart = false;

    public int $partSizeBytes = 0;

    public int $partCount = 0;

    /** @var string|null I16 `/drive-content/workingCopies/blobs/<id>/content` */
    public ?string $contentUrl = null;

    /** @var string|null I17 prefix `/drive-content/workingCopies/blobs/<id>/parts`; a part goes to `<prefix>/<partNumber>` */
    public ?string $partUrlPrefix = null;

    /** @var string|null I18 `/drive-content/workingCopies/blobs/<id>/complete` */
    public ?string $completeUrl = null;

    /** @var string|null Sent as `X-Drive-Token` */
    public ?string $workingCopyToken = null;

    public ?DateTime $expiresAt = null;
}
