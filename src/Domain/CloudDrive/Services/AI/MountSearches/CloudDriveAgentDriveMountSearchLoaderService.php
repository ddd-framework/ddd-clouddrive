<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\AI\MountSearches;

use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Drives\AgentDriveFindRequest;
use DDD\Domain\AI\Entities\Drives\AgentDriveFindResult;
use DDD\Domain\AI\Entities\Drives\AgentDriveMount;
use DDD\Domain\AI\Entities\Drives\AgentDriveMountSearch;
use DDD\Domain\AI\Entities\Drives\AgentDriveMountSearches;
use DDD\Domain\AI\Services\Drives\AgentDriveMountSearchLoader;
use DDD\Domain\Base\Repo\DB\Doctrine\Scopes\ScopeBoundServiceStateInterface;
use DDD\Domain\CloudDrive\Entities\AI\Search\DriveMountSearchPlan;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListPage;
use DDD\Domain\CloudDrive\Entities\Remote\DriveServiceCalls;
use DDD\Domain\CloudDrive\Services\AI\AgentDriveServiceCallsService;
use DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveFileFinderService;
use DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveStoreService;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveAgentStoreService;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceClient;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;

/**
 * The search of a mount of ours as ONE request for ddd-agents' `findFiles` over several places
 * ({@see AgentDriveMountSearchLoader}): the C3 call of the mount's plan
 * ({@see CloudDriveAgentDriveFileFinderService::buildSearchPlan()}), prepared by the drive client with its credential
 * and a fresh call context ({@see DriveServiceClient::prepareJsonRequest()}), goes out through Argus beside the other
 * places. A connected (external) mount is searched over the provider's API in this process: no request here. The
 * answers come back as pages of the finder: the pages of a search of every mount by words are ranked together once
 * (as the finder's own prefetch does), every other page is reranked per mount; a failed answer is searched again the
 * client's way (retries, its exception).
 */
class CloudDriveAgentDriveMountSearchLoaderService extends Service implements AgentDriveMountSearchLoader, ScopeBoundServiceStateInterface, ResetInterface
{
    /** @var AgentToolCallProvenance|null The call whose plans are remembered (compared by identity) */
    protected ?AgentToolCallProvenance $planCallProvenance = null;

    /** @var array<string, DriveMountSearchPlan> The plans of the call's prepared searches, by mount key (implementation cache, never serialized) */
    protected array $plansByMountKey = [];

    /** @var string The port of ddd-agents 2.25.2+ for one request over several mounts ({@see Grouped\CloudDriveAgentDriveGroupedMountSearchLoaderService}) */
    public const string AGENT_DRIVE_GROUPED_MOUNT_SEARCH_LOADER_CLASS = 'DDD\\Domain\\AI\\Services\\Drives\\AgentDriveGroupedMountSearchLoader';

    /** @var string The port of ddd-agents 2.26.1+ for a quick answer after the deadline ({@see TimedOut\CloudDriveAgentDriveQuickAnsweringMountSearchLoaderService}) */
    public const string AGENT_DRIVE_TIMED_OUT_MOUNT_SEARCH_COMPLETER_CLASS = 'DDD\\Domain\\AI\\Services\\Drives\\AgentDriveTimedOutMountSearchCompleter';

    public function getStoreName(): string
    {
        return $this->getServedStoreName();
    }

    /**
     * The drive store, or '' for this class itself beside a ddd-agents with the grouped port: then its subclass
     * {@see Grouped\CloudDriveAgentDriveGroupedMountSearchLoaderService} serves the store (one loader per store)
     */
    protected function getServedStoreName(): string
    {
        if (static::class === self::class && interface_exists(static::AGENT_DRIVE_GROUPED_MOUNT_SEARCH_LOADER_CLASS)) {
            return '';
        }
        // the grouped loader itself beside a ddd-agents with the port of a quick answer after the deadline: its subclass
        // TimedOut\CloudDriveAgentDriveQuickAnsweringMountSearchLoaderService serves the store
        if (static::class === Grouped\CloudDriveAgentDriveGroupedMountSearchLoaderService::class && interface_exists(static::AGENT_DRIVE_TIMED_OUT_MOUNT_SEARCH_COMPLETER_CLASS)) {
            return '';
        }
        return CloudDriveAgentDriveStoreService::STORE_NAME;
    }

