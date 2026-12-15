<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents\Support;

use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Drives\AgentDriveMountSearch;
use DDD\Domain\CloudDrive\Entities\Remote\DriveServiceCall;
use DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveFileFinderService;
use DDD\Domain\CloudDrive\Services\AI\MountSearches\TimedOut\CloudDriveAgentDriveQuickAnsweringMountSearchLoaderService;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceResponse;
use RuntimeException;

/**
 * The quick-answering loader with a canned answer of the drive service (null: the quick search fails too) and the
 * calls it sent; the plans of an unanswered group are seeded as its answer would keep them
 */
class CannedQuickAnsweringMountSearchLoaderService extends CloudDriveAgentDriveQuickAnsweringMountSearchLoaderService
{
    /** @var DriveServiceCall[] */
    public array $sentQuickCalls = [];

    public function __construct(public ?DriveServiceResponse $cannedAnswer, public CloudDriveAgentDriveFileFinderService $finder)
    {
    }

    public function seedUnansweredGroup(AgentToolCallProvenance $callProvenance, AgentDriveMountSearch $agentDriveMountSearch, array $groupedPlans): void
    {
        $this->keepPlansOfUnansweredGroup($callProvenance, $agentDriveMountSearch, $groupedPlans);
    }

    protected function requestQuickAnswer(DriveServiceCall $driveServiceCall): ?DriveServiceResponse
    {
        $this->sentQuickCalls[] = $driveServiceCall;
        if ($this->cannedAnswer === null) {
            throw new RuntimeException('no answer within the quick time');
        }
        return $this->cannedAnswer;
    }

    protected function getCloudDriveAgentDriveFileFinderService(): CloudDriveAgentDriveFileFinderService
    {
        return $this->finder;
    }
}
