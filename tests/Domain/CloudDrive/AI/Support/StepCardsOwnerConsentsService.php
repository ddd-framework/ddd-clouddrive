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
 * With ddd-agents 0.28.1 (`AgentStepConfirmationsService::REPLACED_IN_BUNDLE_TEXT`) a newer step for the same tool and
 * target key replaces the OPEN one of its list, as `replaceOpenStepsOfTheSameTargetInBundle()` does: the older step is
 * SUPERSEDED and leaves the list, a replaced head hands its list to the new step.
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
        $agentStepConfirmation->toolName = $request->toolName;
        $agentStepConfirmation->targetKey = $request->targetKey;
        $agentStepConfirmation->status = AgentStepConfirmation::STATUS_OPEN;
        $agentStepConfirmation->bundleKey = $request->bundleKey;
        $agentStepConfirmation->bundleStepConfirmationId = null;
        $bundleHead = $this->findOpenBundleHeadToJoin($request->bundleKey);
        if ($bundleHead !== null) {
            $agentStepConfirmation->bundleStepConfirmationId = (int)$bundleHead->id;
        }
        $this->storedSteps[(int)$agentStepConfirmation->id] = $agentStepConfirmation;
        $this->turnKeysOfSteps[(int)$agentStepConfirmation->id] = $this->currentTurnKey;
        if ($bundleHead !== null && static::doesAgentsReplaceStepsInBundle()) {
            $bundleHead = $this->replaceOpenStepsOfTheSameTarget($agentStepConfirmation, $bundleHead);
        }
        $verdict = $bundleHead !== null
            ? ((int)$bundleHead->id === (int)$agentStepConfirmation->id
                ? OwnerConsentVerdict::awaitingOwnerClick((int)$agentStepConfirmation->id, true)
                : OwnerConsentVerdict::awaitingOwnerClickInBundle((int)$agentStepConfirmation->id, (int)$bundleHead->id, count($this->findStepsOfCard($bundleHead))))
            : OwnerConsentVerdict::awaitingOwnerClick((int)$agentStepConfirmation->id, true);
        throw new OwnerConsentMissingException(OwnerConsentReservation::notReserved($request, $verdict)->buildModelFacingText());
    }

    public function markConsentUsed(?AgentToolCallProvenance $callProvenance, OwnerConsentReservation $reservation): void
    {
    }

    /** @return AgentStepConfirmation[] The cards the owner is shown: every step that joined no other and was not replaced */
    public function findCards(): array
    {
        return array_values(array_filter(
            $this->storedSteps,
            static fn (AgentStepConfirmation $step): bool => ($step->bundleStepConfirmationId ?? null) === null && !static::isReplaced($step)
        ));
    }

    /** Whether the installed ddd-agents replaces a step of the same target inside a list (0.28.1) */
    public static function doesAgentsReplaceStepsInBundle(): bool
    {
        return defined(AgentStepConfirmationsService::class . '::REPLACED_IN_BUNDLE_TEXT');
    }

    /** Whether a newer step of the same target replaced the step in its list */
    public static function isReplaced(AgentStepConfirmation $agentStepConfirmation): bool
    {
        return static::doesAgentsReplaceStepsInBundle() && AgentStepConfirmationsService::isReplacedInBundle($agentStepConfirmation);
    }

    /**
     * The OPEN steps of the new step's list for the same tool and target leave it (SUPERSEDED); a replaced head hands
     * the list to the new step.
     *
     * @return AgentStepConfirmation The head of the list after the replacement
     */
    protected function replaceOpenStepsOfTheSameTarget(AgentStepConfirmation $newStep, AgentStepConfirmation $bundleHead): AgentStepConfirmation
    {
        $replacedHead = null;
        foreach ($this->findStepsOfCard($bundleHead) as $stepOfList) {
            if ((int)$stepOfList->id === (int)$newStep->id || $stepOfList->status !== AgentStepConfirmation::STATUS_OPEN
                || $stepOfList->toolName !== $newStep->toolName || $stepOfList->targetKey !== $newStep->targetKey) {
                continue;
            }
            $stepOfList->status = AgentStepConfirmation::STATUS_SUPERSEDED;
            $stepOfList->resultExcerpt = sprintf(AgentStepConfirmationsService::REPLACED_IN_BUNDLE_TEXT, (int)$newStep->id);
            if ((int)$stepOfList->id === (int)$bundleHead->id) {
                $replacedHead = $stepOfList;
            }
        }
        if ($replacedHead === null) {
            return $bundleHead;
        }
        $newStep->bundleStepConfirmationId = null;
        foreach ($this->storedSteps as $storedStep) {
            if (($storedStep->bundleStepConfirmationId ?? null) === (int)$replacedHead->id && $storedStep->status === AgentStepConfirmation::STATUS_OPEN) {
                $storedStep->bundleStepConfirmationId = (int)$newStep->id;
            }
        }
        return $newStep;
    }

    /** @return AgentStepConfirmation[] The steps one card lists, head first */
    public function findStepsOfCard(AgentStepConfirmation $cardHead): array
    {
        $steps = [$cardHead];
        foreach ($this->storedSteps as $storedStep) {
            if (($storedStep->bundleStepConfirmationId ?? null) === (int)$cardHead->id && !static::isReplaced($storedStep)) {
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
