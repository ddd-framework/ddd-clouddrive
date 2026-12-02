<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Uploads;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Infrastructure\Base\DateTime\DateTime;
use DDD\Presentation\Base\OpenApi\Attributes\Ignore;

/**
 * A reserved upload: the blob that will hold the bytes and how to send them to the backend — in one request
 * (`PUT …/uploads/{driveBlobId}/content`) or in parts (`PUT …/uploads/{driveBlobId}/parts/{partNumber}`, each part
 * `partSizeBytes`, the last one smaller), then complete it. The drive service (F1, F2, K9, K15, K17) adds where the
 * host streams those bytes: `uploadUrl` (F3) or `partUploadUrlPrefix` (F4) with the upload token for `X-Drive-Token`
 * They are the host's: the host's own answer to a browser drops them, and the API schema leaves them
 * out (`#[Ignore]`).
 */
class DriveUploadReservation extends ValueObject
{
    public int $driveBlobId = 0;

    public int $sizeBytes = 0;

    /** @var string|null F3 `/drive-content/uploads/content` for a single PUT (the host's, never a browser's) */
    #[Ignore]
    public ?string $uploadUrl = null;

    /** @var string|null F4 `/drive-content/uploads/parts`; a part goes to `<prefix>/<partNumber>` */
    #[Ignore]
    public ?string $partUploadUrlPrefix = null;

    /** @var string|null The upload token, sent as `X-Drive-Token` with the host's credential (never in a URL, never to a browser) */
    #[Ignore]
    public ?string $uploadToken = null;

    /** @var DateTime|null When the upload token expires */
    public ?DateTime $uploadUrlExpiresAt = null;

    public bool $isMultipart = false;

    public int $partSizeBytes = 0;

    public int $partCount = 0;


    /** @var int[] Parts of a multipart upload the store holds already (a resumed upload sends only the others) */
    public array $uploadedPartNumbers = [];

    /** @var bool The space holds the same content already (by its SHA-256): nothing has to be sent */
    public bool $isContentKnown = false;
}
