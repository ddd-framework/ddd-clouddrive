<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Feed;

use DDD\Domain\Base\Entities\ChangeHistory\ChangeHistoryTrait;
use DDD\Domain\Base\Entities\Entity;
use DDD\Domain\Base\Entities\LazyLoad\LazyLoadRepo;
use DDD\Domain\Base\Entities\QueryOptions\QueryOptions;
use DDD\Domain\Base\Entities\QueryOptions\QueryOptionsTrait;
use DDD\Domain\Base\Repo\DB\Database\DatabaseColumn;
use DDD\Domain\Base\Repo\DB\Database\DatabaseIndex;
use DDD\Domain\CloudDrive\Repo\DB\Feed\DBDriveFeedConsumerCursor;
use DDD\Domain\CloudDrive\Services\Feed\DriveFeedConsumerService;
use DDD\Infrastructure\Base\DateTime\DateTime;
use Symfony\Component\Validator\Constraints\Length;

/**
 * Where one consumer of the drive service's change feed (J1) stands: the cursor `"<txid>:<id>"` after
 * the last event it handled, committed in the same host transaction as the effects of that page
 * ({@see DriveFeedConsumerService}). One row per consumer name. It also holds the error counter of the event that fails
 * now and the halt of a consumer whose cursor the service no longer knows.
 *
 * @property DriveFeedConsumerCursors $parent
 * @method DriveFeedConsumerCursors getParent()
 * @method static DriveFeedConsumerService getService()
 */
#[QueryOptions]
#[LazyLoadRepo(LazyLoadRepo::DB, DBDriveFeedConsumerCursor::class)]
class DriveFeedConsumerCursor extends Entity
{
    use ChangeHistoryTrait, QueryOptionsTrait;

    #[Length(max: 64)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_UNIQUE)]
    public ?string $consumerName = null;

    /** @var string|null `"<txid>:<id>"` as the feed answered it; null = from the start */
    #[Length(max: 64)]
    public ?string $cursor = null;

    /**
     * @var string|null The feed's epoch `"<system identifier>.<timeline>.<restore generation>"` the cursor belongs to,
     * sent with every page (J1 `epoch`, compared as a string); null = not known yet, the next page's is taken
     */
    #[Length(max: 64)]
    public ?string $epoch = null;

    /** @var int|null Events this consumer acted on so far (PURGED, SPACE_ERASED, TRANSFER_PREPARED) */
    #[DatabaseColumn(sqlType: DatabaseColumn::SQL_TYPE_BIGINT)]
    public ?int $handledEvents = 0;

    public ?DateTime $consumedAt = null;

    /**
     * @var string|null The cursor `"<txid>:<id>"` of the event that failed last (null: none); the stored cursor stays
     * before it until it is handled or, after {@see DriveFeedConsumerService::MAX_EVENT_ATTEMPTS}, dead-lettered
     */
    #[Length(max: 64)]
    public ?string $failingEventCursor = null;

    /** @var int|null How often the event of {@see self::$failingEventCursor} failed in a row */
    public ?int $failedAttempts = 0;

    /**
     * @var string|null Why the consumer stopped reading (e.g. {@see DriveFeedConsumerService::REASON_CURSOR_FROM_OTHER_EPOCH});
     * null = it reads. Only `app:clouddrive:feed:reset-cursor` clears it.
     */
    #[Length(max: 64)]
    public ?string $haltReasonCode = null;

    public ?DateTime $haltedAt = null;

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic((string)$this->consumerName);
    }
}
