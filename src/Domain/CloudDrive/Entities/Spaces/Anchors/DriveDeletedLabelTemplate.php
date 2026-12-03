<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Spaces\Anchors;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * The label of a space whose record is gone, as an English template with `%name%` (the stored title) and its other
 * placeholders ({@see \DDD\Domain\CloudDrive\Services\Anchors\DriveSpaceAnchorsService::getDeletedLabelTemplate()});
 * the package translates the template and every placeholder text.
 */
class DriveDeletedLabelTemplate extends ValueObject
{
    /** @var string The English template, e.g. `Deleted %kind% · %name%` */
    public string $template = '';

    /** @var array<string, string> The placeholders besides `%name%` (English texts, e.g. `kind` => `world`) */
    public array $placeholders = [];

    /** @param array<string, string> $placeholders */
    public static function create(string $template, array $placeholders = []): static
    {
        $driveDeletedLabelTemplate = new static();
        $driveDeletedLabelTemplate->template = $template;
        $driveDeletedLabelTemplate->placeholders = $placeholders;
        return $driveDeletedLabelTemplate;
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic($this->template . "\t" . (string)json_encode($this->placeholders));
    }
}
