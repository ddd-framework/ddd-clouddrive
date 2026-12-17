<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\AI\MountSearches\TimedOut;

use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Drives\AgentDriveFindRequest;
use DDD\Domain\AI\Entities\Drives\AgentDriveFindResult;
use DDD\Domain\AI\Entities\Drives\AgentDriveMount;
use DDD\Domain\AI\Entities\Drives\AgentDriveMountSearch;
use DDD\Domain\AI\Services\Drives\AgentDriveTimedOutMountSearchCompleter;
use DDD\Domain\CloudDrive\Entities\AI\Search\DriveMountSearchPlan;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListPage;
use DDD\Domain\CloudDrive\Entities\Remote\DriveServiceCall;
use DDD\Domain\CloudDrive\Services\AI\AgentDriveServiceCallsService;
use DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveFileFinderService;
use DDD\Domain\CloudDrive\Services\AI\MountSearches\Grouped\CloudDriveAgentDriveGroupedMountSearchLoaderService;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceResponse;
use Throwable;

/**
 * The drive's mount searches beside ddd-agents 2.26.1+ ({@see AgentDriveTimedOutMountSearchCompleter}): a search of our
 * spaces that did not answer by the deadline of `findFiles` (a drive service slow in its content search; with server
 * 3.16.1 and its `deadlineMilliseconds` a rare case) is answered by ONE quick search by name instead (the names took a
 * quarter of a second where the content search took 30 s), within {@see QUICK_ANSWER_SECONDS}: the place's set then
 * carries its name hits with `partialReason` NAMES_ONLY ("content not searched in time"), not "not searched in time"
 * with nothing. A grouped search (several spaces, one request) is answered by one search by name over the same spaces,
 * split into the mounts' pages. When that search fails too, the place stays timed out (its continuation searches it
 * again: then the service is unreachable, not slow).
 */
class CloudDriveAgentDriveQuickAnsweringMountSearchLoaderService extends CloudDriveAgentDriveGroupedMountSearchLoaderService implements AgentDriveTimedOutMountSearchCompleter
{
    /** Seconds the quick search by name may take after the deadline (one attempt, no retry) */
    public const float QUICK_ANSWER_SECONDS = 2.0;

    public function completeTimedOutMountSearch(AgentToolCallProvenance $callProvenance, AgentDriveMount $agentDriveMount, AgentDriveFindRequest $agentDriveFindRequest, AgentDriveMountSearch $agentDriveMountSearch): ?AgentDriveFindResult
    {
        $mountKey = $agentDriveMount->uniqueKey();
        $driveMountSearchPlan = $this->planCallProvenance === $callProvenance ? ($this->plansByMountKey[$mountKey] ?? null) : null;
        $driveNodeListPage = null;
        if ($driveMountSearchPlan !== null) {
            $driveNodeListPage = $this->findQuickPageOfSpace($driveMountSearchPlan);
        } elseif ($this->unansweredGroupCallProvenance === $callProvenance && isset($this->unansweredGroupPlansByGroupKey[$agentDriveMountSearch->mountKey])) {
            $groupPlans = $this->unansweredGroupPlansByGroupKey[$agentDriveMountSearch->mountKey];
            foreach ($groupPlans as $groupPlan) {
                if ($groupPlan->agentDriveMount?->uniqueKey() === $mountKey) {
                    $driveMountSearchPlan = $groupPlan;
                    break;
                }
            }
            if ($driveMountSearchPlan !== null) {
                $driveNodeListPage = $this->findQuickPagesOfGroup($agentDriveMountSearch->mountKey, $groupPlans)[$driveMountSearchPlan->driveSpaceId] ?? null;
            }
        }
        if ($driveMountSearchPlan === null || $driveNodeListPage === null) {
            return null;
        }
        // the quick answer asks nothing more (no stem candidates of a name search: a plan that goes on from a page)
        $quickPlan = clone $driveMountSearchPlan;
        $quickPlan->continuation = '';
        $agentDriveFindResult = $this->getCloudDriveAgentDriveFileFinderService()->buildFindResultOfPlan($callProvenance, $agentDriveFindRequest, $quickPlan, $driveNodeListPage);
        $agentDriveFindResult->partialReason = AgentDriveFindResult::PARTIAL_REASON_NAMES_ONLY;
        // a further page of the name search is no page of the content search: the place offers none
        $agentDriveFindResult->continuation = null;
        return $agentDriveFindResult;
    }

