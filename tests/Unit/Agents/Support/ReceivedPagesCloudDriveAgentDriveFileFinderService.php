<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents\Support;

use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Drives\AgentDriveFindRequest;
use DDD\Domain\CloudDrive\Entities\AI\Search\DriveMountSearchPlan;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListPage;
use DDD\Domain\CloudDrive\Services\DriveSearchService;

/**
 * The finder over spaces that exist by their id ({@see PlainSpacesCloudDriveAgentDriveFileFinderService}) with a
 * counting rerank, and a look at the pages a grouped answer handed over (received or jointly ranked)
 */
class ReceivedPagesCloudDriveAgentDriveFileFinderService extends PlainSpacesCloudDriveAgentDriveFileFinderService
{
    public CountingRerankDriveSearchService $countingRerankDriveSearchService;

    public function __construct()
    {
        parent::__construct();
        $this->countingRerankDriveSearchService = new CountingRerankDriveSearchService();
    }

    /** @return int[] the spaces whose pages were received for the mounts to take */
    public function findReceivedSpaceIds(): array
    {
        return array_keys($this->receivedPagesBySpaceId);
    }

    /** @return int[] the spaces whose pages wait in the prefetch (a joint first page) */
    public function findPrefetchedSpaceIds(): array
    {
        return array_keys($this->prefetchedPagesBySpaceId);
    }

    /** The page a mount of the plan takes (received, prefetched or searched) */
    public function takeSearchPageOfPlan(AgentToolCallProvenance $callProvenance, AgentDriveFindRequest $agentDriveFindRequest, DriveMountSearchPlan $driveMountSearchPlan): DriveNodeListPage
    {
        return $this->findSearchPageOfPlan($callProvenance, $agentDriveFindRequest, $driveMountSearchPlan);
    }

    protected function getDriveSearchService(): DriveSearchService
    {
        return $this->countingRerankDriveSearchService;
    }
}