    public function buildMountSearch(AgentToolCallProvenance $callProvenance, AgentDriveMount $agentDriveMount, AgentDriveFindRequest $agentDriveFindRequest): ?AgentDriveMountSearch
    {
        if (ExternalDriveAgentStoreService::isExternalMount($agentDriveMount)) {
            return null;
        }
        $cloudDriveAgentDriveFileFinderService = $this->getCloudDriveAgentDriveFileFinderService();
        if (!$cloudDriveAgentDriveFileFinderService->searchesMount($agentDriveMount)) {
            return null;
        }
        $driveMountSearchPlan = $cloudDriveAgentDriveFileFinderService->buildSearchPlan($callProvenance, $agentDriveMount, $agentDriveFindRequest);
        if ($driveMountSearchPlan->earlyResult !== null || $driveMountSearchPlan->driveSpaceId === 0
            || ($driveMountSearchPlan->agentDriveMount !== null && ExternalDriveAgentStoreService::isExternalMount($driveMountSearchPlan->agentDriveMount))) {
            return null;
        }
        $driveServiceCall = AgentDriveServiceCallsService::buildSearchSpaceCall($driveMountSearchPlan->driveSpaceId, static::withServiceDeadline($driveMountSearchPlan->searchParameters, $agentDriveFindRequest));
        $drivePreparedRequest = $this->getDriveServiceClient()->prepareJsonRequest($driveServiceCall);
        if ($this->planCallProvenance !== $callProvenance) {
            $this->plansByMountKey = [];
            $this->planCallProvenance = $callProvenance;
        }
        $this->plansByMountKey[$agentDriveMount->uniqueKey()] = $driveMountSearchPlan;
        $agentDriveMountSearch = new AgentDriveMountSearch();
        $agentDriveMountSearch->mountKey = $agentDriveMount->uniqueKey();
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
     * The search parameters of a content search with the call's remaining time as `deadlineMilliseconds` (drive server
     * 3.16.1: it answers within it, the passages that came in time; an older server ignores it); unchanged without words
     * in the content or without a deadline. Added to the request only, never to the plan (plans are compared)
     *
     * @param array<string, mixed> $searchParameters
     * @return array<string, mixed>
     */
    public static function withServiceDeadline(array $searchParameters, AgentDriveFindRequest $agentDriveFindRequest): array
    {
        $serviceDeadlineMilliseconds = CloudDriveAgentDriveFileFinderService::findServiceDeadlineMilliseconds($agentDriveFindRequest);
        if (($searchParameters['inContent'] ?? null) === true && $serviceDeadlineMilliseconds !== null) {
            $searchParameters['deadlineMilliseconds'] = $serviceDeadlineMilliseconds;
        }
        return $searchParameters;
    }

    public function acceptMountSearchAnswers(AgentToolCallProvenance $callProvenance, AgentDriveMountSearches $agentDriveMountSearches): void
    {
        if ($this->planCallProvenance !== $callProvenance) {
            return;
        }
        $pagesBySpaceId = [];
        $plansOfPages = [];
        $refusedPlans = [];
        foreach ($agentDriveMountSearches->getElements() as $agentDriveMountSearch) {
            $driveMountSearchPlan = $this->plansByMountKey[$agentDriveMountSearch->mountKey] ?? null;
            $driveNodeListPage = $driveMountSearchPlan !== null ? $this->readSearchPageOfAnswer($agentDriveMountSearch) : null;
            if ($driveNodeListPage === null) {
                if ($driveMountSearchPlan !== null && static::isRefusedBeforeWork($agentDriveMountSearch)) {
                    $refusedPlans[] = $driveMountSearchPlan;
                }
                // no usable answer: the mount's findFiles searches the client's way
                continue;
            }
            $pagesBySpaceId[$driveMountSearchPlan->driveSpaceId] = $driveNodeListPage;
            $plansOfPages[] = $driveMountSearchPlan;
        }
        if ($refusedPlans !== []) {
            // refused before any work (no free slot of the service, 429; a gateway 502 / 503 / 504): searched again side by
            // side in a few windows, not one after another by each mount's findFiles
            foreach ($this->searchPlansSideBySide($refusedPlans) as $driveSpaceId => $driveNodeListPage) {
                $pagesBySpaceId[$driveSpaceId] = $driveNodeListPage;
                foreach ($refusedPlans as $refusedPlan) {
                    if ($refusedPlan->driveSpaceId === $driveSpaceId) {
                        $plansOfPages[] = $refusedPlan;
                    }
                }
            }
        }
        if ($pagesBySpaceId === []) {
            return;
        }
        $cloudDriveAgentDriveFileFinderService = $this->getCloudDriveAgentDriveFileFinderService();
        if (!static::isReadByPersonOnlyOfPlans($plansOfPages) && static::areRankedTogether($plansOfPages)) {
            $cloudDriveAgentDriveFileFinderService->acceptJointlyRankedPages($callProvenance, $pagesBySpaceId, $plansOfPages[0]->nameQuery, $plansOfPages[0]->searchParameters);
            return;
        }
        // a page only a person reads keeps the service's order (no rerank, also no joint one)
        $cloudDriveAgentDriveFileFinderService->acceptReceivedPages($callProvenance, $pagesBySpaceId);
    }

