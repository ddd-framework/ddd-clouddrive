<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\External;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Infrastructure\Base\DateTime\DateTime;

/**
 * One drive connection as the file manager's overview draws it, also with no released root: who it belongs to, its
 * state and since when, who sees it, what the signed-in account may do with it, and how many places (listed external
 * spaces) it holds. Built from the stored rows only, without a provider call
 * ({@see \DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveAdminService::findConnectionListItemsOfAccount()}).
 */
class DriveExternalConnectionListItem extends ValueObject
{
    public int $agentConnectionId = 0;

    /** @var string The provider of the connection (GOOGLE) */
    public string $provider = '';

    /** @var string The connection's label */
    public string $connectionName = '';

    /** @var string|null The connected address */
    public ?string $accountLabel = null;

    /** @var string CONNECTED, EXPIRED, GRANT_REVOKED (ddd-agents 0.25: the provider refused the refresh), PAUSED or ERROR: only CONNECTED is readable */
    public string $status = '';

    /** @var DateTime|null Since when the connection is not usable (its last error); null while CONNECTED or unknown */
    public ?DateTime $statusSince = null;

    /** @var string Who sees the connection: OWNER_ONLY or AGENT_SPACE (as `DriveExternalSpaceFacts::$visibility`) */
    public string $visibility = '';

    /** @var string|null The owning account's name for a connection an account owns */
    public ?string $ownerLabel = null;

    /** @var bool The connection belongs to the signed-in account */
    public bool $isOwn = false;

    /** @var bool The signed-in account may connect it again (its owner; for a system connection a manager of system connections) */
    public bool $canReconnect = false;

    /** @var bool The signed-in account may manage the connection (roots, levels, visibility): the same accounts as `canReconnect` */
    public bool $canManage = false;

    /** @var int The places of the connection the account sees (its listed external spaces) */
    public int $placeCount = 0;

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic((string)$this->agentConnectionId);
    }
}
