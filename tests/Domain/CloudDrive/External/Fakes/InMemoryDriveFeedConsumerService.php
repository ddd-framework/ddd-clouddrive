<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\External\Fakes;

use DDD\Domain\CloudDrive\Entities\Feed\DriveFeedConsumerCursor;
use DDD\Domain\CloudDrive\Services\Feed\DriveFeedConsumerService;
use stdClass;

/**
 * The feed consumer with its cursor rows in memory; records every event it acted on (type, space, node), so a test
 * sees that nothing was skipped and nothing handled twice. A cursor row is stored as a copy, as a database would.
 */
class InMemoryDriveFeedConsumerService extends DriveFeedConsumerService
{
    /** @var DriveFeedConsumerCursor[] by consumer name */
    public array $cursorRowsByConsumerName = [];

    /** @var string[] `<type> <space id> <node id or ->` of the events acted on, in order */
    public array $handledEventKeys = [];

    /** @var int[]|null only events of these spaces are recorded (a test on a shared server); null = all */
    public ?array $recordedSpaceIds = null;

    public function __construct()
    {
    }

    protected function handleEvents(array $events): int
    {
        foreach ($events as $event) {
            $eventType = (string)($event->eventType ?? '');
            $driveSpaceId = (int)($event->driveSpaceId ?? ($event->payload instanceof stdClass ? ($event->payload->driveSpaceId ?? 0) : 0));
            if (!in_array($eventType, static::HANDLED_EVENT_TYPES, true) || ($this->recordedSpaceIds !== null && !in_array($driveSpaceId, $this->recordedSpaceIds, true))) {
                continue;
            }
            $this->handledEventKeys[] = $eventType . ' ' . $driveSpaceId . ' ' . (isset($event->driveNodeId) ? (int)$event->driveNodeId : '-');
        }
        return parent::handleEvents($events);
    }

    protected function findCursorRow(string $consumerName): ?DriveFeedConsumerCursor
    {
        $cursorRow = $this->cursorRowsByConsumerName[$consumerName] ?? null;
        return $cursorRow !== null ? clone $cursorRow : null;
    }

    protected function storeCursorRow(DriveFeedConsumerCursor $cursorRow): void
    {
        $this->cursorRowsByConsumerName[(string)$cursorRow->consumerName] = clone $cursorRow;
    }
}
