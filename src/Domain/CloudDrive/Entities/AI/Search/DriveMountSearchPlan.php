<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\AI\Search;

use DDD\Domain\AI\Entities\Drives\AgentDriveFindResult;
use DDD\Domain\AI\Entities\Drives\AgentDriveMount;
use DDD\Domain\Base\Entities\ValueObject;

/**
 * What `findFiles` asks the drive service for one mount of ours, before the call: the mount the search runs in (a
 * referenced folder may move it to another space), the C3 parameters and what the answer is checked against. A plan
 * with {@see $earlyResult} needs no call ({@see \DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveFileFinderService::buildSearchPlan()}).
 */
class DriveMountSearchPlan extends ValueObject
{
    public ?AgentDriveMount $agentDriveMount = null;

    /** @var AgentDriveFindResult|null The answer without a call (only native documents of a provider asked) */
    public ?AgentDriveFindResult $earlyResult = null;

    public int $driveSpaceId = 0;

    /** @var array<string, mixed> The C3 query parameters (implementation detail of the client, never on the wire) */
    public array $searchParameters = [];

    /** @var string The words of the name (without `*.ext` words) */
    public string $nameQuery = '';

    /** @var string[] The extensions the hits must end with */
    public array $extensions = [];

    /** @var string|null The continuation the page starts from */
    public ?string $continuation = null;

    public int $limit = 20;

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic(spl_object_id($this) . '');
    }
}
