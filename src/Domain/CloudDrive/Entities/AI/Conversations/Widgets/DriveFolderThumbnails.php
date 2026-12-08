<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\AI\Conversations\Widgets;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * The thumbnail row of a `DriveFolder` card: at most {@see DriveFolderConversationWidget::MAX_THUMBNAILS} files,
 * pictures first, each in the order of the folder's listing.
 *
 * @property DriveFolderThumbnail[] $elements
 * @method DriveFolderThumbnail[] getElements()
 */
class DriveFolderThumbnails extends ObjectSet
{
    /** The first `$maximum` files of `$candidates`, pictures first, each kind in its order */
    public static function selectPicturesFirst(DriveFolderThumbnails $candidates, int $maximum): static
    {
        $driveFolderThumbnails = new static();
        $ordered = [
            ...array_filter($candidates->getElements(), static fn (DriveFolderThumbnail $thumbnail): bool => $thumbnail->isPicture),
            ...array_filter($candidates->getElements(), static fn (DriveFolderThumbnail $thumbnail): bool => !$thumbnail->isPicture),
        ];
        foreach (array_slice(array_values($ordered), 0, max(0, $maximum)) as $driveFolderThumbnail) {
            $driveFolderThumbnails->add($driveFolderThumbnail);
        }
        return $driveFolderThumbnails;
    }

    /**
     * The row as the widget block carries it
     *
     * @return array<int, array<string, mixed>>
     */
    public function toWidgetField(): array
    {
        return array_values(array_map(static fn (DriveFolderThumbnail $driveFolderThumbnail): array => $driveFolderThumbnail->toWidgetField(), $this->getElements()));
    }
}
