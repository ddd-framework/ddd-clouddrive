<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Nodes;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Presentation\Base\OpenApi\Attributes\Required;

/**
 * One highlighted part of a search hit's text (its name or its passage): where it starts and how long it is, in
 * UTF-16 code units (the indices of a JavaScript string: `text.slice(start, start + length)`).
 */
class DriveTextRange extends ValueObject
{
    /** @var int The first highlighted code unit (0-based, UTF-16) */
    #[Required]
    public int $start = 0;

    /** @var int Highlighted code units (UTF-16) */
    #[Required]
    public int $length = 0;

    public static function create(int $start, int $length): static
    {
        $driveTextRange = new static();
        $driveTextRange->start = max(0, $start);
        $driveTextRange->length = max(0, $length);
        return $driveTextRange;
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic($this->start . ':' . $this->length);
    }
}
