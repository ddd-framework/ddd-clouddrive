<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support;

use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Conversations\Agent\Decisions\OwnerConsent\OwnerConsentRequest;
use DDD\Domain\AI\Entities\Conversations\Agent\Decisions\OwnerConsent\OwnerConsentReservation;
use DDD\Domain\AI\Entities\Conversations\Agent\Decisions\OwnerConsent\OwnerConsentVerdict;
use DDD\Domain\AI\Entities\Conversations\StepConfirmations\AgentStepConfirmation;
use DDD\Domain\AI\Exceptions\Conversations\OwnerConsentMissingException;
use DDD\Domain\AI\Services\Conversations\Agent\AgentStepConfirmationsService;
use DDD\Domain\AI\Services\Conversations\Agent\OwnerConsentsService;

/**
 * ddd-agents' click to confirm without a store: a gated call of the agent stores its step and waits; a step with a
 * bundle key joins the open card (head) of the same key in the same turn, up to
 * `AgentStepConfirmationsService::MAXIMUM_STEPS_PER_BUNDLE`, as `AgentStepConfirmationsService::openForStep()` does.
 * The owner's click runs a stored step through ddd-agents' own check (`OwnerConsentsService` with the step found
 * here): it runs when the tool describes it as it was stored (same lines hash).
 */
class StepCardsOwnerConsentsService extends OwnerConsentsService
{
    /** @var AgentStepConfirmation[] Every step stored, by id */
    public array $storedSteps = [];

    /** The turn the agent's calls belong to (the owner message that started it) */
    public string $currentTurnKey = 'turn-1';

    /** @var array<int, string> The turn of every stored step, by id */
    protected array $turnKeysOfSteps = [];

    protected int $nextStepConfirmationId = 100;

    public function requireOwnerConsentForStep(?AgentToolCallProvenance $callProvenance, OwnerConsentRequest $request): OwnerConsentReservation
    {
        if ($callProvenance?->stepConfirmationId !== null) {
            return parent::requireOwnerConsentForStep($callProvenance, $request);
        }
        $agentStepConfirmation = AgentStepConfirmation::newInstance();
        $agentStepConfirmation->id = $this->nextStepConfirmationId++;
        $agentStepConfirmation->linesHash = AgentStepConfirmation::computeLinesHash($request);
        $agentStepConfirmation->bundleKey = $request->bundleKey;
        $agentStepConfirmation->bundleStepConfirmationId = null;
        $bundleHead = $this->findOpenBundleHeadToJoin($request->bundleKey);
        if ($bundleHead !== null) {
            $agentStepConfirmation->bundleStepConfirmationId = (int)$bundleHead->id;
        }
        $this->storedSteps[(int)$agentStepConfirmation->id] = $agentStepConfirmation;
        $this->turnKeysOfSteps[(int)$agentStepConfirmation->id] = $this->currentTurnKey;
        $verdict = $bundleHead !== null
            ? OwnerConsentVerdict::awaitingOwnerClickInBundle((int)$agentStepConfirmation->id, (int)$bundleHead->id, count($this->findStepsOfCard($bundleHead)))
            : OwnerConsentVerdict::awaitingOwnerClick((int)$agentStepConfirmation->id, true);
        throw new OwnerConsentMissingException(OwnerConsentReservation::notReserved($request, $verdict)->buildModelFacingText());
    }

    public function markConsentUsed(?AgentToolCallProvenance $callProvenance, OwnerConsentReservation $reservation): void
    {
    }

    /** @return AgentStepConfirmation[] The cards the owner is shown: every step that joined no other */
    public function findCards(): array
    {
        return array_values(array_filter($this->storedSteps, static fn (AgentStepConfirmation $step): bool => ($step->bundleStepConfirmationId ?? null) === null));
    }

    /** @return AgentStepConfirmation[] The steps one card lists, head first */
    public function findStepsOfCard(AgentStepConfirmation $cardHead): array
    {
        $steps = [$cardHead];
        foreach ($this->storedSteps as $storedStep) {
            if (($storedStep->bundleStepConfirmationId ?? null) === (int)$cardHead->id) {
                $steps[] = $storedStep;
            }
        }
        return $steps;
    }

    protected function findOpenBundleHeadToJoin(?string $bundleKey): ?AgentStepConfirmation
    {
        if ($bundleKey === null) {
            return null;
        }
        foreach (array_reverse($this->findCards()) as $cardHead) {
            if (($cardHead->bundleKey ?? null) === $bundleKey
                && $this->turnKeysOfSteps[(int)$cardHead->id] === $this->currentTurnKey
                && count($this->findStepsOfCard($cardHead)) < AgentStepConfirmationsService::MAXIMUM_STEPS_PER_BUNDLE) {
                return $cardHead;
            }
        }
        return null;
    }

    protected function findClickedStep(int $stepConfirmationId): ?AgentStepConfirmation
    {
        return $this->storedSteps[$stepConfirmationId] ?? null;
    }
}
