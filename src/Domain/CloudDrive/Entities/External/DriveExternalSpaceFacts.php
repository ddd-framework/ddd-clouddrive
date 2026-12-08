<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\External;

use DDD\Domain\AI\Entities\Connections\AgentConnection;
use DDD\Domain\AI\Entities\Connections\AgentConnectionPermission;
use DDD\Domain\AI\Services\Connections\AgentConnectionsService;
use DDD\Domain\Base\Entities\ValueObject;
use DDD\Infrastructure\Base\DateTime\DateTime;

/**
 * What a file manager shows about an EXTERNAL space beside the space itself: the connection and the connected
 * address, the released root, and what the signed-in account may do there (the FILES level of its reach for this
 * root, {@see \DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveAdminService}).
 */
class DriveExternalSpaceFacts extends ValueObject
{
    public const string ROOT_KIND_SHARED_DRIVE = 'SHARED_DRIVE';
    public const string ROOT_KIND_FOLDER = 'FOLDER';

    /** @var string The connected account's own drive (Google "My Drive"); `rootName` is the provider's name of it */
    public const string ROOT_KIND_MY_DRIVE = 'MY_DRIVE';

    /** @var string A folder someone else shared with the connected account */
    public const string ROOT_KIND_SHARED_FOLDER = 'SHARED_FOLDER';

    /** @var string The provider of the connection (GOOGLE) */
    public string $provider = '';

    public int $agentConnectionId = 0;

    /** @var string The connection's label */
    public string $connectionName = '';

    /** @var string|null The connected address */
    public ?string $accountLabel = null;

    /** @var int|null The released root's row (AgentConnectionDriveRoot); null when the root is the connection's own folder boundary */
    public ?int $driveRootId = null;

    /** @var string The provider's id of the root */
    public string $rootItemId = '';

    public string $rootName = '';

    /**
     * @var string What the root is: SHARED_DRIVE (its own name in `rootName`), MY_DRIVE (the account's own drive),
     * SHARED_FOLDER (a folder shared with the account by someone else) or FOLDER (a folder of the account's own drive)
     */
    public string $rootKind = self::ROOT_KIND_FOLDER;

    /**
     * @var string The effective FILES level of the account for this root (AgentConnectionPermission::LEVEL_*); READ
     *     when the place the root is (or lies in) is set to READ ({@see $isPlaceReadOnly}, ddd-agents 0.38.0)
     */
    public string $level = '';

    /**
     * @var bool The place of the root is set to READ by the connection's owner: the level is READ although the
     *     connection allows more, every write is refused with 403 `PLACE_READ_ONLY` (ddd-agents 0.38.0; false before)
     */
    public bool $isPlaceReadOnly = false;

    /** @var bool New folder, upload, replace, rename, move */
    public bool $canWrite = false;

    public bool $canTrash = false;

    /** @var string The connection's status: only CONNECTED is usable (EXPIRED, GRANT_REVOKED and PAUSED are shown, every read is refused) */
    public string $status = '';

    /** @var string|null The root at the provider; null until the root was read once */
    public ?string $webViewLink = null;

    /**
     * @var string|null For a FOLDER root: the display names from the top of the connected account down to the root
     * (`My Drive/Clients/Reports`). Only for the connection's owner or an account that manages the connection (the
     * names above a released folder are the owner's); null for everyone else, for a shared drive and when a folder
     * above the root is not readable
     */
    public ?string $rootPath = null;

    /** @var string Who sees the connection: AgentConnectionsService::VISIBILITY_OWNER_ONLY or VISIBILITY_AGENT_SPACE */
    public string $visibility = '';

    /** @var string|null The owning account's name for a connection an account owns */
    public ?string $ownerLabel = null;

    /** @var DateTime|null Since when the connection is not usable (its last error, `AgentConnection::$lastErrorAt`); null while CONNECTED and for a manual pause */
    public ?DateTime $statusSince = null;

    /** @var bool The signed-in account may connect the connection again: its owner; for a system connection a manager of system connections (whatever the status) */
    public bool $canReconnect = false;

    /** @var string The mount the agent reads this space under: `drivespaces/<agentMountName>/` */
    public string $agentMountName = '';

    /** @var array<string, string> How a root kind is named in {@see buildIdentityLine()} */
    public const array ROOT_KIND_LABELS = [
        self::ROOT_KIND_SHARED_DRIVE => 'Shared Drive',
        self::ROOT_KIND_MY_DRIVE => 'own drive',
        self::ROOT_KIND_SHARED_FOLDER => 'shared folder',
        self::ROOT_KIND_FOLDER => 'folder',
    ];

    /** @var array<string, string> How a provider is named in {@see buildIdentityLine()}; another one by its code */
    public const array PROVIDER_LABELS = ['GOOGLE' => 'Google Drive'];

    /** @var array<string, string> Where a provider's writes land, in {@see buildIdentityLine()} */
    public const array PROVIDER_SHORT_LABELS = ['GOOGLE' => 'Google'];

    /**
     * Where this space is, in one English line for a reader that sees several drives at once: the provider, the
     * connection, the connected address, the released root, who sees it and what writing means there. Built from the
     * facts alone; it never names the folders above the root ({@see $rootPath}).
     * e.g. `Google Drive · connection "Team Marketing" · account anna@example.com · Shared Drive "Marketing" · seen by everyone working in the space · write: with a yes, directly at Google`
     */
    public function buildIdentityLine(): string
    {
        $providerShortLabel = self::PROVIDER_SHORT_LABELS[$this->provider] ?? ucfirst(strtolower($this->provider));
        $writeLabel = match (true) {
            !$this->canWrite => 'read-only',
            $this->level === AgentConnectionPermission::LEVEL_SEND_BY_RULE => sprintf('by rule (trash with a yes), directly at %s', $providerShortLabel),
            $this->canTrash => sprintf('with a yes (trash too), directly at %s', $providerShortLabel),
            default => sprintf('with a yes, directly at %s', $providerShortLabel),
        };
        $parts = [
            self::PROVIDER_LABELS[$this->provider] ?? ucfirst(strtolower($this->provider)),
            sprintf('connection "%s"', $this->connectionName),
        ];
        if ($this->accountLabel !== null && $this->accountLabel !== '') {
            $parts[] = 'account ' . $this->accountLabel;
        }
        $parts[] = sprintf('%s "%s"', self::ROOT_KIND_LABELS[$this->rootKind] ?? 'folder', $this->rootName);
        $parts[] = $this->visibility === AgentConnectionsService::VISIBILITY_AGENT_SPACE ? 'seen by everyone working in the space' : 'seen only by its owner';
        $parts[] = 'write: ' . $writeLabel;
        if ($this->status !== '' && $this->status !== AgentConnection::STATUS_CONNECTED) {
            $parts[] = 'connection ' . strtolower(str_replace('_', ' ', $this->status));
        }
        return implode(' · ', $parts);
    }
}
