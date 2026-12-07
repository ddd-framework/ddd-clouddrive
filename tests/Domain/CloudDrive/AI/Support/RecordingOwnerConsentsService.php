<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support;

use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Conversations\Agent\Decisions\OwnerConsent\OwnerConsentRequest;
use DDD\Domain\AI\Entities\Conversations\Agent\Decisions\OwnerConsent\OwnerConsentReservation;
use DDD\Domain\AI\Exceptions\Conversations\OwnerConsentMissingException;
use DDD\Domain\AI\Services\Conversations\Agent\OwnerConsentsService;
use ReflectionClass;

/**
 * The owner consent of the tests: records every step a write tool asks the owner for, with no conversation, decision
 * model or store behind it. The owner said yes (a reservation), or, with `isOwnerConsentGiven` false, has not answered
 * yet: the write waits (`OwnerConsentMissingException`, as ddd-agents answers a step held for the owner).
 */
class RecordingOwnerConsentsService extends OwnerConsentsService
{
    /** @var OwnerConsentRequest[] The steps asked for, in order */
    public array $ownerConsentRequests = [];

    public bool $isOwnerConsentGiven = true;

    public int $usedConsents = 0;

    public function requireOwnerConsentForStep(?AgentToolCallProvenance $callProvenance, OwnerConsentRequest $request): OwnerConsentReservation
    {
        $this->ownerConsentRequests[] = $request;
        if (!$this->isOwnerConsentGiven) {
            throw new OwnerConsentMissingException('NOT DONE: the owner has not confirmed this step yet.');
        }
        /** @var OwnerConsentReservation $ownerConsentReservation */
        $ownerConsentReservation = (new ReflectionClass(OwnerConsentReservation::class))->newInstanceWithoutConstructor();
        $ownerConsentReservation->request = $request;
        return $ownerConsentReservation;
    }

    public function markConsentUsed(?AgentToolCallProvenance $callProvenance, OwnerConsentReservation $reservation): void
    {
        $this->usedConsents++;
    }
}
