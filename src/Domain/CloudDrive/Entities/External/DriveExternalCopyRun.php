<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\External;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * The state of one copy of items of a connected drive into one of its folders, item by item
 * ({@see \DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveAdminService::copyItems()}): the target folder, the
 * names taken there (its children, then each copy made), the files copied so far (the limit of one copy counts them
 * over all items) and the host's copy name templates.
 */
class DriveExternalCopyRun extends ValueObject
{
    public DriveExternalItem $targetFolderItem;

    /** @var string[] The names taken in the target folder: its children as read, then every copy made */
    public array $takenNames = [];

    /** @var int The files copied by the items before (a folder: those below it) */
    public int $copiedFileTotal = 0;

    /** @var string The copy name when the name is taken (`%name%`) */
    public string $copyNameTemplate = '';

    /** @var string The numbered copy name when that is taken too (`%name%`, `%number%`) */
    public string $copyNameTemplateNumbered = '';

    /** The run into `$targetFolderItem`, whose children's names are taken */
    public static function intoFolder(DriveExternalItem $targetFolderItem, DriveExternalItems $childItems): static
    {
        $driveExternalCopyRun = new static();
        $driveExternalCopyRun->targetFolderItem = $targetFolderItem;
        foreach ($childItems->getElements() as $childItem) {
            $driveExternalCopyRun->takenNames[] = (string)$childItem->displayName;
        }
        return $driveExternalCopyRun;
    }

    /** One item is copied as `$copyName` with `$copiedFileCount` files: its name is taken, its files count */
    public function recordCopy(string $copyName, int $copiedFileCount): void
    {
        $this->takenNames[] = $copyName;
        $this->copiedFileTotal += $copiedFileCount;
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic((string)spl_object_id($this));
    }
}
