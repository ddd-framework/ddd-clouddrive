<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents\Fixtures;

use DDD\Domain\AI\Entities\Drives\AgentDriveFile;

/**
 * An agent file with the search fields of ddd-agents' file search widget, for a suite whose installed ddd-agents is
 * older than them; loaded only then (a newer ddd-agents declares the fields itself).
 */
class RankedAgentDriveFile extends AgentDriveFile
{
    public ?string $rankClass = null;

    public ?float $searchScore = null;

    public ?string $matchedPart = null;

    public ?string $matchedPageKind = null;

    public ?int $matchedLine = null;

    public bool $isBelowCut = false;

    public ?string $meaningMatchText = null;

    public mixed $nameHighlights = null;

    public mixed $passageHighlights = null;
}
