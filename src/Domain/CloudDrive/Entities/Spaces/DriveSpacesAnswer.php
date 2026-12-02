<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Spaces;

use DDD\Domain\Base\Entities\ValueObject;

/** Spaces as the service answered them (B1 list, B9 query): the spaces and their list items, in the same order */
class DriveSpacesAnswer extends ValueObject
{
    public DriveSpaces $driveSpaces;

    public DriveSpaceListItems $driveSpaceListItems;

    public function __construct()
    {
        $this->driveSpaces = new DriveSpaces();
        $this->driveSpaceListItems = new DriveSpaceListItems();
        parent::__construct();
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic(spl_object_id($this) . '');
    }
}
