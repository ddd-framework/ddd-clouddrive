<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Nodes;

use DDD\Domain\Base\Entities\ValueObject;

/** One value of a search facet and its hits (a family, a space id, a period such as `2026-11`) */
class DriveSearchFacetValue extends ValueObject
{
    /** @var string The value (family name, space id, period `Y-m`) */
    public string $value = '';

    /** @var int Hits with this value (above the quality cut) */
    public int $count = 0;

    public static function create(string $value, int $count): static
    {
        $driveSearchFacetValue = new static();
        $driveSearchFacetValue->value = $value;
        $driveSearchFacetValue->count = max(0, $count);
        return $driveSearchFacetValue;
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic($this->value);
    }
}
