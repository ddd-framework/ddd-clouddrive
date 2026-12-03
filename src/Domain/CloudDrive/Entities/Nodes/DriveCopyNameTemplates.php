<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Nodes;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * The names a copy takes when its name is taken in the target folder, in the host's label language
 * ({@see \DDD\Domain\CloudDrive\Services\DriveSpacesService::buildCopyNameTemplates()}): the placeholders stay for the
 * drive service (or the connected drive's copy) to fill.
 */
class DriveCopyNameTemplates extends ValueObject
{
    /** @var string The copy name (`%name%` = the name without its extension) */
    public string $copyNameTemplate = '';

    /** @var string The copy name when that is taken too (`%name%`, `%number%` = 2, 3 …) */
    public string $copyNameTemplateNumbered = '';

    public static function create(string $copyNameTemplate, string $copyNameTemplateNumbered): static
    {
        $driveCopyNameTemplates = new static();
        $driveCopyNameTemplates->copyNameTemplate = $copyNameTemplate;
        $driveCopyNameTemplates->copyNameTemplateNumbered = $copyNameTemplateNumbered;
        return $driveCopyNameTemplates;
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic($this->copyNameTemplate . "\t" . $this->copyNameTemplateNumbered);
    }
}
