<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Captions;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * A picture's machine caption as the drive service keeps it (K19, K20): foreign text of a vision model, cleaned and
 * capped by the service; shown as text, never as markup
 */
class DriveCaption extends ValueObject
{
    /** @var string The caption, in the language it was asked in */
    public string $text = '';

    /** @var string[] English keywords */
    public array $keywords = [];

    /** @var string|null Text visible in the picture */
    public ?string $visibleText = null;

    /** @var bool The picture holds text */
    public bool $containsText = false;

    /** @var string|null The language of the caption */
    public ?string $languageCode = null;

    /** @var string|null The model that wrote it */
    public ?string $model = null;

    /** @var string|null TILE or PREVIEW */
    public ?string $inputKind = null;

    /** @var string|null When it was made (`Y-m-d H:i:s`) */
    public ?string $generatedAt = null;
}
