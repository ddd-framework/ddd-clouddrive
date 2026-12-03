<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Spaces\Offers;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * @property DriveSpaceOfferListItem[] $elements
 * @method DriveSpaceOfferListItem[] getElements()
 * @method DriveSpaceOfferListItem|null getByUniqueKey(string $uniqueKey)
 */
class DriveSpaceOfferListItems extends ObjectSet
{
}
