<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents\Fixtures;

use DDD\Domain\AI\Entities\Drives\AgentDriveFindResult;

/**
 * A find result with the total fields of ddd-agents 3.3.0 (`totalHitCount`, `isTotalHitCountAtLeast`), for a suite
 * whose installed ddd-agents is older than them (a newer ddd-agents declares them itself; the same declaration here is
 * then a plain redeclaration)
 */
class TotalHitCountAgentDriveFindResult extends AgentDriveFindResult
{
    public ?int $totalHitCount = null;

    public bool $isTotalHitCountAtLeast = false;
}
