<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Spaces\Offers;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * The spaces the host offers the caller ({@see DriveSpaceOffer}), by their offer key
 *
 * @property DriveSpaceOffer[] $elements
 * @method DriveSpaceOffer[] getElements()
 * @method DriveSpaceOffer|null getByUniqueKey(string $uniqueKey)
 */
class DriveSpaceOffers extends ObjectSet
{
    /** The offer of a key, null when the caller is offered none under it */
    public function findOfferOfKey(string $offerKey): ?DriveSpaceOffer
    {
        foreach ($this->getElements() as $driveSpaceOffer) {
            if ($driveSpaceOffer->offerKey === $offerKey) {
                return $driveSpaceOffer;
            }
        }
        return null;
    }
}
