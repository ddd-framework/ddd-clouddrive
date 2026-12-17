<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Feed;

use DDD\Domain\Base\Services\EntitiesService;
use DDD\Domain\CloudDrive\Entities\Contexts\DriveCallContext;
use DDD\Domain\CloudDrive\Entities\Feed\DriveFeedConsumeResult;
use DDD\Domain\CloudDrive\Entities\Feed\DriveFeedConsumerCursor;
use DDD\Domain\CloudDrive\Entities\Feed\DriveFeedConsumerCursors;
use DDD\Domain\CloudDrive\Entities\Feed\DriveFeedEventUnit;
use DDD\Domain\CloudDrive\Entities\Feed\DriveRefusedFile;
use DDD\Domain\CloudDrive\Entities\Changes\DriveChangeEvent;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileVersionState;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodes;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\Transfers\DriveTransferredNode;
use DDD\Domain\CloudDrive\Entities\Transfers\DriveTransferredNodes;
use DDD\Domain\CloudDrive\Services\AI\DriveAgentVersionLocksService;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveBlobsService;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveSpacesService;
use DDD\Domain\CloudDrive\Services\DriveCallContextsService;
use DDD\Domain\CloudDrive\Services\DriveNodeLifecycleListenersService;
use DDD\Domain\CloudDrive\Services\DriveSpaceTransferListener;
use DDD\Domain\CloudDrive\Services\DriveRefusedFileListenerInterface;
use DDD\Domain\CloudDrive\Services\DriveVersionsService;
use DDD\Domain\CloudDrive\Services\Outbox\DriveHostTransactionsService;
use DDD\Domain\CloudDrive\Services\Outbox\DriveOutboxService;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceClient;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceResponse;
use DDD\Infrastructure\Base\DateTime\DateTime;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceConflictException;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceUnavailableException;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\InternalErrorException;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\IssuesLogService;
use Psr\Log\LogLevel;
use stdClass;
use Throwable;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * The host's consumer of the drive service's change feed (J1): reads
 * `GET /changes?after=<txid>:<id>&limit` as SYSTEM from the cursor of its row ({@see DriveFeedConsumerCursor}, one per
 * consumer name), acts on
 * - `PURGED`: the host's link rows of the purged nodes go ({@see DriveNodeLifecycleListenersService::notifyNodesPurged()},
 *   the port `DriveNodeLifecycleListener::onNodesPurged`);
 * - `SPACE_ERASED` (K8; the space's rows are gone, the payload keeps `spaceKey`, `driveSpaceId`, `driveNodeIds`): the
 *   same port for every node of the space, and a connected drive's mirror rows of that space;
 * - `TRANSFER_PREPARED` (an asynchronous transfer finished step 1): the port
 *   `DriveSpaceTransferListener::onNodesTransferred` re-links the host's rows, then the transfer's finalize (H4) goes
 *   into the outbox in the same transaction;
 * and ignores every other type. A page's effects and the cursor after it commit in ONE host transaction
 * ({@see DriveHostTransactionsService}), each event in its own savepoint: a failing event keeps the events before it,
 * is read again from its cursor and, after {@see self::MAX_EVENT_ATTEMPTS} failures, goes to the issue log and is passed
 * over. A crash repeats the page, so every handler is idempotent (deleting rows that are gone, re-linking to the same
 * target, an outbox entry of the same key). The cursor only moves forward and keeps the feed's epoch; a cursor of
 * another epoch halts the consumer until an operator resets it (restore drill, README). Pages hold at most 5000 events.
 *
 * Command: `app:clouddrive:feed:consume` (cron or loop). The cursor row access is in {@see findCursorRow()} and
 * {@see storeCursorRow()}; a test replaces them.
 *
 * @method DriveFeedConsumerCursor|null find(int|string|null $entityId, bool $useEntityRegistrCache = true)
 * @method DriveFeedConsumerCursors findAll(?int $offset = null, $limit = null, bool $useEntityRegistrCache = true)
 */
class DriveFeedConsumerService extends EntitiesService
{
    public const string DEFAULT_ENTITY_CLASS = DriveFeedConsumerCursor::class;

    public const string DEFAULT_CONSUMER_NAME = 'host';

    public const string SYSTEM_JOB = 'feed-consumer';

    public const int MAX_PAGE_SIZE = 5000;

    public const int DEFAULT_PAGE_SIZE = 1000;

    public const string EVENT_PURGED = 'PURGED';
    public const string EVENT_SPACE_ERASED = 'SPACE_ERASED';
    public const string EVENT_TRANSFER_PREPARED = 'TRANSFER_PREPARED';
    public const array HANDLED_EVENT_TYPES = [self::EVENT_PURGED, self::EVENT_SPACE_ERASED, self::EVENT_TRANSFER_PREPARED];

    /** @var int An event that failed this often in a row is reported to the issue log and passed over */
    public const int MAX_EVENT_ATTEMPTS = 5;

    /**
     * @var string The service's 409 reason for a cursor of another feed epoch (a restored or rebuilt feed): the
     * consumer halts instead of reusing the cursor
     */
    public const string REASON_CURSOR_FROM_OTHER_EPOCH = DriveServiceConflictException::REASON_CURSOR_FROM_OTHER_EPOCH;

    /** @var iterable<DriveSpaceTransferListener> */
    protected iterable $transferListeners = [];

    /** @param iterable<DriveSpaceTransferListener> $transferListeners */
    #[Required]
    public function setTransferListeners(
        #[AutowireIterator(DriveSpaceTransferListener::TAG)]
        iterable $transferListeners
    ): void {
        $this->transferListeners = $transferListeners;
    }

    /** @var iterable<DriveRefusedFileListenerInterface> */
    protected iterable $refusedFileListeners = [];

    /** @param iterable<DriveRefusedFileListenerInterface> $refusedFileListeners */
    #[Required]
    public function setRefusedFileListeners(
        #[AutowireIterator(DriveRefusedFileListenerInterface::TAG)]
        iterable $refusedFileListeners
    ): void {
        $this->refusedFileListeners = $refusedFileListeners;
    }

    /**
     * Reads and handles pages until the feed is caught up or `$maxPages` were read. `$heartbeat` runs after every page
     * (the command refreshes its lock there); when it answers false the run stops (the lock is lost).
     *
     * @param (callable(): bool)|null $heartbeat
     */
    public function consume(string $consumerName = self::DEFAULT_CONSUMER_NAME, int $pageSize = self::DEFAULT_PAGE_SIZE, int $maxPages = 100, ?callable $heartbeat = null): DriveFeedConsumeResult
    {
        $totalResult = new DriveFeedConsumeResult();
        for ($pageIndex = 0; $pageIndex < max(1, $maxPages); $pageIndex++) {
            $pageResult = $this->consumePage($consumerName, $pageSize);
            if ($pageIndex === 0) {
                $totalResult->cursorBefore = $pageResult->cursorBefore;
            }
            $totalResult->cursorAfter = $pageResult->cursorAfter;
            $totalResult->isHalted = $pageResult->isHalted;
            $totalResult->haltReasonCode = $pageResult->haltReasonCode;
            if ($pageResult->isHalted) {
                break;
            }
            $totalResult->pageCount++;
            $totalResult->readEvents += $pageResult->readEvents;
            $totalResult->handledEvents += $pageResult->handledEvents;
            $totalResult->deadLetteredEvents += $pageResult->deadLetteredEvents;
            $totalResult->isCaughtUp = $pageResult->isCaughtUp;
            if ($heartbeat !== null && $heartbeat() === false) {
                $totalResult->isLockLost = true;
                break;
            }
            if ($pageResult->isCaughtUp) {
                break;
            }
        }
        return $totalResult;
    }

    /**
     * One page: read after the stored cursor with the stored epoch, handle it and store the cursor after it, in one
     * host transaction.
     *
     * Every event (a run of PURGED events: one unit, handed on per space) runs in its own savepoint. When one fails,
     * the events before it stay, the cursor is stored right before it with its error count, the transaction commits and
     * the error is thrown: the next run reads from that event. When the same event failed
     * {@see self::MAX_EVENT_ATTEMPTS} times it is dead-lettered (issue log) and the page goes on after it. A busy or
     * restarting drive service ({@see DriveServiceUnavailableException::isTransientRefusal()}) stops the page the same
     * way but counts no attempt: the event is fine, it is never dead-lettered for it.
     *
     * Epoch: the cursor row keeps the feed's `epoch` and sends it with every page; a row without one
     * (the first page after the update, or after a reset) takes the page's. A 409 `CURSOR_FROM_OTHER_EPOCH` (a restored
     * service), or a page of another epoch, halts the consumer (issue log CRITICAL,
     * {@see DriveFeedConsumerCursor::$haltReasonCode}): it reads nothing until `app:clouddrive:feed:reset-cursor
     * --to-start` ({@see self::resetCursorOfConsumer()}).
     *
     * @throws BadRequestException a stored cursor that is not `"<txid>:<id>"`
     * @throws InternalErrorException the service answered a cursor before the stored one
     * @throws Throwable the error of an event that failed fewer than {@see self::MAX_EVENT_ATTEMPTS} times
     */
    public function consumePage(string $consumerName = self::DEFAULT_CONSUMER_NAME, int $pageSize = self::DEFAULT_PAGE_SIZE): DriveFeedConsumeResult
    {
        $pageSize = max(1, min(static::MAX_PAGE_SIZE, $pageSize));
        $cursorRow = $this->findCursorRow($consumerName);
        $cursorBefore = static::normalizeCursor($cursorRow?->cursor);
        $epochBefore = $cursorRow !== null && $cursorRow->epoch !== null && $cursorRow->epoch !== '' ? $cursorRow->epoch : null;
        $driveFeedConsumeResult = new DriveFeedConsumeResult();
        $driveFeedConsumeResult->cursorBefore = $cursorBefore;
        $driveFeedConsumeResult->cursorAfter = $cursorBefore;
        if ($cursorRow !== null && $cursorRow->haltReasonCode !== null && $cursorRow->haltReasonCode !== '') {
            $driveFeedConsumeResult->isHalted = true;
            $driveFeedConsumeResult->haltReasonCode = $cursorRow->haltReasonCode;
            return $driveFeedConsumeResult;
        }
        try {
            /** @var DriveServiceResponse $response */
            $response = $this->getDriveCallContextsService()->runWithContext(DriveCallContext::forSystem(static::SYSTEM_JOB), $this->readFeedPage(...), $cursorBefore, $epochBefore, $pageSize);
        } catch (DriveServiceConflictException $driveServiceConflictException) {
            if ($driveServiceConflictException->reasonCode !== static::REASON_CURSOR_FROM_OTHER_EPOCH) {
                throw $driveServiceConflictException;
            }
            $this->haltConsumer($consumerName, $cursorRow, $driveServiceConflictException->epoch, $driveServiceConflictException);
            return $this->buildHaltedResult($driveFeedConsumeResult);
        }
        $pageEpoch = is_string($response->get('epoch')) && $response->get('epoch') !== '' ? (string)$response->get('epoch') : null;
        if ($epochBefore !== null && $pageEpoch !== null && $pageEpoch !== $epochBefore) {
            $exceptionDetails = null;
            $this->haltConsumer($consumerName, $cursorRow, $pageEpoch, new InternalErrorException(sprintf('The drive feed answered a page of epoch %s to a cursor of epoch %s.', $pageEpoch, $epochBefore), $exceptionDetails));
            return $this->buildHaltedResult($driveFeedConsumeResult);
        }
        $events = array_values(ExternalDriveBlobsService::findElementsOfSet($response->get('driveChangeEvents')));
        $nextCursor = static::normalizeCursor(is_string($response->get('nextCursor')) ? $response->get('nextCursor') : $cursorBefore);
        if (static::compareCursors($nextCursor, $cursorBefore) < 0) {
            throw new InternalErrorException(sprintf('The drive feed answered the cursor %s before the stored cursor %s of consumer "%s"; the cursor only moves forward.', $nextCursor ?? 'start', $cursorBefore ?? 'start', $consumerName));
        }
        $driveFeedConsumeResult->pageCount = 1;
        $driveFeedConsumeResult->readEvents = count($events);
        $driveFeedConsumeResult->isCaughtUp = count($events) < $pageSize;
        // before the page's transaction: a version the scan locked is noted in the conversations that wrote it (once
        // each, a repeated page notes nothing new; never fails the page)
        $this->noteLockedVersionsOfEvents($events);
        // the same events to the host's listeners, which tell the owner (the scan runs after every write)
        $this->reportRefusedFilesOfEvents($events);
        $cursorRow ??= DriveFeedConsumerCursor::newInstance();
        $cursorRow->consumerName = $consumerName;
        $cursorRow->epoch = $epochBefore ?? $pageEpoch;
        $eventFailure = $this->getDriveHostTransactionsService()->runInTransaction($this->handlePage(...), $events, $cursorRow, $cursorBefore, $nextCursor, $driveFeedConsumeResult);
        if ($eventFailure instanceof Throwable) {
            throw $eventFailure;
        }
        return $driveFeedConsumeResult;
    }

    /**
     * The `BLOCKED` events of the page to the agent conversations that wrote their versions
     * ({@see DriveAgentVersionLocksService}); nothing without the agent package. Never throws.
     *
     * @param stdClass[] $events
     */
    protected function noteLockedVersionsOfEvents(array $events): void
    {
        if (!DriveAgentVersionLocksService::isAvailable()) {
            return;
        }
        try {
            /** @var DriveAgentVersionLocksService $driveAgentVersionLocksService */
            $driveAgentVersionLocksService = DDDService::instance()->getService(DriveAgentVersionLocksService::class);
            $this->getDriveCallContextsService()->runWithContext(DriveCallContext::forSystem(static::SYSTEM_JOB), $driveAgentVersionLocksService->noteLockedVersionsOfEvents(...), $events);
        } catch (Throwable $noteFailure) {
            DDDService::instance()->getLogger()->warning('[CloudDrive] the locked versions of a feed page were not noted', ['reason' => $noteFailure->getMessage()]);
        }
    }

    /**
     * The `BLOCKED` events of the page to the host's {@see DriveRefusedFileListenerInterface}s (they tell the owner): one D5
     * read of the versions' states for the page, then each listener per refused file. Nothing without a listener. Never
     * throws: a listener's failure goes to the issue log and the page goes on (a repeated page reports again).
     *
     * @param stdClass[] $events
     */
    protected function reportRefusedFilesOfEvents(array $events): void
    {
        $blockedEvents = [];
        foreach ($events as $event) {
            if ((string)($event->eventType ?? '') === DriveChangeEvent::EVENT_BLOCKED && (int)($event->driveFileVersionId ?? 0) > 0) {
                $blockedEvents[] = $event;
            }
        }
        $refusedFileListeners = is_array($this->refusedFileListeners) ? $this->refusedFileListeners : iterator_to_array($this->refusedFileListeners, false);
        if ($blockedEvents === [] || $refusedFileListeners === []) {
            return;
        }
        try {
            $driveFileVersionStates = $this->getDriveCallContextsService()->runWithContext(
                DriveCallContext::forSystem(static::SYSTEM_JOB),
                $this->getDriveVersionsService()->findVersionStates(...),
                array_map(static fn (stdClass $event): int => (int)$event->driveFileVersionId, $blockedEvents)
            );
        } catch (Throwable $readFailure) {
            DDDService::instance()->getLogger()->warning('[CloudDrive] the states of refused versions were not read; reported without their reason', ['reason' => $readFailure->getMessage()]);
            $driveFileVersionStates = null;
        }
        foreach ($blockedEvents as $event) {
            $driveRefusedFile = static::buildRefusedFile($event, $driveFileVersionStates?->findByVersionId((int)$event->driveFileVersionId));
            foreach ($refusedFileListeners as $driveRefusedFileListener) {
                try {
                    $driveRefusedFileListener->onFileRefused($driveRefusedFile);
                } catch (Throwable $listenerFailure) {
                    $exceptionDetails = null;
                    $this->getIssuesLogService()->logThrowable(
                        new InternalErrorException(sprintf('A refused-file listener (%s) failed for version %d: %s', $driveRefusedFileListener::class, $driveRefusedFile->driveFileVersionId, DriveServiceClient::removeUrlsFromMessage($listenerFailure->getMessage())), $exceptionDetails, $listenerFailure),
                        LogLevel::ERROR,
                        ['driveFileVersionId' => $driveRefusedFile->driveFileVersionId, 'listener' => $driveRefusedFileListener::class],
                        false,
                        IssuesLogService::LOG_MESSAGE_SECTION_CLI
                    );
                }
            }
        }
    }

    /** A refused file from a `BLOCKED` event and its version's state (null when the state could not be read) */
    public static function buildRefusedFile(stdClass $event, ?DriveFileVersionState $driveFileVersionState): DriveRefusedFile
    {
        $driveRefusedFile = new DriveRefusedFile();
        $driveRefusedFile->driveSpaceId = (int)($event->driveSpaceId ?? 0);
        $driveRefusedFile->driveNodeId = isset($event->driveNodeId) ? (int)$event->driveNodeId : null;
        $driveRefusedFile->driveFileVersionId = (int)$event->driveFileVersionId;
        $driveRefusedFile->path = isset($event->path) ? (string)$event->path : null;
        $driveRefusedFile->authorPrincipalKey = isset($event->actorPrincipalKey) ? (string)$event->actorPrincipalKey : null;
        $driveFileVersion = $driveFileVersionState !== null && isset($driveFileVersionState->driveFileVersion) ? $driveFileVersionState->driveFileVersion : null;
        if ($driveFileVersion !== null) {
            $driveRefusedFile->versionNumber = isset($driveFileVersion->versionNumber) ? (int)$driveFileVersion->versionNumber : null;
            $driveRefusedFile->authorPrincipalKey = $driveFileVersion->authorPrincipalKey ?? $driveRefusedFile->authorPrincipalKey;
            $driveRefusedFile->onBehalfOfPrincipalKey = $driveFileVersion->onBehalfOfPrincipalKey ?? null;
            $driveRefusedFile->origin = $driveFileVersion->origin ?? null;
        }
        $driveRefusedFile->reasonCode = $driveFileVersionState?->blobStateReasonCode;
        return $driveRefusedFile;
    }

    /** J1 as SYSTEM: the page after `$cursor` (null: from the start), with the stored epoch (null: none yet) */
    protected function readFeedPage(?string $cursor, ?string $epoch, int $pageSize): DriveServiceResponse
    {
        return $this->getDriveServiceClient()->requestJson('GET', '/changes', ['after' => $cursor, 'epoch' => $epoch, 'limit' => $pageSize]);
    }

    /**
     * The events of a page in their units, each in its own savepoint, and the cursor row after them (inside the page's
     * host transaction). Answers the error of an event that stops the page (to be thrown after the commit), else null.
     *
     * @param stdClass[] $events
     */
    protected function handlePage(array $events, DriveFeedConsumerCursor $cursorRow, ?string $cursorBefore, ?string $nextCursor, DriveFeedConsumeResult $driveFeedConsumeResult): ?Throwable
    {
        $cursorAfter = $nextCursor;
        $eventFailure = null;
        foreach (static::buildEventUnits($events) as $driveFeedEventUnit) {
            $unitEvents = array_slice($events, $driveFeedEventUnit->firstIndex, $driveFeedEventUnit->lastIndex - $driveFeedEventUnit->firstIndex + 1);
            $unitKey = static::buildEventCursor($events[$driveFeedEventUnit->firstIndex]) ?? sprintf('%s@%d', $cursorBefore ?? 'start', $driveFeedEventUnit->firstIndex);
            try {
                $driveFeedConsumeResult->handledEvents += (int)$this->getDriveHostTransactionsService()->runInSavepoint($this->handleEvents(...), $unitEvents);
            } catch (Throwable $throwable) {
                if ($throwable instanceof DriveServiceUnavailableException && $throwable->isTransientRefusal()) {
                    // the drive is busy, the event is fine: no attempt is counted, the next run reads from it
                    $cursorAfter = $driveFeedEventUnit->firstIndex > 0 ? (static::buildEventCursor($events[$driveFeedEventUnit->firstIndex - 1]) ?? $cursorBefore) : $cursorBefore;
                    $eventFailure = $throwable;
                    break;
                }
                $attempts = ($cursorRow->failingEventCursor === $unitKey ? (int)$cursorRow->failedAttempts : 0) + 1;
                if ($attempts < static::MAX_EVENT_ATTEMPTS) {
                    // the events before this one stay; the next run reads from it
                    $cursorRow->failingEventCursor = $unitKey;
                    $cursorRow->failedAttempts = $attempts;
                    $cursorAfter = $driveFeedEventUnit->firstIndex > 0 ? (static::buildEventCursor($events[$driveFeedEventUnit->firstIndex - 1]) ?? $cursorBefore) : $cursorBefore;
                    $eventFailure = $throwable;
                    break;
                }
                $this->reportDeadLetteredEvents((string)$cursorRow->consumerName, $unitKey, $unitEvents, $attempts, $throwable);
                $driveFeedConsumeResult->deadLetteredEvents += static::countHandledEvents($unitEvents);
            }
            if ($cursorRow->failingEventCursor !== null) {
                // handled or dead-lettered: the error count of this event is done
                $cursorRow->failingEventCursor = null;
                $cursorRow->failedAttempts = 0;
            }
        }
        if (static::compareCursors($cursorAfter, $cursorBefore) < 0) {
            $cursorAfter = $cursorBefore;
        }
        $cursorRow->cursor = $cursorAfter;
        $cursorRow->handledEvents = (int)($cursorRow->handledEvents ?? 0) + $driveFeedConsumeResult->handledEvents;
        $cursorRow->consumedAt = new DateTime();
        $this->storeCursorRow($cursorRow);
        $driveFeedConsumeResult->cursorAfter = $cursorAfter;
        return $eventFailure;
    }

    /** @param stdClass[] $events How many of the events are of a handled type */
    public static function countHandledEvents(array $events): int
    {
        $handledEventCount = 0;
        foreach ($events as $event) {
            if (in_array((string)($event->eventType ?? ''), static::HANDLED_EVENT_TYPES, true)) {
                $handledEventCount++;
            }
        }
        return $handledEventCount;
    }

    protected function buildHaltedResult(DriveFeedConsumeResult $driveFeedConsumeResult): DriveFeedConsumeResult
    {
        $driveFeedConsumeResult->isHalted = true;
        $driveFeedConsumeResult->haltReasonCode = static::REASON_CURSOR_FROM_OTHER_EPOCH;
        return $driveFeedConsumeResult;
    }

    /**
     * The units of a page, each handled in its own savepoint: one event of SPACE_ERASED or TRANSFER_PREPARED, or a run
     * of PURGED events (handed on per space, as before); events of other types belong to no unit
     *
     * @param stdClass[] $events
     * @return DriveFeedEventUnit[]
     */
    public static function buildEventUnits(array $events): array
    {
        $driveFeedEventUnits = [];
        $purgeRun = null;
        foreach (array_values($events) as $eventIndex => $event) {
            $eventType = (string)($event->eventType ?? '');
            if (!in_array($eventType, static::HANDLED_EVENT_TYPES, true)) {
                continue;
            }
            if ($eventType === static::EVENT_PURGED) {
                $purgeRun ??= DriveFeedEventUnit::create($eventIndex, $eventIndex);
                $purgeRun->lastIndex = $eventIndex;
                continue;
            }
            if ($purgeRun !== null) {
                $driveFeedEventUnits[] = $purgeRun;
                $purgeRun = null;
            }
            $driveFeedEventUnits[] = DriveFeedEventUnit::create($eventIndex, $eventIndex);
        }
        if ($purgeRun !== null) {
            $driveFeedEventUnits[] = $purgeRun;
        }
        return $driveFeedEventUnits;
    }

    /** The cursor of one event, `"<txid>:<id>"` (the feed's `nextCursor` after it); null when the event lacks either */
    public static function buildEventCursor(stdClass $event): ?string
    {
        if (!isset($event->txid, $event->id) || !is_numeric($event->txid) || !is_numeric($event->id)) {
            return null;
        }
        return static::normalizeCursor((string)$event->txid . ':' . (string)$event->id);
    }

    /**
     * Orders two cursors (`-1`, `0`, `1`); null (the start) comes first. Compared as decimal digits, txid then id, so
     * values beyond PHP's integers stay exact.
     */
    public static function compareCursors(?string $leftCursor, ?string $rightCursor): int
    {
        $leftCursor = static::normalizeCursor($leftCursor);
        $rightCursor = static::normalizeCursor($rightCursor);
        if ($leftCursor === null || $rightCursor === null) {
            return ($leftCursor === null ? 0 : 1) <=> ($rightCursor === null ? 0 : 1);
        }
        $leftParts = explode(':', $leftCursor);
        $rightParts = explode(':', $rightCursor);
        foreach ([0, 1] as $partIndex) {
            $comparison = [strlen($leftParts[$partIndex]), $leftParts[$partIndex]] <=> [strlen($rightParts[$partIndex]), $rightParts[$partIndex]];
            if ($comparison !== 0) {
                return $comparison;
            }
        }
        return 0;
    }

    /** Reports events given up after their attempts to the host's issue log (consumer, cursor, type, attempts, the last error) */
    protected function reportDeadLetteredEvents(string $consumerName, string $eventCursor, array $events, int $attempts, Throwable $lastThrowable): void
    {
        $eventTypes = array_values(array_unique(array_map(static fn (stdClass $event): string => (string)($event->eventType ?? ''), $events)));
        $exceptionDetails = null;
        $this->getIssuesLogService()->logThrowable(
            new InternalErrorException(sprintf(
                'Drive feed consumer "%s" passed over %s at %s after %d attempts: %s',
                $consumerName,
                implode(', ', $eventTypes),
                $eventCursor,
                $attempts,
                DriveServiceClient::removeUrlsFromMessage($lastThrowable::class . ': ' . $lastThrowable->getMessage())
            ), $exceptionDetails, $lastThrowable),
            LogLevel::ERROR,
            [
                'consumerName' => $consumerName,
                'eventCursor' => $eventCursor,
                'eventType' => implode(',', $eventTypes),
                'eventCount' => count($events),
                'attempts' => $attempts,
                'serviceRelease' => DriveServiceClient::findServiceReleaseOfThrowable($lastThrowable),
            ],
            false,
            IssuesLogService::LOG_MESSAGE_SECTION_CLI
        );
    }

    /**
     * Halts a consumer whose cursor the service refused or whose page is of another epoch: one issue-log entry
     * (CRITICAL; the stored and the service's epoch, the service's release), the halt on its row; cursor and epoch stay
     */
    protected function haltConsumer(string $consumerName, ?DriveFeedConsumerCursor $cursorRow, ?string $serviceEpoch, Throwable $throwable): void
    {
        $cursorRow ??= DriveFeedConsumerCursor::newInstance();
        $cursorRow->consumerName = $consumerName;
        $cursorRow->haltReasonCode = static::REASON_CURSOR_FROM_OTHER_EPOCH;
        $cursorRow->haltedAt = new DateTime();
        $this->storeCursorRow($cursorRow);
        $exceptionDetails = null;
        $this->getIssuesLogService()->logThrowable(
            new InternalErrorException(sprintf(
                'Drive feed consumer "%s" halted: its cursor %s of epoch %s is from another epoch than the service\'s %s (%s). Check the drive service (restore drill), then run app:clouddrive:feed:reset-cursor --consumer=%s --to-start.',
                $consumerName,
                $cursorRow->cursor ?? 'start',
                $cursorRow->epoch ?? 'none',
                $serviceEpoch ?? 'unknown',
                static::REASON_CURSOR_FROM_OTHER_EPOCH,
                $consumerName
            ), $exceptionDetails, $throwable),
            LogLevel::CRITICAL,
            [
                'consumerName' => $consumerName,
                'cursor' => $cursorRow->cursor,
                'epoch' => $cursorRow->epoch,
                'serviceEpoch' => $serviceEpoch,
                'reasonCode' => static::REASON_CURSOR_FROM_OTHER_EPOCH,
                'serviceRelease' => DriveServiceClient::findServiceReleaseOfThrowable($throwable),
            ],
            false,
            IssuesLogService::LOG_MESSAGE_SECTION_CLI
        );
    }

    /**
     * Handles the events of one page in their order; answers how many it acted on. PURGED events of one space are
     * handed to the port together.
     *
     * @param stdClass[] $events
     */
    protected function handleEvents(array $events): int
    {
        $handledEvents = 0;
        $purgedNodeIdsBySpaceId = [];
        foreach ($events as $event) {
            $eventType = (string)($event->eventType ?? '');
            if (!in_array($eventType, static::HANDLED_EVENT_TYPES, true)) {
                continue;
            }
            $handledEvents++;
            if ($eventType === static::EVENT_PURGED) {
                if (isset($event->driveSpaceId, $event->driveNodeId)) {
                    $purgedNodeIdsBySpaceId[(int)$event->driveSpaceId][] = (int)$event->driveNodeId;
                }
                continue;
            }
            // a purge before an erase or a transfer of the same space is handed on first: the order of the feed holds
            $this->notifyPurgedNodes($purgedNodeIdsBySpaceId);
            $purgedNodeIdsBySpaceId = [];
            $payload = $event->payload ?? null;
            $payload = $payload instanceof stdClass ? $payload : new stdClass();
            if ($eventType === static::EVENT_SPACE_ERASED) {
                $this->handleSpaceErased($event, $payload);
            } else {
                $this->handleTransferPrepared($payload);
            }
        }
        $this->notifyPurgedNodes($purgedNodeIdsBySpaceId);
        return $handledEvents;
    }

    /** @param array<int, int[]> $purgedNodeIdsBySpaceId */
    protected function notifyPurgedNodes(array $purgedNodeIdsBySpaceId): void
    {
        foreach ($purgedNodeIdsBySpaceId as $driveSpaceId => $driveNodeIds) {
            $this->getDriveNodeLifecycleListenersService()->notifyNodesPurged(static::buildSpaceReference((int)$driveSpaceId, null), $driveNodeIds);
        }
    }

    /** SPACE_ERASED: every node of the space to the purge port, and a connected drive's mirror rows of the space */
    protected function handleSpaceErased(stdClass $event, stdClass $payload): void
    {
        $driveSpaceId = (int)($payload->driveSpaceId ?? $event->driveSpaceId ?? 0);
        if ($driveSpaceId <= 0) {
            return;
        }
        $driveNodeIds = array_values(array_map('intval', array_filter((array)($payload->driveNodeIds ?? []), 'is_numeric')));
        $driveSpace = static::buildSpaceReference($driveSpaceId, isset($payload->spaceKey) && is_string($payload->spaceKey) ? $payload->spaceKey : null);
        $this->getDriveNodeLifecycleListenersService()->notifyNodesPurged($driveSpace, $driveNodeIds);
        $this->getExternalDriveSpacesService()->deleteMirrorOfSpace($driveSpaceId);
    }

    /** TRANSFER_PREPARED: the host re-links its rows (port), then the transfer's finalize (H4) goes into the outbox */
    protected function handleTransferPrepared(stdClass $payload): void
    {
        $driveTransferId = (int)($payload->driveTransferId ?? 0);
        $sourceDriveSpaceId = (int)($payload->sourceDriveSpaceId ?? 0);
        $targetDriveSpaceId = (int)($payload->targetDriveSpaceId ?? 0);
        if ($driveTransferId <= 0 || $sourceDriveSpaceId <= 0 || $targetDriveSpaceId <= 0) {
            return;
        }
        $driveTransferredNodes = new DriveTransferredNodes();
        $sourceNodes = DriveNodes::newInstance();
        foreach (ExternalDriveBlobsService::findElementsOfSet($payload->transferredNodes ?? null) as $transferredNodeData) {
            $driveTransferredNode = new DriveTransferredNode();
            $driveTransferredNode->sourceDriveNodeId = (int)($transferredNodeData->sourceDriveNodeId ?? 0);
            $driveTransferredNode->targetDriveNodeId = (int)($transferredNodeData->targetDriveNodeId ?? 0);
            if ($driveTransferredNode->sourceDriveNodeId <= 0 || $driveTransferredNode->targetDriveNodeId <= 0) {
                continue;
            }
            $driveTransferredNodes->add($driveTransferredNode);
            $sourceNode = DriveNode::newInstance();
            $sourceNode->id = $driveTransferredNode->sourceDriveNodeId;
            $sourceNode->driveSpaceId = $sourceDriveSpaceId;
            $sourceNodes->add($sourceNode);
        }
        $sourceDriveSpace = static::buildSpaceReference($sourceDriveSpaceId, null);
        $targetDriveSpace = static::buildSpaceReference($targetDriveSpaceId, null);
        foreach ($this->transferListeners as $driveSpaceTransferListener) {
            // inside the event's savepoint: a listener that fails rolls this event back, it is read again (no finalize)
            $driveSpaceTransferListener->onNodesTransferred($sourceNodes, $sourceDriveSpace, $targetDriveSpace, $driveTransferredNodes);
        }
        $this->getDriveOutboxService()->enqueueTransferFinalize($driveTransferId, static::SYSTEM_JOB);
    }

    /** A space as the ports take it when only its id (and key) are known: its rows may be gone in the service */
    public static function buildSpaceReference(int $driveSpaceId, ?string $spaceKey): DriveSpace
    {
        $driveSpace = DriveSpace::newInstance();
        $driveSpace->id = $driveSpaceId;
        $driveSpace->spaceKey = $spaceKey;
        return $driveSpace;
    }

    /**
     * The feed cursor `"<txid>:<id>"` (both decimal, opaque otherwise); null or `''` = from the start
     *
     * @throws BadRequestException
     */
    public static function normalizeCursor(?string $cursor): ?string
    {
        if ($cursor === null || trim($cursor) === '') {
            return null;
        }
        if (preg_match('/^(\d{1,20}):(\d{1,20})$/', trim($cursor), $cursorMatches) !== 1) {
            throw new BadRequestException(sprintf('"%s" is no feed cursor ("<txid>:<id>").', mb_substr($cursor, 0, 64)));
        }
        return (ltrim($cursorMatches[1], '0') ?: '0') . ':' . (ltrim($cursorMatches[2], '0') ?: '0');
    }

    /** The cursor row of a consumer (cursor, epoch, halt, error count); null: it never read */
    public function findCursorRowOfConsumer(string $consumerName = self::DEFAULT_CONSUMER_NAME): ?DriveFeedConsumerCursor
    {
        return $this->findCursorRow($consumerName);
    }

    /** The stored cursor of a consumer (null: it never read) */
    public function findCursorOfConsumer(string $consumerName = self::DEFAULT_CONSUMER_NAME): ?string
    {
        return $this->findCursorRow($consumerName)?->cursor;
    }

    /**
     * An operator's reset (`app:clouddrive:feed:reset-cursor --to-start`, the restore drill): cursor and epoch go, a
     * halt and the error count are cleared; the next run reads the feed from its start and takes the page's epoch (the
     * handlers are idempotent). The only way out of a halt.
     */
    public function resetCursorOfConsumer(string $consumerName): DriveFeedConsumerCursor
    {
        $cursorRow = $this->findCursorRow($consumerName) ?? DriveFeedConsumerCursor::newInstance();
        $cursorRow->consumerName = $consumerName;
        $cursorRow->cursor = null;
        $cursorRow->epoch = null;
        $cursorRow->haltReasonCode = null;
        $cursorRow->haltedAt = null;
        $cursorRow->failingEventCursor = null;
        $cursorRow->failedAttempts = 0;
        $this->storeCursorRow($cursorRow);
        return $cursorRow;
    }

    /** Sets a consumer's cursor (an operator starting it at the feed's present, a test) */
    public function storeCursorOfConsumer(string $consumerName, ?string $cursor): void
    {
        $cursorRow = $this->findCursorRow($consumerName) ?? DriveFeedConsumerCursor::newInstance();
        $cursorRow->consumerName = $consumerName;
        $cursorRow->cursor = static::normalizeCursor($cursor);
        $this->storeCursorRow($cursorRow);
    }

    protected function findCursorRow(string $consumerName): ?DriveFeedConsumerCursor
    {
        $repository = DriveFeedConsumerCursors::getRepoClassInstance();
        $alias = $repository::getBaseModelAlias();
        $queryBuilder = $repository::createQueryBuilder(true);
        $queryBuilder->andWhere("{$alias}.consumerName = :consumerName")->setParameter('consumerName', $consumerName)->setMaxResults(1);
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            $cursorRows = $repository->find($queryBuilder, false);
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
        $cursorRow = $cursorRows?->first();
        return $cursorRow instanceof DriveFeedConsumerCursor ? $cursorRow : null;
    }

    protected function storeCursorRow(DriveFeedConsumerCursor $cursorRow): void
    {
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            $cursorRow->update();
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
    }

    protected function getDriveServiceClient(): DriveServiceClient
    {
        /** @var DriveServiceClient $driveServiceClient */
        $driveServiceClient = DDDService::instance()->getService(DriveServiceClient::class);
        return $driveServiceClient;
    }

    protected function getDriveCallContextsService(): DriveCallContextsService
    {
        /** @var DriveCallContextsService $driveCallContextsService */
        $driveCallContextsService = DDDService::instance()->getService(DriveCallContextsService::class);
        return $driveCallContextsService;
    }

    protected function getDriveVersionsService(): DriveVersionsService
    {
        /** @var DriveVersionsService $driveVersionsService */
        $driveVersionsService = DDDService::instance()->getService(DriveVersionsService::class);
        return $driveVersionsService;
    }

    protected function getDriveHostTransactionsService(): DriveHostTransactionsService
    {
        /** @var DriveHostTransactionsService $driveHostTransactionsService */
        $driveHostTransactionsService = DDDService::instance()->getService(DriveHostTransactionsService::class);
        return $driveHostTransactionsService;
    }

    protected function getDriveNodeLifecycleListenersService(): DriveNodeLifecycleListenersService
    {
        /** @var DriveNodeLifecycleListenersService $driveNodeLifecycleListenersService */
        $driveNodeLifecycleListenersService = DDDService::instance()->getService(DriveNodeLifecycleListenersService::class);
        return $driveNodeLifecycleListenersService;
    }

    protected function getDriveOutboxService(): DriveOutboxService
    {
        /** @var DriveOutboxService $driveOutboxService */
        $driveOutboxService = DDDService::instance()->getService(DriveOutboxService::class);
        return $driveOutboxService;
    }

    protected function getIssuesLogService(): IssuesLogService
    {
        /** @var IssuesLogService $issuesLogService */
        $issuesLogService = DDDService::instance()->getService(IssuesLogService::class);
        return $issuesLogService;
    }

    protected function getExternalDriveSpacesService(): ExternalDriveSpacesService
    {
        /** @var ExternalDriveSpacesService $externalDriveSpacesService */
        $externalDriveSpacesService = DDDService::instance()->getService(ExternalDriveSpacesService::class);
        return $externalDriveSpacesService;
    }
}
