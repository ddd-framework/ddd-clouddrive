<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Spaces\Anchors;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * The stored title of one space brought in line with its record
 * ({@see \DDD\Domain\CloudDrive\Services\Anchors\DriveSpaceTitlesService}): the title before and after and the outcome
 * (`UPDATED`, `WOULD_UPDATE`, `UNCHANGED`, `NO_ANCHOR`)
 */
class DriveSpaceTitleChange extends ValueObject
{
    public int $driveSpaceId = 0;

    public string $spaceKind = '';

    public ?string $titleBefore = null;

    public ?string $titleAfter = null;

    /** @var string `DriveSpaceTitlesService::OUTCOME_*` */
    public string $outcome = '';

    public static function create(int $driveSpaceId, string $spaceKind, ?string $titleBefore, ?string $titleAfter, string $outcome): static
    {
        $driveSpaceTitleChange = new static();
        $driveSpaceTitleChange->driveSpaceId = $driveSpaceId;
        $driveSpaceTitleChange->spaceKind = $spaceKind;
        $driveSpaceTitleChange->titleBefore = $titleBefore;
        $driveSpaceTitleChange->titleAfter = $titleAfter;
        $driveSpaceTitleChange->outcome = $outcome;
        return $driveSpaceTitleChange;
    }

    public static function compareBySpaceId(DriveSpaceTitleChange $driveSpaceTitleChange, DriveSpaceTitleChange $otherDriveSpaceTitleChange): int
    {
        return $driveSpaceTitleChange->driveSpaceId <=> $otherDriveSpaceTitleChange->driveSpaceId;
    }

    /** A space may appear in two runs (an anchored kind and the connected drives): every line is kept */
    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic((string)spl_object_id($this));
    }
}
