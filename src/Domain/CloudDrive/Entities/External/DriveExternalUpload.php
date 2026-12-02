<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\External;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Domain\CloudDrive\Entities\Uploads\DriveUploadReservation;
use DDD\Infrastructure\Base\DateTime\DateTime;

/**
 * An upload into a blob of an EXTERNAL space as the drive service reserved it (K9, K15, K17): the reservation a
 * browser may see, and the byte targets with the upload token the host keeps for itself (the bytes
 * pass the host, the token never reaches a browser).
 */
class DriveExternalUpload extends ValueObject
{
    /** @var DriveUploadReservation The reservation (blob id, size, parts, parts held) */
    public DriveUploadReservation $reservation;

    /** @var string|null `/drive-content/uploads/content` for a single PUT (F3) */
    public ?string $uploadUrl = null;

    /** @var string|null `/drive-content/uploads/parts`; a part goes to `<prefix>/<partNumber>` (F4) */
    public ?string $partUploadUrlPrefix = null;

    /** @var string|null The upload token, sent as `X-Drive-Token` */
    public ?string $uploadToken = null;

    public ?DateTime $uploadUrlExpiresAt = null;

    public function getDriveBlobId(): int
    {
        return $this->reservation->driveBlobId;
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic((string)$this->reservation->driveBlobId);
    }
}
