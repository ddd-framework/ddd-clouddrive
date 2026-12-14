<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\AI\External\GroupedFinders;

use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Drives\AgentDriveFindRequest;
use DDD\Domain\AI\Entities\Drives\AgentDriveFindResult;
use DDD\Domain\AI\Entities\Drives\AgentDriveFindResults;
use DDD\Domain\AI\Entities\Drives\AgentDriveMount;
use DDD\Domain\AI\Entities\Drives\AgentDriveMounts;
use DDD\Domain\AI\Services\Drives\AgentDriveGroupedFileFinder;
use DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveStoreService;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveAgentStoreService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;

/**
 * The `findFiles` finder of the EXTERNAL mounts (connected drives) beside ddd-agents 2.26+ (`AgentDriveGroupedFileFinder`):
 * the first pages of the folder roots of one connection are ONE provider search
 * ({@see ExternalDriveAgentStoreService::findFilesOfMountsInOneSearch()}, grouped by
 * {@see ExternalDriveAgentStoreService::findFindGroupKeyOfMount()}); a shared drive as root, a continued page and a
 * folder named with `in` are searched per mount ({@see ExternalDriveAgentStoreService::findFiles()}). While this finder is
 * registered, {@see \DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveFileFinderService} leaves the external mounts to it.
 */
class ExternalDriveAgentDriveGroupedFileFinderService extends Service implements AgentDriveGroupedFileFinder
{
    public function getStoreName(): string
    {
        return CloudDriveAgentDriveStoreService::STORE_NAME;
    }

    public function searchesMount(AgentDriveMount $agentDriveMount): bool
    {
        return ExternalDriveAgentStoreService::isExternalMount($agentDriveMount);
    }

    public function findFiles(AgentToolCallProvenance $callProvenance, AgentDriveMount $agentDriveMount, AgentDriveFindRequest $agentDriveFindRequest): AgentDriveFindResult
    {
        return $this->getExternalDriveAgentStoreService()->findFiles($callProvenance, $agentDriveMount, $agentDriveFindRequest);
    }

    public function findGroupKeyOfMount(AgentToolCallProvenance $callProvenance, AgentDriveMount $agentDriveMount, AgentDriveFindRequest $agentDriveFindRequest): ?string
    {
        return $this->getExternalDriveAgentStoreService()->findFindGroupKeyOfMount($callProvenance, $agentDriveMount, $agentDriveFindRequest);
    }

    public function findFilesInMounts(AgentToolCallProvenance $callProvenance, AgentDriveMounts $agentDriveMounts, AgentDriveFindRequest $agentDriveFindRequest): AgentDriveFindResults
    {
        return $this->getExternalDriveAgentStoreService()->findFilesOfMountsInOneSearch($callProvenance, $agentDriveMounts, $agentDriveFindRequest);
    }

    protected function getExternalDriveAgentStoreService(): ExternalDriveAgentStoreService
    {
        /** @var ExternalDriveAgentStoreService $externalDriveAgentStoreService */
        $externalDriveAgentStoreService = DDDService::instance()->getService(ExternalDriveAgentStoreService::class);
        return $externalDriveAgentStoreService;
    }
}
