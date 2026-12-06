<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Trash;

use DDD\Domain\Base\Entities\ValueObject;

/** One space in the trash over every space: its name, how much of it is in the trash, what the caller may do */
class DriveTrashArea extends ValueObject
{
    public int $driveSpaceId = 0;

    public string $displayName = '';

    /** @var string|null The space's group (the navigator's section) */
    public ?string $displayGroup = null;

    /** @var int Entries of this space in the answer */
    public int $entryCount = 0;

    /** @var bool The space holds more in its trash than the answer lists */
    public bool $isCut = false;

    /** @var bool The caller may restore (write right) */
    public bool $canRestore = false;

    /** @var bool The caller may delete for good and empty this space's trash (manage right, or write right with the grant `canEmptyTrash`) */
    public bool $canEmpty = false;

    /** @var int Days a trashed entry stays restorable */
    public int $trashRetentionDays = 0;

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic((string)$this->driveSpaceId);
    }
}
