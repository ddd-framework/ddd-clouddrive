<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\AI\Conversations\Widgets;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * One file of a `DriveFolder` card's thumbnail row: its reference (`drive/<id>`, `external/<id>`), name and type. The
 * renderer reads the picture of a `drive/` reference under the viewer's rights (the cards route); a file that is no
 * picture, or of a connected drive, is drawn as its type.
 */
class DriveFolderThumbnail extends ValueObject
{
    /** @var string[] The types the drive serves a thumbnail of (a released JPEG, PNG, GIF or WebP) */
    public const array PICTURE_CONTENT_TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

    /** @var string The file's reference: `drive/<nodeId>` or `external/<itemId>` */
    public string $reference = '';

    /** @var string The file's name (at most 160 characters) */
    public string $name = '';

    public ?string $contentType = null;

    /** @var bool A picture whose thumbnail the renderer may ask for */
    public bool $isPicture = false;

    public static function of(string $reference, string $name, ?string $contentType, bool $isReleased = true): static
    {
        $driveFolderThumbnail = new static();
        $driveFolderThumbnail->reference = $reference;
        $driveFolderThumbnail->name = mb_substr($name, 0, 160);
        $driveFolderThumbnail->contentType = $contentType;
        $driveFolderThumbnail->isPicture = $isReleased && in_array(strtolower(trim((string)$contentType)), static::PICTURE_CONTENT_TYPES, true);
        return $driveFolderThumbnail;
    }

    /**
     * The fields the widget block carries
     *
     * @return array<string, mixed>
     */
    public function toWidgetField(): array
    {
        return array_filter([
            'reference' => $this->reference,
            'name' => $this->name,
            'contentType' => $this->contentType,
            'isPicture' => $this->isPicture,
        ], static fn (mixed $value): bool => $value !== null);
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic($this->reference);
    }
}
