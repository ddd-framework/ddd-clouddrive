<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Trash;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Infrastructure\Base\DateTime\DateTime;

/**
 * One entry of the trash over every space ({@see \DDD\Domain\CloudDrive\Services\DriveTrashOverviewService}): a file or
 * folder trashed on its own, or an older version of a live file trashed on its own. It names its original place (the
 * space and the folder path; for a version the file), who trashed it and when, when it is deleted for good, and what
 * the caller may do with it.
 */
class DriveTrashEntry extends ValueObject
{
    /** A file or folder (its id is the node's) */
    public const string KIND_NODE = 'NODE';

    /** An older version of a live file (its id is the version's, `driveNodeId` the file's) */
    public const string KIND_VERSION = 'VERSION';

    /** @var string KIND_NODE or KIND_VERSION */
    public string $kind = self::KIND_NODE;

    /** @var int The node's id, or the version's */
    public int $id = 0;

    public int $driveSpaceId = 0;

    /** @var string The space as the caller sees it */
    public string $spaceDisplayName = '';

    /** @var int The node itself, or the file a version belongs to */
    public int $driveNodeId = 0;

    /** @var string The node's name, or the file's name for a version */
    public string $name = '';

    /** @var string FILE or FOLDER (a version: FILE) */
    public string $nodeType = 'FILE';

    public string $extension = '';

    public ?string $family = null;

    public ?string $contentType = null;

    public ?int $sizeBytes = null;

    /** @var int|null A version: its number */
    public ?int $versionNumber = null;

    /** @var DateTime|null A version: when it was written */
    public ?DateTime $versionCreatedAt = null;

    /** @var int|null The folder the node was in (a version: the file's folder); null when unknown */
    public ?int $originFolderNodeId = null;

    /** @var string The original folder's path in its space, `` for the root (a version: the file's path) */
    public string $originPath = '';

    /** @var bool The original folder is gone (deleted or in the trash): a restore puts the node into the space's root */
    public bool $isOriginFolderGone = false;

    public ?DateTime $trashedAt = null;

    /** @var string|null Who trashed it (removed for a SHARED audience) */
    public ?string $trashedByPrincipalKey = null;

    /** @var string|null That person as the audience sees them (staff as the host's name for a SHARED audience) */
    public ?string $trashedByName = null;

    /** @var DateTime|null When the maintenance deletes it for good */
    public ?DateTime $purgeAfter = null;

    /** @var bool The caller may restore it (write right on the space) */
    public bool $canRestore = false;

    /**
     * @var bool The caller may delete it for good: the manage right on the space, or the write right with the grant
     *     `canEmptyTrash` (see {@see \DDD\Domain\CloudDrive\Entities\Contexts\DriveScopeGrant::$canEmptyTrash})
     */
    public bool $canPurge = false;

    /**
     * @var string|null A trashed file's origin (`DriveNode::ORIGIN_*`), set by its first write; null for folders, for
     *     versions trashed on their own and from a service before 0.4.0
     */
    public ?string $origin = null;

    /** @var string|null The origin of the version the trashed file shows; null where `origin` is null */
    public ?string $currentVersionOrigin = null;

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic($this->kind . ':' . $this->id);
    }
}
