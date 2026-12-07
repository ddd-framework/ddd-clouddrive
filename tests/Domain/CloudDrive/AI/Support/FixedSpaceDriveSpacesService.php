<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support;

use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\Contexts\DriveScopeGrant;
use DDD\Domain\CloudDrive\Services\DriveSpacesService;

/** The drive spaces of the tests: one space every right is granted on, settings saved without a drive service */
class FixedSpaceDriveSpacesService extends DriveSpacesService
{
    public int $savedSettingsChanges = 0;

    public function __construct(public DriveSpace $driveSpace)
    {
    }

    public function requireSpaceWithRight(int $driveSpaceId, string $right = DriveScopeGrant::RIGHT_READ): DriveSpace
    {
        return $this->driveSpace;
    }

    public function updateSpaceSettings(DriveSpace $driveSpace, ?bool $isAudienceWriteLocked, ?int $quotaBytes, ?int $maxFileSizeBytes): DriveSpace
    {
        $this->savedSettingsChanges++;
        return $driveSpace;
    }
}
