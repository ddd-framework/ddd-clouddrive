<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Spaces;

use DDD\Domain\Base\Entities\ValueObject;

/** One space as the service answered it: the space and its list item (names, usage); both null when it is not readable */
class DriveSpaceAnswer extends ValueObject
{
    public ?DriveSpace $driveSpace = null;

    public ?DriveSpaceListItem $driveSpaceListItem = null;

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic((string)($this->driveSpace?->id ?? 0));
    }
}
