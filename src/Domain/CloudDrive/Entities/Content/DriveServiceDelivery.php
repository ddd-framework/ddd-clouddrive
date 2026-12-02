<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Content;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Infrastructure\Base\DateTime\DateTime;

/**
 * A delivery of the drive service (E3 `POST /deliveries`, K13 `POST /system/blobs/{id}/deliveries`): the internal byte
 * path `/drive-content/deliveries?token=…` (60 s, bound to the calling host) the host streams with its credential or
 * hands to its nginx by `X-Accel-Redirect`. Never a browser's URL.
 */
class DriveServiceDelivery extends ValueObject
{
    /** @var string The service's internal path with the delivery token in its query */
    public string $url = '';

    public ?DateTime $expiresAt = null;
}
