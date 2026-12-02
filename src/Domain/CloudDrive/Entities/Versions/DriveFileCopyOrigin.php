<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Versions;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Infrastructure\Base\DateTime\DateTime;

/**
 * Where a file of our spaces was copied from: the oldest version with a typed import origin. The snapshot (source and
 * provider) is always there; the connection, its account, the original name and the link only while the caller still
 * reaches the connection through its rights and visibility (a deleted or no longer released connection shows the
 * provider only, e.g. "Google Drive").
 */
class DriveFileCopyOrigin extends ValueObject
{
    /** @var int The file the origin belongs to */
    public int $driveNodeId = 0;

    /** @var string The file source ({@see DriveFileVersion::$importSourceName}; `external` = a connected drive) */
    public string $sourceName = '';

    /** @var string|null The provider of the connected drive (`AgentConnection::PROVIDER_*`), a snapshot of the copy */
    public ?string $provider = null;

    /** @var int The version that brought the copy (the oldest import version) */
    public int $driveFileVersionId = 0;

    /** @var int|null Its version number */
    public ?int $versionNumber = null;

    /** @var DateTime|null When the copy was made */
    public ?DateTime $copiedAt = null;

    /** @var string|null Who made the copy (principal key `account:<id>`, `system:<job>`) */
    public ?string $copiedByPrincipalKey = null;

    /** @var string|null Who made the copy, as the reader's audience sees them (filled by the client) */
    public ?string $copiedByName = null;

    /** @var bool True when the caller still reaches the connection: the fields below are filled */
    public bool $isConnectionReachable = false;

    /** @var int|null The connection (only while reachable) */
    public ?int $agentConnectionId = null;

    /** @var string|null The connection's name, e.g. "Alex · Google Workspace" (only while reachable) */
    public ?string $connectionName = null;

    /** @var string|null The account at the provider, e.g. the mail address (only while reachable) */
    public ?string $accountLabel = null;

    /** @var string|null The file's name at the provider when it was copied (only while reachable and still mirrored) */
    public ?string $originalName = null;

    /** @var string|null Its path in the connected drive (only while reachable and still mirrored) */
    public ?string $originalPath = null;

    /** @var string|null The link to open it at the provider (only while reachable and still mirrored) */
    public ?string $webViewLink = null;

    public function uniqueKey(): string
    {
        return self::class . '_' . $this->driveNodeId;
    }
}
