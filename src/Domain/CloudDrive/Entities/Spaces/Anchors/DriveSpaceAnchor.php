<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Spaces\Anchors;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * The record a space stands for (its anchor), as the host names it: the label of the space, its group in a space list
 * and where it nests there, or that the record is gone. Built by the host's
 * {@see \DDD\Domain\CloudDrive\Services\Anchors\DriveSpaceAnchorsService::resolveAnchor()}; the package turns it into the
 * list item's name, group and nesting, the stored title of the space and the clean-up of spaces whose record is gone.
 *
 * Texts are English templates with `%placeholder%` values ({@see self::$labelTemplate}, {@see self::$roleLabelTemplate},
 * {@see self::$parentLabel} is a plain name): the package translates them through
 * {@see \DDD\Domain\CloudDrive\Services\DriveSpacesService::translate()} in the caller's language, or in the language of
 * stored titles.
 *
 * Two anchor kinds every host knows are named here: a person's own space ({@see self::KIND_PERSON}) and the space a
 * whole audience shares ({@see self::KIND_SHARED_AUDIENCE}, e.g. all internal admins); a host adds its own kinds (a
 * World, a campaign, a restaurant, …).
 */
class DriveSpaceAnchor extends ValueObject
{
    /** @var string A person's own space (its record: the person's account) */
    public const string KIND_PERSON = 'PERSON';

    /** @var string The space a whole audience shares (e.g. every internal admin); its record names the audience */
    public const string KIND_SHARED_AUDIENCE = 'SHARED_AUDIENCE';

    /** @var string The host's code of the record's kind (`KIND_*` or the host's own, e.g. `WORLD`) */
    public string $anchorKind = '';

    /** @var int|null The record's id */
    public ?int $anchorId = null;

    /**
     * @var string|null The label of the space as an English template (e.g. `World · %name%`); null when the caller may
     * not read the record (the space shows its stored title) or the record is gone
     */
    public ?string $labelTemplate = null;

    /** @var array<string, string> The values of the label's placeholders */
    public array $labelPlaceholders = [];

    /** @var string|null The group code of the space in a list; null = the anchor kind */
    public ?string $displayGroup = null;

    /** @var bool The record is gone (deleted): the space shows "Deleted <kind> · <title>", the clean-up may erase it when empty */
    public bool $isGone = false;

    /** @var string|null Why the record counts as gone (e.g. `WORLD_DELETED`, `NO_ANCHOR_KEY`), for the clean-up's report */
    public ?string $goneReason = null;

    /** @var string|null The entry the space nests under inside its group (e.g. `world:12`); null = on its own */
    public ?string $parentGroupKey = null;

    /** @var string|null The name of that entry (a plain name, not translated) */
    public ?string $parentLabel = null;

    /** @var string|null A code of the space's role under the entry (for icons, e.g. INTERNAL, SHARED) */
    public ?string $roleKey = null;

    /** @var string|null The name of the space under the entry as an English template (e.g. `Internal`, `%name%`) */
    public ?string $roleLabelTemplate = null;

    /** @var array<string, string> The values of the role label's placeholders */
    public array $roleLabelPlaceholders = [];

    /** @var int The order of the space under its entry (lower first) */
    public int $sortRank = 0;

    /** An anchor whose record the caller reads: label and group */
    public static function withLabel(string $anchorKind, ?int $anchorId, string $labelTemplate, array $labelPlaceholders = [], ?string $displayGroup = null): static
    {
        $driveSpaceAnchor = new static();
        $driveSpaceAnchor->anchorKind = $anchorKind;
        $driveSpaceAnchor->anchorId = $anchorId;
        $driveSpaceAnchor->labelTemplate = $labelTemplate;
        $driveSpaceAnchor->labelPlaceholders = $labelPlaceholders;
        $driveSpaceAnchor->displayGroup = $displayGroup;
        return $driveSpaceAnchor;
    }

    /** An anchor whose record exists but the caller may not read: the space shows its stored title */
    public static function unreadable(string $anchorKind, ?int $anchorId): static
    {
        $driveSpaceAnchor = new static();
        $driveSpaceAnchor->anchorKind = $anchorKind;
        $driveSpaceAnchor->anchorId = $anchorId;
        return $driveSpaceAnchor;
    }

    /** An anchor whose record is gone */
    public static function gone(string $anchorKind, ?int $anchorId, string $goneReason): static
    {
        $driveSpaceAnchor = static::unreadable($anchorKind, $anchorId);
        $driveSpaceAnchor->isGone = true;
        $driveSpaceAnchor->goneReason = $goneReason;
        return $driveSpaceAnchor;
    }

    /** Nests the space under an entry of its group (e.g. a World with its spaces) */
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

    /** Whether the label can be shown: the record exists and the caller reads it */
    public function hasLabel(): bool
    {
        return !$this->isGone && $this->labelTemplate !== null;
    }

    public function getDisplayGroup(): string
    {
        return $this->displayGroup ?? $this->anchorKind;
    }
}
