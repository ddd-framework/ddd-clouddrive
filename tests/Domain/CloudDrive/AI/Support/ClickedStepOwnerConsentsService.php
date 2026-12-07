<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support;

use DDD\Domain\AI\Entities\Conversations\StepConfirmations\AgentStepConfirmation;
use DDD\Domain\AI\Services\Conversations\Agent\OwnerConsentsService;

/**
 * ddd-agents' owner consent with one stored step the owner clicked (no store behind it): the click runs the step when
 * the tool describes it as the owner saw it (same lines hash), else the step changed and does not run.
 */
class ClickedStepOwnerConsentsService extends OwnerConsentsService
{
    public function __construct(public AgentStepConfirmation $clickedStep)
    {
    }

    protected function findClickedStep(int $stepConfirmationId): ?AgentStepConfirmation
    {
        return $stepConfirmationId === (int)$this->clickedStep->id ? $this->clickedStep : null;
    }
}
