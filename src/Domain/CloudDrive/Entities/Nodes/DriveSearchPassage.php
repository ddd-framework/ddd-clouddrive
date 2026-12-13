<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Nodes;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Presentation\Base\OpenApi\Attributes\Required;

/** A further place in a file that matched a search (besides the hit's own passage): another page, slide, sheet or line. */
class DriveSearchPassage extends ValueObject
{
    /** @var string The text around the match, cut at word boundaries */
    #[Required]
    public string $passage = '';

    /** @var int|null The page, slide or sheet (1-based) */
    public ?int $page = null;

    /** @var string|null What {@see $page} counts: PAGE, SLIDE or SHEET */
    public ?string $pageKind = null;

    /** @var int|null The line (1-based) in a text without pages */
    public ?int $line = null;

    /** @var DriveTextRanges|null The query's words in {@see $passage} (UTF-16 code units) */
    public ?DriveTextRanges $highlights = null;

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic((string)spl_object_id($this));
    }
}
