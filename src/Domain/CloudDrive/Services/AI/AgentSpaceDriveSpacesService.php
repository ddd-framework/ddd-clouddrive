<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\AI;

use DDD\Domain\CloudDrive\Entities\Contexts\DriveCallContext;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceNotFoundException;
use DDD\Domain\CloudDrive\Services\DriveCallContextsService;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceClient;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceResponse;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;

/**
 * Which agent space an own drive belongs to, read from the space key (contract E10: the key `agentSpace:<id>` of the
 * space replaces the former link table `AgentSpaceDriveSpaces`). The lookups by id run as SYSTEM
 * (`system:agent-drive`): which space belongs to an agent space is the resolver's decision, not the caller's right.
 */
class AgentSpaceDriveSpacesService extends Service
{
    /** The drive space id of the agent space's own drive (K2); null when it has none yet */
    public function findDriveSpaceIdOfAgentSpaceId(int $agentSpaceId): ?int
    {
        $driveSpace = $this->getAgentDriveServiceCallsService()->findSpaceByKey(DriveSpaceMountResolverService::buildOwnDriveSpaceKey($agentSpaceId));
        return $driveSpace !== null ? (int)$driveSpace->id : null;
    }

    /** The agent space whose own drive the space is; null for any other space (read from its key) */
    public function findAgentSpaceIdOfDriveSpace(DriveSpace $driveSpace): ?int
    {
        return DriveSpaceMountResolverService::parseAgentSpaceIdOfSpaceKey($driveSpace->spaceKey ?? null);
    }

    /** The agent space whose own drive the space of the id is (B2 as SYSTEM); null for any other or an unknown space */
    public function findAgentSpaceIdOfDriveSpaceId(int $driveSpaceId): ?int
    {
        if ($driveSpaceId <= 0) {
            return null;
        }
        try {
            $driveServiceResponse = $this->getDriveCallContextsService()->runWithContext(
                DriveCallContext::forSystem(AgentDriveServiceCallsService::SYSTEM_JOB_AGENT_DRIVE),
                $this->getDriveServiceClient()->requestJson(...), 'GET', '/spaces/' . $driveSpaceId
            );
        } catch (DriveServiceNotFoundException) {
            return null;
        }
        $driveSpace = $driveServiceResponse->hydrate('driveSpace', DriveSpace::class);
        return $driveSpace instanceof DriveSpace ? $this->findAgentSpaceIdOfDriveSpace($driveSpace) : null;
    }

    protected function getAgentDriveServiceCallsService(): AgentDriveServiceCallsService
    {
        /** @var AgentDriveServiceCallsService $agentDriveServiceCallsService */
        $agentDriveServiceCallsService = DDDService::instance()->getService(AgentDriveServiceCallsService::class);
        return $agentDriveServiceCallsService;
    }

    protected function getDriveCallContextsService(): DriveCallContextsService
    {
        /** @var DriveCallContextsService $driveCallContextsService */
        $driveCallContextsService = DDDService::instance()->getService(DriveCallContextsService::class);
        return $driveCallContextsService;
    }

    protected function getDriveServiceClient(): DriveServiceClient
    {
        /** @var DriveServiceClient $driveServiceClient */
        $driveServiceClient = DDDService::instance()->getService(DriveServiceClient::class);
        return $driveServiceClient;
    }
}
