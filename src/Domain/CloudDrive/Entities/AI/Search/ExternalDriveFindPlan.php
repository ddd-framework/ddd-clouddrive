<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\AI\Search;

use DDD\Domain\AI\Entities\Drives\AgentDriveMount;
use DDD\Domain\AI\Libs\Connections\AgentConnectionDriveReach;
use DDD\Domain\AI\Libs\Connections\AgentConnectionDriveSearchFilters;
use DDD\Domain\Base\Entities\ValueObject;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;

/**
 * What `findFiles` asks a connected drive for one external mount, before the provider is called
 * ({@see \DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveAgentStoreService::buildFindPlan()}): the space, the
 * reach of the call, its root, the provider's words and filters, what the answer is checked against and the folders the
 * mirror knows inside the root. A runtime object of one call, never serialised.
 */
class ExternalDriveFindPlan extends ValueObject
{
    public ?AgentDriveMount $agentDriveMount = null;

    public ?DriveSpace $driveSpace = null;

    public ?AgentConnectionDriveReach $driveReach = null;

    public int $accountId = 0;

    /** @var string The provider id of the space's root */
    public string $rootItemId = '';

    /** @var string The words sent to the provider */
    public string $providerQuery = '';

    /** @var string[] The extensions the hits must end with */
    public array $extensions = [];

    /** @var bool FILE asked alone: folders are left out of the answer */
    public bool $onlyFiles = false;

    /** @var string|null The folder below the root `in` named (null: the whole root) */
    public ?string $inFolderId = null;

    public ?AgentConnectionDriveSearchFilters $searchFilters = null;

    /** @var string[] Filter names of the request this place does not apply */
    public array $unappliedFilters = [];

    /** @var string[] Provider ids of the folders the mirror knows inside the root (the search walk ends at them) */
    public array $knownInsideItemIds = [];

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic(spl_object_id($this) . '');
    }
}
