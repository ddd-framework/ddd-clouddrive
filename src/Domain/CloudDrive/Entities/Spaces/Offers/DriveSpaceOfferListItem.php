<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Spaces\Offers;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * An offered space that does not exist yet, as a space list shows it (`offeredSpaces` of `GET …/spaces/list`): its
 * name, its group and where it stands among the listed spaces. Opening it (`POST …/spaceOffers/{offerKey}/open`)
 * creates the space; from then on the list names it as a space with {@see \DDD\Domain\CloudDrive\Entities\Spaces\DriveSpaceListItem::$offerKey}.
 */
class DriveSpaceOfferListItem extends ValueObject
{
    /** @var string The offer's key ({@see DriveSpaceOffer::$offerKey}) */
    public string $offerKey = '';

    /** @var string The name to show (the offer's label in the caller's language) */
    public string $displayName = '';

    /** @var string|null The group a picker lists the entry under; null = no group */
    public ?string $groupLabel = null;

    /** @var string|null The code of that group (as `DriveSpaceListItem::$displayGroup`) */
    public ?string $displayGroup = null;

    /** @var string|null The entry it nests under inside its group (as `DriveSpaceListItem::$parentGroupKey`); null = on its own */
    public ?string $parentGroupKey = null;

    /** @var string|null The name of that entry */
    public ?string $parentLabel = null;

    /** @var string|null A code of its role under the entry */
    public ?string $roleKey = null;

    /** @var string|null Its name under the entry */
    public ?string $roleLabel = null;

    /** @var int Its order under the entry (lower first) */
    public int $sortRank = 0;

    /**
     * @var int Where the entry stands in the list's order: the number of listed spaces (`items`) before it (0 = first;
     * the number of items = after the last)
     */
    public int $listPosition = 0;

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic($this->offerKey);
    }
}
