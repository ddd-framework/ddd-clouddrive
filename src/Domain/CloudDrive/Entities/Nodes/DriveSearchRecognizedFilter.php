<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Nodes;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * A filter the service recognised in the query's text ("pdf" → kinds=PDF, "letzte Woche" → changedSince). Reserved:
 * not recognised yet (the answer's list is null).
 */
class DriveSearchRecognizedFilter extends ValueObject
{
    /** @var string The request parameter it stands for (`kinds`, `changedSince`, `changedUntil`, …) */
    public string $filterName = '';

    /** @var string The parameter's value (`PDF`, `2026-12-06`) */
    public string $value = '';

    /** @var string The words of the query it was recognised in */
    public string $queryText = '';

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic($this->filterName . ':' . $this->value);
    }
}
