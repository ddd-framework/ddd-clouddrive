<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileCopyOrigin;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileVersion;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveAdminService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;
use DDD\Modules\CloudDrive\CloudDriveModule;

/**
 * The origin of a copy in the drive service's spaces. The service answers the snapshot (source, provider, version, when,
 * who: C7 `copyOrigin`, from the typed import fields of the oldest import version); the client adds what is the
 * host's: who copied by name ({@see DriveActorNamesService}) and, for a copy of a connected drive, the connection's
 * details while the caller still reaches it ({@see ExternalDriveAdminService::completeCopyOrigin()}). Only the
 * internal audience sees an origin (partners never see connected drives).
 */
class DriveCopyOriginsService extends Service
{
    /**
     * The origin of a file for the caller, or null (no typed import, a folder, or not the internal audience)
     */
    public function findCopyOriginOfNode(DriveNode $driveNode, ?int $accountId): ?DriveFileCopyOrigin
    {
        if (!$driveNode->isFile() || !$this->isOriginShown()) {
            return null;
        }
        $driveFileCopyOrigin = $this->getDriveNodesService()->findNodeDetails((int)$driveNode->id)?->copyOrigin;
        if ($driveFileCopyOrigin === null) {
            return null;
        }
        $this->completeCopyOrigin($driveFileCopyOrigin, $accountId);
        return $driveFileCopyOrigin;
    }

    /**
     * Adds the connection's details to a snapshot origin of a connected drive's copy (the import version read by D5
     * for its connection id), when the caller still reaches the connection
     */
    public function completeCopyOrigin(DriveFileCopyOrigin $driveFileCopyOrigin, ?int $accountId): void
    {
        if ($accountId === null || $driveFileCopyOrigin->sourceName !== DriveFileVersion::IMPORT_SOURCE_NAME_EXTERNAL
            || $driveFileCopyOrigin->driveFileVersionId <= 0 || !class_exists(CloudDriveModule::AGENT_CONNECTIONS_CLASS)
        ) {
            return;
        }
        /** @var DriveVersionsService $driveVersionsService */
        $driveVersionsService = DDDService::instance()->getService(DriveVersionsService::class);
        $driveFileVersion = $driveVersionsService->find($driveFileCopyOrigin->driveFileVersionId);
        if (!$driveFileVersion instanceof DriveFileVersion) {
            return;
        }
        /** @var ExternalDriveAdminService $externalDriveAdminService */
        $externalDriveAdminService = DDDService::instance()->getService(ExternalDriveAdminService::class);
        $externalDriveAdminService->completeCopyOrigin($driveFileCopyOrigin, $driveFileVersion, $accountId);
    }

    /** The part of the origin every viewer of the internal audience sees, built from an import version */
    public function buildSnapshotOrigin(DriveFileVersion $driveFileVersion): DriveFileCopyOrigin
    {
        $driveFileCopyOrigin = new DriveFileCopyOrigin();
        $driveFileCopyOrigin->driveNodeId = (int)$driveFileVersion->driveNodeId;
        $driveFileCopyOrigin->sourceName = (string)$driveFileVersion->importSourceName;
        $driveFileCopyOrigin->provider = $driveFileVersion->importProvider;
        $driveFileCopyOrigin->driveFileVersionId = (int)$driveFileVersion->id;
        $driveFileCopyOrigin->versionNumber = $driveFileVersion->versionNumber;
        $driveFileCopyOrigin->copiedAt = $driveFileVersion->getCreatedTime();
        $driveFileCopyOrigin->copiedByPrincipalKey = $driveFileVersion->authorPrincipalKey ?? null;
        $this->getDriveNodesService()->getDriveActorNamesService()->fillNames([$driveFileCopyOrigin]);
        return $driveFileCopyOrigin;
    }

    /** Only the internal audience sees where a copy came from (a partner never sees connected drives) */
    protected function isOriginShown(): bool
    {
        return $this->getDriveNodesService()->findCallAudience() === DriveSpace::AUDIENCE_INTERNAL;
    }

    public function getDriveNodesService(): DriveNodesService
    {
        /** @var DriveNodesService $driveNodesService */
        $driveNodesService = DDDService::instance()->getService(DriveNodesService::class);
        return $driveNodesService;
    }
}
