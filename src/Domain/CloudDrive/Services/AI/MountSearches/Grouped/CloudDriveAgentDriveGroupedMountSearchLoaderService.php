<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\AI\MountSearches\Grouped;

use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Drives\AgentDriveFindRequest;
use DDD\Domain\AI\Entities\Drives\AgentDriveMount;
use DDD\Domain\AI\Entities\Drives\AgentDriveMounts;
use DDD\Domain\AI\Entities\Drives\AgentDriveMountSearch;
use DDD\Domain\AI\Entities\Drives\AgentDriveMountSearches;
use DDD\Domain\AI\Services\Drives\AgentDriveGroupedMountSearchLoader;
use DDD\Domain\CloudDrive\Entities\AI\Search\DriveMountSearchPlan;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItems;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListPage;
use DDD\Domain\CloudDrive\Entities\Remote\DriveServiceCall;
use DDD\Domain\CloudDrive\Services\AI\AgentDriveServiceCallsService;
use DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveFileFinderService;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveAgentStoreService;
use DDD\Domain\CloudDrive\Services\AI\MountSearches\CloudDriveAgentDriveMountSearchLoaderService;
use DDD\Domain\CloudDrive\Services\DriveSearchService;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceResponse;
use Throwable;

/**
 * The first page of `findFiles` over several spaces of ours as ONE request ({@see AgentDriveGroupedMountSearchLoader},
 * ddd-agents 2.25.2+): the drive server's search across spaces (`GET /search` with `spaceIds`) instead of one C3
 * search per space. Its answer is split into one page per space (each item names its space), so every place keeps
 * its own hits and name; the pages are ranked together as the side-by-side pages are. A group the cross-space search
 * cannot answer (a folder, a continued page, mounts with different searches) goes per space as before; an answer that
 * cannot be read or that the server cut (`isCut`: not every space searched) leaves each mount to search the client's
 * way.
 */
class CloudDriveAgentDriveGroupedMountSearchLoaderService extends CloudDriveAgentDriveMountSearchLoaderService implements AgentDriveGroupedMountSearchLoader
{
    /** @var array<string, DriveMountSearchPlan> The plans of the call's grouped search, by mount key (implementation cache, never serialized) */
    protected array $groupedPlansByMountKey = [];

    public function isGroupableMount(AgentDriveMount $agentDriveMount): bool
    {
        return !ExternalDriveAgentStoreService::isExternalMount($agentDriveMount) && $this->getCloudDriveAgentDriveFileFinderService()->searchesMount($agentDriveMount);
    }

    public function buildGroupedMountSearch(AgentToolCallProvenance $callProvenance, AgentDriveMounts $agentDriveMounts, AgentDriveFindRequest $agentDriveFindRequest): ?AgentDriveMountSearch
    {
        $cloudDriveAgentDriveFileFinderService = $this->getCloudDriveAgentDriveFileFinderService();
        $plansByMountKey = [];
        $searchParameters = null;
        foreach ($agentDriveMounts->getElements() as $agentDriveMount) {
            $driveMountSearchPlan = $cloudDriveAgentDriveFileFinderService->buildSearchPlan($callProvenance, $agentDriveMount, $agentDriveFindRequest);
            if ($driveMountSearchPlan->earlyResult !== null || $driveMountSearchPlan->driveSpaceId === 0
                || ($driveMountSearchPlan->agentDriveMount !== null && ExternalDriveAgentStoreService::isExternalMount($driveMountSearchPlan->agentDriveMount))
                || isset($driveMountSearchPlan->searchParameters['inFolderId']) || ($driveMountSearchPlan->searchParameters['continuation'] ?? null) !== null
                || ($searchParameters !== null && $driveMountSearchPlan->searchParameters !== $searchParameters)) {
                return null;
            }
            $searchParameters = $driveMountSearchPlan->searchParameters;
            $plansByMountKey[$agentDriveMount->uniqueKey()] = $driveMountSearchPlan;
        }
        if (count($plansByMountKey) < 2 || $searchParameters === null) {
            return null;
        }
        $driveSpaceIds = array_map(static fn (DriveMountSearchPlan $driveMountSearchPlan): int => $driveMountSearchPlan->driveSpaceId, array_values($plansByMountKey));
        $driveServiceCall = static::buildCrossSpaceSearchCall($driveSpaceIds, static::withServiceDeadline($searchParameters, $agentDriveFindRequest));
        $drivePreparedRequest = $this->getDriveServiceClient()->prepareJsonRequest($driveServiceCall);
        if ($this->planCallProvenance !== $callProvenance) {
            $this->plansByMountKey = [];
            $this->planCallProvenance = $callProvenance;
        }
        $this->groupedPlansByMountKey = $plansByMountKey;
        $agentDriveMountSearch = new AgentDriveMountSearch();
        $agentDriveMountSearch->requestMethod = $drivePreparedRequest->method;
        $agentDriveMountSearch->requestUrl = $drivePreparedRequest->url;
        $agentDriveMountSearch->requestHeaders = $drivePreparedRequest->headers;
        $agentDriveMountSearch->requestBody = $drivePreparedRequest->body;
        $agentDriveMountSearch->timeoutSeconds = $drivePreparedRequest->timeoutSeconds;
        $agentDriveMountSearch->clientCertificatePath = $drivePreparedRequest->clientCertificatePath;
        $agentDriveMountSearch->clientKeyPath = $drivePreparedRequest->clientKeyPath;
        return $agentDriveMountSearch;
    }

