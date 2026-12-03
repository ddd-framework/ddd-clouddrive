<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Nodes;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * A name query split into its `*.<extension>` words and the rest ({@see DriveNameQuery::extractExtensions()}):
 * `"angebot *.pdf *.docx"` → name query `angebot`, extensions `pdf`, `docx`.
 */
class DriveExtensionQuery extends ValueObject
{
    /** @var string The query without its extension words */
    public string $nameQuery = '';

    /** @var string[] The extensions named (lower case, without the dot, each once) */
    public array $extensions = [];

    /** @param string[] $extensions */
    public static function create(string $nameQuery, array $extensions): static
    {
        $driveExtensionQuery = new static();
        $driveExtensionQuery->nameQuery = $nameQuery;
        $driveExtensionQuery->extensions = $extensions;
        return $driveExtensionQuery;
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic($this->nameQuery . "\t" . implode(',', $this->extensions));
    }
}
