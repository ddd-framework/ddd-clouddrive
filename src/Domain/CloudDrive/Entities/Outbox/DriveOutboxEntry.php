<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Outbox;

use DDD\Domain\Base\Entities\ChangeHistory\ChangeHistoryTrait;
use DDD\Domain\Base\Entities\Entity;
use DDD\Domain\Base\Entities\LazyLoad\LazyLoadRepo;
use DDD\Domain\Base\Entities\QueryOptions\QueryOptions;
use DDD\Domain\Base\Entities\QueryOptions\QueryOptionsTrait;
use DDD\Domain\Base\Repo\DB\Database\DatabaseColumn;
use DDD\Domain\Base\Repo\DB\Database\DatabaseIndex;
use DDD\Domain\CloudDrive\Repo\DB\Outbox\DBDriveOutboxEntry;
use DDD\Domain\CloudDrive\Services\Outbox\DriveOutboxService;
use DDD\Infrastructure\Base\DateTime\DateTime;
use Symfony\Component\Validator\Constraints\Choice;
use Symfony\Component\Validator\Constraints\Length;

/**
 * One call to the drive service the host owes it after a change of its own ("Host outbox" in the service API (docs/api.md of mgamadeus/ddd-clouddrive-server)):
 * written in the host's transaction together with that change, sent by {@see DriveOutboxService::sendDueEntries()}
 * with the SAME operation key until it succeeded (the service replays a call that arrived before), given up after
 * {@see DriveOutboxService::GIVE_UP_AFTER_SECONDS} and reported to the host's issue log. Erase on revoke (K8), host
 * events (C15), scope keys after an anchor moved (K3), the finalize of a transfer (H4).
 *
 * @property DriveOutboxEntries $parent
 * @method DriveOutboxEntries getParent()
 * @method static DriveOutboxService getService()
 */
#[QueryOptions]
#[DatabaseIndex(DatabaseIndex::TYPE_INDEX, ['state', 'nextAttemptAt'])]
#[LazyLoadRepo(LazyLoadRepo::DB, DBDriveOutboxEntry::class)]
class DriveOutboxEntry extends Entity
{
    use ChangeHistoryTrait, QueryOptionsTrait;

    public const string STATE_PENDING = 'PENDING';
    public const string STATE_SENT = 'SENT';
    public const string STATE_GAVE_UP = 'GAVE_UP';
    public const array STATES = [self::STATE_PENDING, self::STATE_SENT, self::STATE_GAVE_UP];

    /** @var string|null HTTP method of the call */
    #[Length(max: 8)]
    public ?string $method = null;

    /** @var string|null The path below `/api/drive` */
    #[Length(max: 512)]
    public ?string $path = null;

    /** @var string|null The JSON body (null: none) */
    #[DatabaseColumn(sqlType: DatabaseColumn::SQL_TYPE_TEXT)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $body = null;

    /** @var string|null Fixed at enqueue; every retry sends it */
    #[Length(max: 128)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_UNIQUE)]
    public ?string $operationKey = null;

    /** @var string|null USER or SYSTEM: the mode of the call's context */
    #[Length(max: 8)]
    public ?string $contextMode = null;

    /** @var string|null The principal the call runs as (`system:<job>`, `account:<id>`) */
    #[Length(max: 191)]
    public ?string $principalKey = null;

    /** @var string|null The whole call context as its claims (grants of a USER call), JSON */
    #[DatabaseColumn(sqlType: DatabaseColumn::SQL_TYPE_TEXT)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $contextClaims = null;

    #[DatabaseColumn(sqlType: DatabaseColumn::SQL_TYPE_INT)]
    public ?int $attempts = 0;

    public ?DateTime $nextAttemptAt = null;

    #[Length(max: 1024)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $lastError = null;

    /** @var DateTime|null When it was enqueued (the 24 h until giving up count from here) */
    public ?DateTime $createdAt = null;

    public ?DateTime $sentAt = null;

    #[Length(max: 16)]
    #[Choice(choices: self::STATES)]
    public ?string $state = self::STATE_PENDING;

    public function isPending(): bool
    {
        return $this->state === self::STATE_PENDING;
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic((string)$this->operationKey);
    }
}
