<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Spaces\Offers;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * A space the host offers the caller before it exists (e.g. the caller's own space): the space list shows it as an
 * entry of its group, and the first time the caller opens it the host creates it
 * ({@see \DDD\Domain\CloudDrive\Services\Anchors\DriveSpaceAnchorsService::findSpaceOffers()},
 * {@see \DDD\Domain\CloudDrive\Services\Anchors\DriveSpaceAnchorsService::createOfferedSpace()}). Once the space exists
 * the offer names it: its list item carries the offer's key, label and group and stands first in its group.
 *
 * The label is an English template with `%placeholder%` values, translated by the package like an anchor's label. An
 * offer may nest under an entry of its group like an anchored space ({@see self::nestUnder()}): it is listed there, in
 * its rank; an offer on its own stands first in its group (the caller's own space).
 */
class DriveSpaceOffer extends ValueObject
{
    /** @var string The offer's key, stable for the caller (`[A-Za-z0-9_-]{1,64}`, e.g. `personal`): the route opens it by this key */
    public string $offerKey = '';

    /**
     * @var string|null The key of the space the offer stands for once it exists (e.g. `agentSpace:12`); null while the
     * host cannot name it yet (the record behind it does not exist either)
     */
    public ?string $spaceKey = null;

    /** @var string The label of the entry as an English template (e.g. `My space`) */
    public string $labelTemplate = '';

    /** @var array<string, string> The values of the label's placeholders */
    public array $labelPlaceholders = [];

    /** @var string|null The group code the entry is listed under (as `DriveSpaceListItem::$displayGroup`); null = no group */
    public ?string $displayGroup = null;

    /** @var string|null The entry the offered space nests under inside its group (e.g. `parent:12`, as {@see \DDD\Domain\CloudDrive\Entities\Spaces\Anchors\DriveSpaceAnchor::nestUnder()}); null = on its own */
    public ?string $parentGroupKey = null;

    /** @var string|null The name of that entry (a plain name, not translated) */
    public ?string $parentLabel = null;

    /** @var string|null A code of the space's role under the entry (for icons, e.g. SHARED) */
    public ?string $roleKey = null;

    /** @var string|null The name of the space under the entry as an English template (e.g. `%name%`) */
    public ?string $roleLabelTemplate = null;

    /** @var array<string, string> The values of the role label's placeholders */
    public array $roleLabelPlaceholders = [];

    /** @var int The order of the space under its entry (lower first) */
    public int $sortRank = 0;

    /** @var string The pattern an offer key matches */
    public const string OFFER_KEY_PATTERN = '/^[A-Za-z0-9_-]{1,64}$/';

    /** @param array<string, string> $labelPlaceholders */
    public static function create(string $offerKey, ?string $spaceKey, string $labelTemplate, array $labelPlaceholders = [], ?string $displayGroup = null): static
    {
        $driveSpaceOffer = new static();
        $driveSpaceOffer->offerKey = $offerKey;
        $driveSpaceOffer->spaceKey = $spaceKey;
        $driveSpaceOffer->labelTemplate = $labelTemplate;
        $driveSpaceOffer->labelPlaceholders = $labelPlaceholders;
        $driveSpaceOffer->displayGroup = $displayGroup;
        return $driveSpaceOffer;
    }

    /** Nests the offered space under an entry of its group (e.g. a child record's space under its parent record) */
    public function nestUnder(string $parentGroupKey, string $parentLabel, string $roleKey, string $roleLabelTemplate, array $roleLabelPlaceholders = [], int $sortRank = 0): static
    {
        $this->parentGroupKey = $parentGroupKey;
        $this->parentLabel = $parentLabel;
        $this->roleKey = $roleKey;
        $this->roleLabelTemplate = $roleLabelTemplate;
        $this->roleLabelPlaceholders = $roleLabelPlaceholders;
        $this->sortRank = $sortRank;
        return $this;
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic($this->offerKey);
    }
}
