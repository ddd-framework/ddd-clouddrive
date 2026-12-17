<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Content;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * @property DriveFileCard[] $elements
 * @method DriveFileCard[] getElements()
 */
class DriveFileCards extends ObjectSet
{
    /** @var string The pattern of a connected drive's reference a card is asked for (`external/<mirror item id>`) */
    public const string EXTERNAL_REFERENCE_PATTERN = '#^external/([1-9][0-9]{0,17})$#';

    /**
     * The cards of several reads (our drive's, a connected drive's) as one set in the order of the references asked,
     * each reference once; a reference no read answered is left out.
     *
     * @param string[] $references
     */
    public static function fromCardSetsInOrderOfReferences(array $references, ?DriveFileCards ...$driveFileCardSets): static
    {
        $driveFileCardsByReference = [];
        foreach ($driveFileCardSets as $driveFileCards) {
            if ($driveFileCards === null) {
                continue;
            }
            foreach ($driveFileCards->getElements() as $driveFileCard) {
                $driveFileCardsByReference[$driveFileCard->reference] ??= $driveFileCard;
            }
        }
        $orderedDriveFileCards = new static();
        foreach ($references as $reference) {
            $driveFileCard = $driveFileCardsByReference[trim((string)$reference)] ?? null;
            if ($driveFileCard !== null) {
                $orderedDriveFileCards->add($driveFileCard);
                unset($driveFileCardsByReference[trim((string)$reference)]);
            }
        }
        return $orderedDriveFileCards;
    }
}