    /**
     * Whether an answer is a refusal before the service did any work, worth one more try at once: a 429 (no free slot,
     * over a limit) or a 502 / 503 / 504 of the gateway ({@see DriveServiceClient::WAIT_BUDGET_STATUS_CODES})
     */
    public static function isRefusedBeforeWork(AgentDriveMountSearch $agentDriveMountSearch): bool
    {
        return $agentDriveMountSearch->isAnswered && $agentDriveMountSearch->responseStatusCode !== null
            && in_array($agentDriveMountSearch->responseStatusCode, DriveServiceClient::WAIT_BUDGET_STATUS_CODES, true);
    }

    /** Whether a page of these plans is read by a person only (then no model rerank of any of them) */
    protected static function isReadByPersonOnlyOfPlans(array $driveMountSearchPlans): bool
    {
        foreach ($driveMountSearchPlans as $driveMountSearchPlan) {
            if ($driveMountSearchPlan instanceof DriveMountSearchPlan && $driveMountSearchPlan->isReadByPersonOnly) {
                return true;
            }
        }
        return false;
    }

    /**
     * The C3 searches of these plans side by side through the client (its windows of
     * {@see AgentDriveServiceCallsService::MAX_SIDE_BY_SIDE_SEARCHES}, its waits and retries), by space id; a space whose
     * search failed again is left out (its mount's findFiles searches it and names the failure). The first page carries
     * the stage `retry` (the window's milliseconds).
     *
     * @param DriveMountSearchPlan[] $driveMountSearchPlans
     * @return array<int, DriveNodeListPage> method-local map for the caller
     */
    protected function searchPlansSideBySide(array $driveMountSearchPlans): array
    {
        $startedAt = hrtime(true);
        $driveServiceCalls = new DriveServiceCalls();
        $spaceIdByCallObjectId = [];
        foreach ($driveMountSearchPlans as $driveMountSearchPlan) {
            $driveServiceCall = AgentDriveServiceCallsService::buildSearchSpaceCall($driveMountSearchPlan->driveSpaceId, $driveMountSearchPlan->searchParameters);
            $spaceIdByCallObjectId[spl_object_id($driveServiceCall)] = $driveMountSearchPlan->driveSpaceId;
            $driveServiceCalls->add($driveServiceCall);
        }
        try {
            $this->getAgentDriveServiceCallsService()->requestSearchCallsSideBySide($driveServiceCalls);
        } catch (Throwable) {
            return [];
        }
        $pagesBySpaceId = [];
        foreach ($driveServiceCalls->getElements() as $driveServiceCall) {
            if ($driveServiceCall->response === null || $driveServiceCall->response->statusCode < 200 || $driveServiceCall->response->statusCode >= 300) {
                continue;
            }
            try {
                $driveNodeListPage = AgentDriveServiceCallsService::readSearchPage($driveServiceCall->response);
            } catch (Throwable) {
                continue;
            }
            CloudDriveAgentDriveFileFinderService::fillNodesOfItems($driveNodeListPage);
            $pagesBySpaceId[$spaceIdByCallObjectId[spl_object_id($driveServiceCall)]] = $driveNodeListPage;
        }
        $firstPage = reset($pagesBySpaceId);
        if ($firstPage instanceof DriveNodeListPage) {
            $firstPage->addSearchTiming('retry', (int)round((hrtime(true) - $startedAt) / 1_000_000));
        }
        return $pagesBySpaceId;
    }