    /**
     * The drive server's search across these spaces with the parameters of a space's C3 search (no folder, no
     * continuation: only first pages are grouped)
     *
     * @param int[] $driveSpaceIds
     * @param array<string, mixed> $searchParameters
     */
    public static function buildCrossSpaceSearchCall(array $driveSpaceIds, array $searchParameters): DriveServiceCall
    {
        unset($searchParameters['inFolderId'], $searchParameters['continuation']);
        $searchParameters['query'] = (string)($searchParameters['query'] ?? '');
        $searchParameters['limit'] = max(1, min(DriveSearchService::MAX_LIMIT, (int)($searchParameters['limit'] ?? DriveSearchService::DEFAULT_LIMIT)));
        $searchParameters['spaceIds'] = implode(',', array_map('intval', $driveSpaceIds));
        $driveServiceCall = DriveServiceCall::create('GET', '/search');
        $driveServiceCall->query = $searchParameters;
        return $driveServiceCall;
    }

    public function acceptMountSearchAnswers(AgentToolCallProvenance $callProvenance, AgentDriveMountSearches $agentDriveMountSearches): void
    {
        $singleMountSearches = new AgentDriveMountSearches();
        foreach ($agentDriveMountSearches->getElements() as $agentDriveMountSearch) {
            if (isset($this->plansByMountKey[$agentDriveMountSearch->mountKey]) || $this->groupedPlansByMountKey === []) {
                $singleMountSearches->add($agentDriveMountSearch);
                continue;
            }
            $this->acceptGroupedAnswer($callProvenance, $agentDriveMountSearch);
        }
        if ($singleMountSearches->count() > 0) {
            parent::acceptMountSearchAnswers($callProvenance, $singleMountSearches);
        }
    }

    /** The answer of the grouped search split into the spaces' pages, handed to the finder like side-by-side pages */
    protected function acceptGroupedAnswer(AgentToolCallProvenance $callProvenance, AgentDriveMountSearch $agentDriveMountSearch): void
    {
        $groupedPlans = array_values($this->groupedPlansByMountKey);
        $this->groupedPlansByMountKey = [];
        if (!$agentDriveMountSearch->isAnswered) {
            $this->keepPlansOfUnansweredGroup($callProvenance, $agentDriveMountSearch, $groupedPlans);
        }
        if (!$agentDriveMountSearch->isAnswered || $agentDriveMountSearch->responseStatusCode === null
            || $agentDriveMountSearch->responseStatusCode < 200 || $agentDriveMountSearch->responseStatusCode >= 300 || $groupedPlans === []) {
            return;
        }
        try {
            $driveServiceResponse = $this->getDriveServiceClient()->buildJsonResponseOfAttemptAnswer($agentDriveMountSearch->responseStatusCode, $agentDriveMountSearch->responseHeaders, (string)$agentDriveMountSearch->responseBody);
            $pagesBySpaceId = static::splitCrossSpaceAnswerIntoPages(
                $driveServiceResponse,
                array_map(static fn (DriveMountSearchPlan $driveMountSearchPlan): int => $driveMountSearchPlan->driveSpaceId, $groupedPlans)
            );
        } catch (Throwable) {
            return;
        }
        if ($pagesBySpaceId === null) {
            return;
        }
        $cloudDriveAgentDriveFileFinderService = $this->getCloudDriveAgentDriveFileFinderService();
        if (static::areRankedTogether($groupedPlans)) {
            $cloudDriveAgentDriveFileFinderService->acceptJointlyRankedPages($callProvenance, $pagesBySpaceId, $groupedPlans[0]->nameQuery, $groupedPlans[0]->searchParameters);
            return;
        }
        $cloudDriveAgentDriveFileFinderService->acceptReceivedPages($callProvenance, $pagesBySpaceId);
    }

