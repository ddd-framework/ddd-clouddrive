<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Spaces;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * How a space list shows a space: its group code, its name, the group's label and where it nests in the group
 * ({@see \DDD\Domain\CloudDrive\Services\DriveSpacesService::buildSpaceLabel()}, once per space and request)
 */
class DriveSpaceLabel extends ValueObject
{
    /** @var string|null The group code for ordering and icons (an anchor's group, `LIBRARY`, `TESTS`, `UNASSIGNED`, the kind in upper case); null = no group */
    public ?string $displayGroup = null;

    /** @var string The name a picker shows */
    public string $displayName = '';

    /** @var string|null The translated label of the group; null = none */
    public ?string $groupLabel = null;

    /** @var DriveSpaceNesting|null Where the space nests inside its group; null = on its own */
    public ?DriveSpaceNesting $nesting = null;

    public static function create(?string $displayGroup, string $displayName, ?string $groupLabel, ?DriveSpaceNesting $nesting = null): static
    {
        $driveSpaceLabel = new static();
        $driveSpaceLabel->displayGroup = $displayGroup;
        $driveSpaceLabel->displayName = $displayName;
        $driveSpaceLabel->groupLabel = $groupLabel;
        $driveSpaceLabel->nesting = $nesting;
        return $driveSpaceLabel;
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic((string)spl_object_id($this));
    }
}
