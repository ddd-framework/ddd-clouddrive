<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Feed;

use DDD\Domain\Base\Entities\ValueObject;

/** What a consumer of the change feed read and did (one or several pages, {@see \DDD\Domain\CloudDrive\Services\Feed\DriveFeedConsumerService}) */
class DriveFeedConsumeResult extends ValueObject
{
    /** @var string|null The cursor before the first page read */
    public ?string $cursorBefore = null;

    /** @var string|null The cursor stored after the last page */
    public ?string $cursorAfter = null;

    public int $pageCount = 0;

    /** @var int Events read (every type) */
    public int $readEvents = 0;

    /** @var int Events acted on (PURGED, SPACE_ERASED, TRANSFER_PREPARED) */
    public int $handledEvents = 0;

    /** @var bool The last page was shorter than the limit: nothing more to read now */
    public bool $isCaughtUp = false;

    /** @var int Events that failed {@see \DDD\Domain\CloudDrive\Services\Feed\DriveFeedConsumerService::MAX_EVENT_ATTEMPTS} times: reported to the issue log, the cursor moved past them */
    public int $deadLetteredEvents = 0;

    /** @var bool The consumer is halted (see {@see self::$haltReasonCode}) and read nothing; `app:clouddrive:feed:reset-cursor` resumes it */
    public bool $isHalted = false;

    /** @var string|null Why it is halted, e.g. `CURSOR_FROM_OTHER_EPOCH` */
    public ?string $haltReasonCode = null;

    /** @var bool The run stopped because its lock could not be refreshed (another run may hold it now) */
    public bool $isLockLost = false;

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic(spl_object_id($this) . '');
    }
}