    /**
     * One page per space from an answer of the search across spaces, in the server's order; each space with more hits
     * (the answer has a `nextContinuation`) goes on alone behind its hits on this page. Null when the server cut the
     * spaces it searched (`isCut`): the pages would not say which space is missing.
     *
     * @param int[] $driveSpaceIds the spaces of the group
     * @return array<int, DriveNodeListPage>|null method-local map for the finder (page by space id)
     */
    public static function splitCrossSpaceAnswerIntoPages(DriveServiceResponse $driveServiceResponse, array $driveSpaceIds): ?array
    {
        if ((bool)$driveServiceResponse->get('isCut')) {
            return null;
        }
        $items = $driveServiceResponse->hydrate('items', DriveNodeListItems::class);
        $hasMore = is_string($driveServiceResponse->get('nextContinuation')) && $driveServiceResponse->get('nextContinuation') !== '';
        $pagesBySpaceId = [];
        foreach ($driveSpaceIds as $driveSpaceId) {
            $driveNodeListPage = new DriveNodeListPage();
            $driveNodeListPage->isContentSearchAvailable = (bool)$driveServiceResponse->get('isContentSearchAvailable');
            $driveNodeListPage->isMeaningSearchAvailable = (bool)$driveServiceResponse->get('isMeaningSearchAvailable');
            $driveNodeListPage->isMeaningSkipped = DriveSearchService::isMeaningSkippedInAnswer($driveServiceResponse);
            $pagesBySpaceId[(int)$driveSpaceId] = $driveNodeListPage;
        }
        if ($items instanceof DriveNodeListItems) {
            foreach ($items->getElements() as $driveNodeListItem) {
                if (isset($pagesBySpaceId[$driveNodeListItem->driveSpaceId])) {
                    $pagesBySpaceId[$driveNodeListItem->driveSpaceId]->items->add($driveNodeListItem);
                }
            }
        }
        $isFirstPage = true;
        foreach ($pagesBySpaceId as $driveNodeListPage) {
            CloudDriveAgentDriveFileFinderService::fillNodesOfItems($driveNodeListPage);
            // the server counts the hits below its quality cut for the whole search: named once, with the first place
            $driveNodeListPage->belowCutCount = $isFirstPage ? max(0, (int)$driveServiceResponse->get('belowCutCount')) : 0;
            $isFirstPage = false;
            // the space's own search goes on behind the hits it has on this page (its offset in the space's ranking)
            $driveNodeListPage->nextContinuation = $hasMore ? (string)$driveNodeListPage->items->count() : null;
            $driveNodeListPage->nextCursor = $driveNodeListPage->nextContinuation;
        }
        return $pagesBySpaceId;
    }

    /** @var AgentToolCallProvenance|null The call of the unanswered groups below (compared by identity) */
    protected ?AgentToolCallProvenance $unansweredGroupCallProvenance = null;

    /**
     * @var array<string, DriveMountSearchPlan[]> The plans of the call's grouped searches that did not answer, by group
     *     key (implementation cache, never serialized): a quick answer after the deadline reads them
     *     ({@see \DDD\Domain\CloudDrive\Services\AI\MountSearches\TimedOut\CloudDriveAgentDriveQuickAnsweringMountSearchLoaderService})
     */
    protected array $unansweredGroupPlansByGroupKey = [];

    /** @var array<string, array<int, DriveNodeListPage>|null> The quick pages of an unanswered group by space id, by group key; null: the quick search failed (implementation cache) */
    protected array $quickPagesBySpaceIdByGroupKey = [];

    /**
     * Keeps the plans of a grouped search that did not answer for the call (it may still be answered quickly another
     * way after the deadline)
     *
     * @param DriveMountSearchPlan[] $groupedPlans
     */
    protected function keepPlansOfUnansweredGroup(AgentToolCallProvenance $callProvenance, AgentDriveMountSearch $agentDriveMountSearch, array $groupedPlans): void
    {
        if ($this->unansweredGroupCallProvenance !== $callProvenance) {
            $this->unansweredGroupCallProvenance = $callProvenance;
            $this->unansweredGroupPlansByGroupKey = [];
            $this->quickPagesBySpaceIdByGroupKey = [];
        }
        $this->unansweredGroupPlansByGroupKey[$agentDriveMountSearch->mountKey] = $groupedPlans;
    }

    public function resetStateForScopeChange(): void
    {
        parent::resetStateForScopeChange();
        $this->groupedPlansByMountKey = [];
        $this->unansweredGroupCallProvenance = null;
        $this->unansweredGroupPlansByGroupKey = [];
        $this->quickPagesBySpaceIdByGroupKey = [];
    }
}
