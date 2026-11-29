<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\Fakes;

use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Repo\DB\Spaces\DBDriveSpace;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveSpacesService;
use DDD\Domain\CloudDrive\Services\DriveSpacesService;
use DDD\Infrastructure\Exceptions\ForbiddenException;
use DDD\Infrastructure\Exceptions\NotFoundException;
use ReflectionClass;

/**
 * The drive's spaces in memory. As the real rights do, the drive's own rights never grant an EXTERNAL space
 * ({@see requireSpaceWithRight()} answers not found for one); the spaces of our own are writable when the test says so.
 */
class ExternalTestDriveSpacesService extends DriveSpacesService
{
    /** @var DriveSpace[] by id */
    public array $spacesById = [];

    /** @var int[] our own spaces the caller may write */
    public array $writableSpaceIds = [];

    public function __construct()
    {
    }

    public function addSpace(int $driveSpaceId, string $title, string $spaceKind = DriveSpace::EXTERNAL_SPACE_KIND): DriveSpace
    {
        /** @var DriveSpace $driveSpace */
        $driveSpace = (new ReflectionClass(DriveSpace::class))->newInstanceWithoutConstructor();
        $driveSpace->id = $driveSpaceId;
        $driveSpace->title = $title;
        $driveSpace->audience = DriveSpace::AUDIENCE_INTERNAL;
        $driveSpace->spaceKind = $spaceKind;
        $driveSpace->quotaBytes = ExternalDriveSpacesService::EXTERNAL_QUOTA_BYTES;
        $driveSpace->maxFileSizeBytes = ExternalDriveSpacesService::EXTERNAL_MAXIMUM_FILE_BYTES;
        return $this->spacesById[$driveSpaceId] = $driveSpace;
    }

    public function find(int|string|null $entityId, bool $useEntityRegistrCache = true): ?DriveSpace
    {
        return $this->spacesById[(int)$entityId] ?? null;
    }

    public function findSpaceWithRight(int $driveSpaceId, string $right): ?DriveSpace
    {
        $driveSpace = $this->spacesById[$driveSpaceId] ?? null;
        if ($driveSpace === null || $driveSpace->isExternal() || ($right !== DBDriveSpace::RIGHT_READ && !in_array($driveSpaceId, $this->writableSpaceIds, true))) {
            return null;
        }
        return $driveSpace;
    }

    public function requireSpaceWithRight(int $driveSpaceId, string $right = DBDriveSpace::RIGHT_READ): DriveSpace
    {
        $driveSpace = $this->spacesById[$driveSpaceId] ?? null;
        if ($driveSpace === null || $driveSpace->isExternal()) {
            throw new NotFoundException(sprintf('Drive space %d not found.', $driveSpaceId));
        }
        if ($this->findSpaceWithRight($driveSpaceId, $right) === null) {
            throw new ForbiddenException(sprintf('No %s right on drive space %d.', strtolower($right), $driveSpaceId));
        }
        return $driveSpace;
    }
}
