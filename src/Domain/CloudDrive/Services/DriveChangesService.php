<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services;

use DDD\Domain\Base\Services\EntitiesService;
use DDD\Domain\CloudDrive\Entities\Changes\DriveChangeEvent;
use DDD\Domain\CloudDrive\Entities\Changes\DriveChangeEventListItem;
use DDD\Domain\CloudDrive\Entities\Changes\DriveChangeEventListItems;
use DDD\Domain\CloudDrive\Entities\Changes\DriveChangeEvents;
use DDD\Domain\CloudDrive\Entities\Contexts\DriveCallContext;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveWorkingCopy;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceCallsTrait;
use DDD\Infrastructure\Exceptions\BadRequestException;

/**
 * The changes and the history of the drive service's nodes as the host reads them: a node's history (C14, names
 * filled here), the application's own events on a node (C15), a space's newest sequence (I4) and the changes one
 * working copy made (I12). Recording a change, the access log and its purge are the service's; the changes since a
 * cursor of a working copy are {@see DriveWorkingCopiesService::findChangesSince()} (I11).
 */
class DriveChangesService extends EntitiesService
{
    use DriveServiceCallsTrait;

    public const DEFAULT_ENTITY_CLASS = DriveChangeEvent::class;

    public const int MAX_CHANGES_PER_PAGE = 5000;

    public const int DEFAULT_NODE_HISTORY_LIMIT = 20;

    public const int MAX_NODE_HISTORY_LIMIT = 200;

    /** @var string An application's event type: upper case, digits and `_`, 2 to 64 characters */
    public const string HOST_EVENT_TYPE_PATTERN = '/^[A-Z][A-Z0-9_]{1,63}$/';

    /** A change is read through its node's history (C14) or a working copy (I11, I12): no route reads one by id */
    public function find(string|int|null $entityId, bool $useEntityRegistrCache = true): ?DriveChangeEvent
    {
        return null;
    }

    /**
     * The account the current call acts as (the context's acting principal, `account:<id>`), null for a system job.
     * 0.9's hook: a host that acts for others overrides the context provider ({@see DriveCallContextProviderService})
     * instead.
     */
    public function findActingAccountIdOfCurrentCaller(): ?int
    {
        return DriveCallContext::accountIdOfPrincipalKey($this->getDriveCallContextsService()->findActingPrincipalKey());
    }

    /** The account the current call acts for (the context's `onBehalfOf`), null when it acts for itself */
    public function findOnBehalfOfAccountIdOfCurrentCaller(): ?int
    {
        return DriveCallContext::accountIdOfPrincipalKey($this->getDriveCallContextsService()->findOnBehalfOfPrincipalKey());
    }

    /**
     * C15: records an event of the application on a node (e.g. `LINKED`, `UNLINKED`, `IMPORTED_TO_MEDIA_LIBRARY`): its
     * own type (upper case, digits and `_`, 2 to 64 characters, none of the drive's types) and a short detail. Who
     * acted and for whom are the call context's. Answers the event as the node's history shows it (names filled).
     *
     * @throws BadRequestException
     */
    public function recordHostEvent(DriveNode $driveNode, string $eventType, ?string $detail = null): ?DriveChangeEventListItem
    {
        $eventType = strtoupper(trim($eventType));
        if (preg_match(self::HOST_EVENT_TYPE_PATTERN, $eventType) !== 1) {
            throw new BadRequestException(sprintf('"%s" is no event type (upper case, digits and _, 2 to 64 characters).', $eventType));
        }
        $driveServiceResponse = $this->writeToService('POST', '/nodes/' . (int)$driveNode->id . '/hostEvents', [
            'eventType' => $eventType,
            'detail' => $detail,
        ]);
        $driveChangeEventListItem = $driveServiceResponse->hydrate('item', DriveChangeEventListItem::class);
        if (!$driveChangeEventListItem instanceof DriveChangeEventListItem) {
            return null;
        }
        $this->getDriveActorNamesService()->fillNames([$driveChangeEventListItem]);
        return $driveChangeEventListItem;
    }

