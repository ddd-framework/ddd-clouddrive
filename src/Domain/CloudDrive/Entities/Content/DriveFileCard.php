<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Content;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Infrastructure\Base\DateTime\DateTime;

/**
 * One file card for a viewer: the facts and short-lived content URLs (open inline, download, thumbnail for images),
 * granted under the viewer's rights. Unreleased or blocked content has no URLs. A card of a connected drive
 * (`external/<id>`) carries no content URL: its place, its provider and the provider's open link instead.
 */
class DriveFileCard extends ValueObject
{
    public string $reference = '';

    public int $driveSpaceId = 0;

    public string $name = '';

    /** @var string The path in its space */
    public string $path = '';

    public bool $isFolder = false;

    public ?int $sizeBytes = null;

    public ?string $contentType = null;

    public ?DateTime $modifiedAt = null;

    public ?int $versionNumber = null;

    public ?int $childCount = null;

    /** @var string|null `pending scan`, `blocked`, `written by a third party` */
    public ?string $state = null;

    public ?string $inlineUrl = null;

    public ?string $downloadUrl = null;

    public ?string $thumbnailUrl = null;

    public ?DateTime $urlsExpireAt = null;

    /** @var bool The server offers a PDF rendition of this Office file (`GET …/nodes/{id}/rendition`) */
    public bool $hasPdfRendition = false;

    /** @var bool `inlineUrl` serves the sanitised copy of this SVG as `image/svg+xml`, for an `<img>` only */
    public bool $hasSanitizedImage = false;

    /** @var int|null The folder the item sits in (the space's root folder for a top-level item); null from an older server */
    public ?int $parentNodeId = null;

    /** @var string|null The AI mark of a picture (`AIImageKind`: GENERATED or EDITED); null when it carries none or the server is older */
    public ?string $aiImageKind = null;

    /**
     * @var string|null The previews of a released picture, PDF or Office document, or the excerpt of a text file
     *     (PENDING, RUNNING, READY, FAILED, NOT_APPLICABLE); null for other files and older servers
     */
    public ?string $previewState = null;

    /** @var string[] The READY preview kinds (THUMBNAIL, TILE, PREVIEW) */
    public array $previewKinds = [];

    /** @var int|null The version the previews belong to */
    public ?int $previewVersionId = null;

    /** @var string|null A tiny `data:image/webp;base64,…` picture to show while the thumbnail loads */
    public ?string $previewPlaceholder = null;

    /** @var int|null Width of the largest READY preview */
    public ?int $previewWidth = null;

    /** @var int|null Height of the largest READY preview */
    public ?int $previewHeight = null;

    /**
     * @var string|null The first lines of a released text file as plain text (as on {@see DriveNodeListItem::$previewExcerpt});
     *     foreign text, shown as text, never as markup; null for other files and older servers
     */
    public ?string $previewExcerpt = null;

    /** @var string|null The host's URL of the 960 px WebP preview (a tile), when READY; also for HEIC and SVG */
    public ?string $tileUrl = null;

    /** @var string|null The host's URL of the 2048 px WebP preview (a large view), when READY; also for HEIC and SVG */
    public ?string $previewUrl = null;

    /** @var string|null The host's deep link into its drive screen (`CloudDrive.settings.adminLinkTemplate`); null without a template */
    public ?string $adminLink = null;

    /**
     * @var string|null Where a file of a connected drive lies, for people: the title of its space (the connection, with
     *     the released folder's name when it has several); null for a file of our drive
     */
    public ?string $placeLabel = null;

    /** @var string|null The provider's drive a file of a connected drive lies in (`Google Drive`); null for our drive */
    public ?string $providerName = null;

    /**
     * @var string|null The provider's own https link of a file of a connected drive (opens it at the provider, in a new
     *     tab; never a content URL of ours); null for our drive and for a link that is no plain https URL
     */
    public ?string $providerOpenLink = null;

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic($this->reference);
    }
}