    public function completeMountSearch(AgentToolCallProvenance $callProvenance, AgentDriveMount $agentDriveMount, AgentDriveFindRequest $agentDriveFindRequest, AgentDriveMountSearch $agentDriveMountSearch): AgentDriveFindResult
    {
        // the page accepted above is taken by the finder; without one it searches the client's way
        return $this->getCloudDriveAgentDriveFileFinderService()->findFiles($callProvenance, $agentDriveMount, $agentDriveFindRequest);
    }

    /**
     * Whether the pages are ranked together: at least two spaces, the first page of a search by words over every mount
     * with the same parameters (the condition of the finder's own prefetch)
     *
     * @param DriveMountSearchPlan[] $driveMountSearchPlans
     */
    public static function areRankedTogether(array $driveMountSearchPlans): bool
    {
        if (count($driveMountSearchPlans) < 2) {
            return false;
        }
        $prefetchKey = null;
        foreach ($driveMountSearchPlans as $driveMountSearchPlan) {
            $searchParameters = $driveMountSearchPlan->searchParameters;
            if (($searchParameters['inContent'] ?? null) !== true || ($searchParameters['continuation'] ?? null) !== null || isset($searchParameters['inFolderId'])) {
                return false;
            }
            $planPrefetchKey = CloudDriveAgentDriveFileFinderService::buildPrefetchKey($searchParameters);
            if ($prefetchKey !== null && $planPrefetchKey !== $prefetchKey) {
                return false;
            }
            $prefetchKey = $planPrefetchKey;
        }
        return true;
    }

    /** The C3 page of an answer with a 2xx status; null for none, another status or an answer that cannot be read */
    protected function readSearchPageOfAnswer(AgentDriveMountSearch $agentDriveMountSearch): ?DriveNodeListPage
    {
        if (!$agentDriveMountSearch->isAnswered || $agentDriveMountSearch->responseStatusCode === null
            || $agentDriveMountSearch->responseStatusCode < 200 || $agentDriveMountSearch->responseStatusCode >= 300) {
            return null;
        }
        try {
            $driveServiceResponse = $this->getDriveServiceClient()->buildJsonResponseOfAttemptAnswer($agentDriveMountSearch->responseStatusCode, $agentDriveMountSearch->responseHeaders, (string)$agentDriveMountSearch->responseBody);
            $driveNodeListPage = AgentDriveServiceCallsService::readSearchPage($driveServiceResponse);
        } catch (Throwable) {
            return null;
        }
        CloudDriveAgentDriveFileFinderService::fillNodesOfItems($driveNodeListPage);
        return $driveNodeListPage;
    }

    protected function getCloudDriveAgentDriveFileFinderService(): CloudDriveAgentDriveFileFinderService
    {
        /** @var CloudDriveAgentDriveFileFinderService $cloudDriveAgentDriveFileFinderService */
        $cloudDriveAgentDriveFileFinderService = DDDService::instance()->getService(CloudDriveAgentDriveFileFinderService::class);
        return $cloudDriveAgentDriveFileFinderService;
    }

    protected function getAgentDriveServiceCallsService(): AgentDriveServiceCallsService
    {
        /** @var AgentDriveServiceCallsService $agentDriveServiceCallsService */
        $agentDriveServiceCallsService = DDDService::instance()->getService(AgentDriveServiceCallsService::class);
        return $agentDriveServiceCallsService;
    }

    protected function getDriveServiceClient(): DriveServiceClient
    {
        /** @var AgentDriveServiceCallsService $agentDriveServiceCallsService */
        $agentDriveServiceCallsService = DDDService::instance()->getService(AgentDriveServiceCallsService::class);
        return $agentDriveServiceCallsService->getDriveServiceClient();
    }

    /** The plans belong to one call of the previous scope: forgotten on a scope switch */
    public function resetStateForScopeChange(): void
    {
        $this->planCallProvenance = null;
        $this->plansByMountKey = [];
    }

    /** The plans belong to one call: forgotten before a new worker job and a new request of a long-running runtime */
    public function reset(): void
    {
        $this->resetStateForScopeChange();
    }
}
