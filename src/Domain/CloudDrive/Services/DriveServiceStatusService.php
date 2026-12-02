<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services;

use DDD\Domain\CloudDrive\Entities\Settings\DriveServiceStatus;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceUnavailableException;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceClient;
use DDD\Infrastructure\Exceptions\Exception;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;

/**
 * The drive service's health for the host's health page and installation checks (L1 `GET /system/status`, SYSTEM):
 * scanner, signature age, ingest backlog, rendition routing, transfers left PREPARED. Replaces the 0.9 reads of the
 * local drive settings (`DriveOfficeRenditionsService::findRenditionRoutingProblem()`, the drive tables check).
 */
class DriveServiceStatusService extends Service
{
    public const string SYSTEM_JOB = 'service-status';

    /**
     * The status; an unreachable or unconfigured service answers `isReachable` false with the reason (never throws for it)
     *
     * @throws Exception on any other refusal of the service (a credential without the right, a bad answer)
     */
    public function findStatus(): DriveServiceStatus
    {
        try {
            $driveServiceResponse = $this->getDriveCallContextsService()->runAsSystem(
                self::SYSTEM_JOB,
                $this->getDriveServiceClient()->requestJson(...), 'GET', '/system/status'
            );
        } catch (DriveServiceUnavailableException $driveServiceUnavailableException) {
            $driveServiceStatus = new DriveServiceStatus();
            $driveServiceStatus->isReachable = false;
            $driveServiceStatus->problem = $driveServiceUnavailableException->getMessage();
            return $driveServiceStatus;
        }
        $driveServiceStatus = $driveServiceResponse->hydrateBody(DriveServiceStatus::class);
        $driveServiceStatus->isReachable = true;
        return $driveServiceStatus;
    }

    public function getDriveServiceClient(): DriveServiceClient
    {
        /** @var DriveServiceClient $driveServiceClient */
        $driveServiceClient = DDDService::instance()->getService(DriveServiceClient::class);
        return $driveServiceClient;
    }

    public function getDriveCallContextsService(): DriveCallContextsService
    {
        /** @var DriveCallContextsService $driveCallContextsService */
        $driveCallContextsService = DDDService::instance()->getService(DriveCallContextsService::class);
        return $driveCallContextsService;
    }
}
