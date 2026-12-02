<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\External;

use DDD\Domain\CloudDrive\Entities\Content\DriveContentDelivery;
use DDD\Infrastructure\Base\DateTime\DateTime;

/**
 * What the host's content route serves for a content token of an external item, checked for the token's account just
 * now: the facts of {@see DriveContentDelivery}, the blob of the EXTERNAL space and whether the PDF rendition is
 * meant. The route asks K13 for the delivery (`isOfficeRendition` for the rendition K14 made) on every fetch and
 * streams it (`deliveryMode` `stream`) or hands it to its nginx (`x-accel`); a caller that asked K13 itself may keep
 * the path in {@see $deliveryUrl}.
 */
class DriveExternalContentDelivery extends DriveContentDelivery
{
    /** @var string The service's delivery path with its token (relative to the service's base URL) */
    public string $deliveryUrl = '';

    public ?DateTime $deliveryExpiresAt = null;

    /** @var int The blob of the EXTERNAL space behind the delivery */
    public int $driveBlobId = 0;

    /** @var bool The PDF rendition of the blob (K14) is delivered, not its bytes */
    public bool $isOfficeRendition = false;
}
