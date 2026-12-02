<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Integration\Agents\Support;

use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Conversations\Agent\Decisions\OwnerConsent\OwnerConsentRequest;
use DDD\Domain\AI\Entities\Conversations\Agent\Decisions\OwnerConsent\OwnerConsentReservation;
use DDD\Domain\AI\Services\Conversations\Agent\OwnerConsentsService;
use ReflectionClass;

/** The owner said yes to every step asked; the steps asked are recorded */
class TestOwnerConsentsService extends OwnerConsentsService
{
    /** @var OwnerConsentRequest[] */
    public array $askedRequests = [];

    public function requireOwnerConsentForStep(?AgentToolCallProvenance $callProvenance, OwnerConsentRequest $request): OwnerConsentReservation
    {
        $this->askedRequests[] = $request;
        /** @var OwnerConsentReservation $ownerConsentReservation */
        $ownerConsentReservation = (new ReflectionClass(OwnerConsentReservation::class))->newInstanceWithoutConstructor();
        return $ownerConsentReservation;
    }

    public function markConsentUsed(?AgentToolCallProvenance $callProvenance, OwnerConsentReservation $reservation): void
    {
    }
}
