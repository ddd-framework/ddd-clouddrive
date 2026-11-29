<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\Fakes;

use DDD\Domain\CloudDrive\Entities\Versions\DriveFileVersion;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileVersions;
use DDD\Domain\CloudDrive\Services\DriveCopyOriginsService;

/** The copy origins of the tests: the versions come from a list instead of the database (no filter: the service picks) */
class ListedVersionsDriveCopyOriginsService extends DriveCopyOriginsService
{
    /** @var DriveFileVersion[] Every version the query would see, in any order */
    public array $driveFileVersions = [];

    protected function findImportVersionsOfNodes(array $driveNodeIds): DriveFileVersions
    {
        $driveFileVersions = new DriveFileVersions();
        foreach ($this->driveFileVersions as $driveFileVersion) {
            if (in_array((int)$driveFileVersion->driveNodeId, $driveNodeIds, true)) {
                $driveFileVersions->add($driveFileVersion);
            }
        }
        return $driveFileVersions;
    }
}
