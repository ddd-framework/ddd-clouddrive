<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Changes;

use DDD\Domain\Base\Entities\ChangeHistory\ChangeHistoryTrait;
use DDD\Domain\Base\Entities\Entity;
use DDD\Domain\Base\Entities\LazyLoad\LazyLoadRepo;
use DDD\Domain\Base\Entities\QueryOptions\QueryOptionsTrait;
use DDD\Domain\Base\Repo\DB\Database\DatabaseColumn;
use DDD\Domain\Base\Repo\DB\Database\DatabaseIndex;
use DDD\Domain\CloudDrive\Repo\Remote\DriveRemoteRepo;
use DDD\Domain\CloudDrive\Repo\Remote\Changes\RemoteDriveChangeEvent;
use DDD\Domain\CloudDrive\Services\DriveChangesService;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotNull;

/**
 * One change of a space, in the order they happened: the feed a working copy pulls (`changesSince`) and the activity
 * people read. The id is the cursor.
 */
#[LazyLoadRepo(DriveRemoteRepo::TYPE, RemoteDriveChangeEvent::class, isDefault: true)]
#[DatabaseIndex(indexType: DatabaseIndex::TYPE_INDEX, indexColumns: ['driveSpaceId', 'id'])]
#[DatabaseIndex(indexType: DatabaseIndex::TYPE_INDEX, indexColumns: ['driveNodeId'])]
class DriveChangeEvent extends Entity
{
    use ChangeHistoryTrait, QueryOptionsTrait;

    public const string SERVICE_NAME = DriveChangesService::class;

    public const string EVENT_CREATED = 'CREATED';
    public const string EVENT_VERSIONED = 'VERSIONED';
    public const string EVENT_RELEASED = 'RELEASED';
    public const string EVENT_BLOCKED = 'BLOCKED';
    public const string EVENT_MOVED = 'MOVED';
    public const string EVENT_RENAMED = 'RENAMED';
    public const string EVENT_METADATA = 'METADATA';
    public const string EVENT_TRASHED = 'TRASHED';
    public const string EVENT_RESTORED = 'RESTORED';
    public const string EVENT_PURGED = 'PURGED';
    public const string EVENT_COPIED_IN = 'COPIED_IN';
    public const string EVENT_READ_BY_AGENT = 'READ_BY_AGENT';

    /** An older version was put in the trash on its own (`driveFileVersionId`; the file itself stays) */
    public const string EVENT_VERSION_TRASHED = 'VERSION_TRASHED';

    /** A trashed version was put back into the file's history (not as its current version) */
    public const string EVENT_VERSION_RESTORED = 'VERSION_RESTORED';

    /** A trashed version was deleted for good (by a person, emptying the trash, or after the trash retention) */
    public const string EVENT_VERSION_PURGED = 'VERSION_PURGED';

    /** An asynchronous transfer finished its first step (feed only; payload: the transfer and its id mapping) */
    public const string EVENT_TRANSFER_PREPARED = 'TRANSFER_PREPARED';

    /** A space was erased (feed only, kept after the space's rows are gone; payload: space key, space id, node ids) */
    public const string EVENT_SPACE_ERASED = 'SPACE_ERASED';

    /** A person opened a preview (an access, recorded in the activity: {@see \DDD\Domain\CloudDrive\Entities\Activities\DriveActivityEvent}) */
    public const string EVENT_VIEWED = 'VIEWED';

    /** A person downloaded the original (an access, recorded in the activity) */
    public const string EVENT_DOWNLOADED = 'DOWNLOADED';

    /** @var string[] The drive's own event types; a host event never takes one of them */
    public const array DRIVE_EVENT_TYPES = [
        self::EVENT_CREATED, self::EVENT_VERSIONED, self::EVENT_RELEASED, self::EVENT_BLOCKED, self::EVENT_MOVED,
        self::EVENT_RENAMED, self::EVENT_METADATA, self::EVENT_TRASHED, self::EVENT_RESTORED, self::EVENT_PURGED,
        self::EVENT_COPIED_IN, self::EVENT_READ_BY_AGENT, self::EVENT_VIEWED, self::EVENT_DOWNLOADED,
        self::EVENT_VERSION_TRASHED, self::EVENT_VERSION_RESTORED, self::EVENT_VERSION_PURGED,
    ];

    /** @var string[] The types of the history's group `accesses` (every other type is a change) */
    public const array ACCESS_EVENT_TYPES = [self::EVENT_VIEWED, self::EVENT_DOWNLOADED, self::EVENT_READ_BY_AGENT];

    public const string EVENT_GROUP_CHANGES = 'changes';
    public const string EVENT_GROUP_ACCESSES = 'accesses';

    #[NotNull]
    #[DatabaseColumn(sqlType: DatabaseColumn::SQL_TYPE_BIGINT)]
    public ?int $driveSpaceId = null;

    #[DatabaseColumn(sqlType: DatabaseColumn::SQL_TYPE_BIGINT)]
    public ?int $driveNodeId = null;

    #[NotNull]
    #[Length(max: 32)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $eventType = null;

    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    #[DatabaseColumn(sqlType: DatabaseColumn::SQL_TYPE_BIGINT)]
    public ?int $driveFileVersionId = null;

    /** @var string|null The node's path after the change (for people; a working copy reads the node) */
    #[Length(max: 2000)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $path = null;

    /** @var string|null The path before a move or rename */
    #[Length(max: 2000)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $previousPath = null;

    /** @var string|null Who acted (principal key `account:<id>`, `system:<job>`); null = the system */
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    #[Length(max: 191)]
    public ?string $actorPrincipalKey = null;

    /** @var int|null The space's gapless sequence number of this event, in commit order (a working copy's cursor) */
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    #[DatabaseColumn(sqlType: DatabaseColumn::SQL_TYPE_BIGINT)]
    public ?int $spaceSeq = null;

    /** @var string|null The id of the writing transaction (an `xid8` as text), the first half of the feed cursor `<txid>:<id>` */
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    #[DatabaseColumn(sqlType: DatabaseColumn::SQL_TYPE_BIGINT)]
    public ?string $txid = null;

    /** @var DriveChangeEventPayload|null Only on TRANSFER_PREPARED and SPACE_ERASED */
    public ?DriveChangeEventPayload $payload = null;

    /** @var string|null The working copy that made the change: its own pull skips it */
    #[Length(max: 128)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $workingCopyKey = null;
}