    /**
     * The search parameters of the quick search by name: the plan's filters without the content, the continuation, a
     * deadline and the place counts (a quick answer counts nothing; its place's total stays unknown)
     *
     * @param array<string, mixed> $searchParameters
     * @return array<string, mixed>
     */
    public static function buildNamesOnlySearchParameters(array $searchParameters): array
    {
        unset($searchParameters['inContent'], $searchParameters['continuation'], $searchParameters['deadlineMilliseconds'], $searchParameters['placeCounts']);
        return $searchParameters;
    }

    /** The page of one space's quick search by name; null when it failed or took longer than {@see QUICK_ANSWER_SECONDS} */
    protected function findQuickPageOfSpace(DriveMountSearchPlan $driveMountSearchPlan): ?DriveNodeListPage
    {
        $driveServiceCall = AgentDriveServiceCallsService::buildSearchSpaceCall($driveMountSearchPlan->driveSpaceId, static::buildNamesOnlySearchParameters($driveMountSearchPlan->searchParameters));
        try {
            $driveServiceResponse = $this->requestQuickAnswer($driveServiceCall);
            if ($driveServiceResponse === null) {
                return null;
            }
            $driveNodeListPage = AgentDriveServiceCallsService::readSearchPage($driveServiceResponse);
        } catch (Throwable) {
            return null;
        }
        CloudDriveAgentDriveFileFinderService::fillNodesOfItems($driveNodeListPage);
        return $driveNodeListPage;
    }

    /**
     * The pages of a group's quick search by name over its spaces (one request, once per group of the call), by space id;
     * empty when it failed
     *
     * @param DriveMountSearchPlan[] $groupPlans
     * @return array<int, DriveNodeListPage> method-local map
     */
    protected function findQuickPagesOfGroup(string $groupKey, array $groupPlans): array
    {
        if (!array_key_exists($groupKey, $this->quickPagesBySpaceIdByGroupKey)) {
            $driveSpaceIds = array_map(static fn (DriveMountSearchPlan $driveMountSearchPlan): int => $driveMountSearchPlan->driveSpaceId, $groupPlans);
            $driveServiceCall = static::buildCrossSpaceSearchCall($driveSpaceIds, static::buildNamesOnlySearchParameters($groupPlans[0]->searchParameters));
            try {
                $driveServiceResponse = $this->requestQuickAnswer($driveServiceCall);
                $this->quickPagesBySpaceIdByGroupKey[$groupKey] = $driveServiceResponse !== null ? static::splitCrossSpaceAnswerIntoPages($driveServiceResponse, $driveSpaceIds) : null;
            } catch (Throwable) {
                $this->quickPagesBySpaceIdByGroupKey[$groupKey] = null;
            }
        }
        return $this->quickPagesBySpaceIdByGroupKey[$groupKey] ?? [];
    }

    /** The 2xx answer of one attempt within {@see QUICK_ANSWER_SECONDS}; null for another status */
    protected function requestQuickAnswer(DriveServiceCall $driveServiceCall): ?DriveServiceResponse
    {
        $driveServiceResponse = $this->getDriveServiceClient()->requestJsonOnceWithin($driveServiceCall, static::QUICK_ANSWER_SECONDS);
        return $driveServiceResponse->statusCode >= 200 && $driveServiceResponse->statusCode < 300 ? $driveServiceResponse : null;
    }
}
