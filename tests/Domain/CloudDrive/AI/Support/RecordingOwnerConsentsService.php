<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support;

use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Conversations\Agent\Decisions\OwnerConsent\OwnerConsentRequest;
use DDD\Domain\AI\Entities\Conversations\Agent\Decisions\OwnerConsent\OwnerConsentReservation;
use DDD\Domain\AI\Services\Conversations\Agent\OwnerConsentsService;
use ReflectionClass;

/**
 * The owner consent of the tests: records every step a write tool asks the owner for and answers a reservation, with
 * no conversation, decision model or store behind it.
 */
class RecordingOwnerConsentsService extends OwnerConsentsService
{
    /** @var OwnerConsentRequest[] The steps asked for, in order */
    public array $ownerConsentRequests = [];

    public function requireOwnerConsentForStep(?AgentToolCallProvenance $callProvenance, OwnerConsentRequest $request): OwnerConsentReservation
    {
        $this->ownerConsentRequests[] = $request;
        /** @var OwnerConsentReservation $ownerConsentReservation */
        $ownerConsentReservation = (new ReflectionClass(OwnerConsentReservation::class))->newInstanceWithoutConstructor();
        $ownerConsentReservation->request = $request;
        return $ownerConsentReservation;
    }
}