    /**
     * C14: a node's history, newest first: its changes, its accesses and the application's events, at most `$limit`.
     * `$eventTypes` keeps these types only; `$eventGroup` keeps `changes` (everything but accesses) or `accesses`.
     * The actors' names are filled here.
     *
     * @param string[]|null $eventTypes
     * @throws BadRequestException
     */
    public function buildNodeHistory(DriveNode $driveNode, int $limit = self::DEFAULT_NODE_HISTORY_LIMIT, ?array $eventTypes = null, ?string $eventGroup = null): DriveChangeEventListItems
    {
        if ($eventGroup !== null && !in_array($eventGroup, [DriveChangeEvent::EVENT_GROUP_CHANGES, DriveChangeEvent::EVENT_GROUP_ACCESSES], true)) {
            throw new BadRequestException(sprintf('eventGroup is %s or %s.', DriveChangeEvent::EVENT_GROUP_CHANGES, DriveChangeEvent::EVENT_GROUP_ACCESSES));
        }
        $driveServiceResponse = $this->readFromService('GET', '/nodes/' . (int)$driveNode->id . '/events', [
            'limit' => max(1, min(self::MAX_NODE_HISTORY_LIMIT, $limit)),
            'eventTypes' => $eventTypes !== null && $eventTypes !== [] ? implode(',', array_map('strval', $eventTypes)) : null,
            'eventGroup' => $eventGroup,
        ]);
        $driveChangeEventListItems = $driveServiceResponse->hydrate('items', DriveChangeEventListItems::class) ?? new DriveChangeEventListItems();
        $this->getDriveActorNamesService()->fillNames([$driveChangeEventListItems]);
        return $driveChangeEventListItems;
    }

    /** I4: the space's newest change sequence (`spaceSeq`; 0 for a space without changes) */
    public function findNewestChangeId(int $driveSpaceId): int
    {
        return (int)($this->readFromService('GET', '/spaces/' . $driveSpaceId . '/changeSequence')->get('spaceSeq') ?? 0);
    }

    /**
     * I12: the changes one working copy made in its space, newest first, at most `$limit`; only the given event types
     * when named (e.g. [DriveChangeEvent::EVENT_CREATED]: the nodes it created, to clean up a throwaway working copy)
     *
     * @param string[]|null $eventTypes
     */
    public function findChangesOfWorkingCopy(DriveWorkingCopy $driveWorkingCopy, ?array $eventTypes = null, int $limit = self::MAX_CHANGES_PER_PAGE): DriveChangeEvents
    {
        $driveServiceResponse = $this->readFromService('GET', '/workingCopies/' . (int)$driveWorkingCopy->id . '/ownChanges', [
            'eventTypes' => $eventTypes !== null && $eventTypes !== [] ? implode(',', array_map('strval', $eventTypes)) : null,
            'limit' => max(1, min(self::MAX_CHANGES_PER_PAGE, $limit)),
        ]);
        return $driveServiceResponse->hydrate('driveChangeEvents', DriveChangeEvents::class) ?? new DriveChangeEvents();
    }

    /** Newest first; at the same moment an activity before a change, then the higher id first */
    public function compareHistoryListItemsNewestFirst(DriveChangeEventListItem $firstListItem, DriveChangeEventListItem $secondListItem): int
    {
        $timeComparison = ($secondListItem->occurredAt?->getTimestamp() ?? 0) <=> ($firstListItem->occurredAt?->getTimestamp() ?? 0);
        if ($timeComparison !== 0) {
            return $timeComparison;
        }
        if ($firstListItem->eventSource !== $secondListItem->eventSource) {
            return $firstListItem->eventSource === DriveChangeEventListItem::SOURCE_ACTIVITY ? -1 : 1;
        }
        return $secondListItem->id <=> $firstListItem->id;
    }
}
