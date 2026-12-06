<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListPage;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodes;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\AI\AgentDriveServiceCallsService;
use DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveFileFinderService;
use DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveStoreService;

/**
 * The drive finder over a given store, without a drive service: records the spaces it required and the search
 * parameters it sent, answers every search with the given nodes
 */
class RecordingAgentDriveFileFinderService extends CloudDriveAgentDriveFileFinderService
{
    /** @var int[] The space ids the finder required, in order */
    public array $requiredSpaceIds = [];

    /** @var array<int, array<string, mixed>> The space id and parameters of every search, in order */
    public array $sentSearches = [];

    public DriveNodes $answeredNodes;

    public function __construct(protected CloudDriveAgentDriveStoreService $cloudDriveAgentDriveStoreService)
    {
        $this->answeredNodes = new DriveNodes();
    }

    protected function requireSpace(int $driveSpaceId): DriveSpace
    {
        $this->requiredSpaceIds[] = $driveSpaceId;
        $driveSpace = new DriveSpace();
        $driveSpace->id = $driveSpaceId;
        return $driveSpace;
    }

    protected function getCloudDriveAgentDriveStoreService(): CloudDriveAgentDriveStoreService
    {
        return $this->cloudDriveAgentDriveStoreService;
    }

    protected function getAgentDriveServiceCallsService(): AgentDriveServiceCallsService
    {
        $recordingFinder = $this;
        return new class ($recordingFinder) extends AgentDriveServiceCallsService {
            public function __construct(protected RecordingAgentDriveFileFinderService $recordingFinder)
            {
            }

            public function searchSpace(int $driveSpaceId, array $searchParameters): DriveNodeListPage
            {
                $this->recordingFinder->sentSearches[] = ['driveSpaceId' => $driveSpaceId] + $searchParameters;
                $driveNodeListPage = new DriveNodeListPage();
                $driveNodeListPage->driveNodes = $this->recordingFinder->answeredNodes;
                return $driveNodeListPage;
            }
        };
    }
}
