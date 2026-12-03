<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Spaces\Anchors;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;

/**
 * What the clean-up of orphan spaces does with one space and why
 * ({@see \DDD\Domain\CloudDrive\Services\Anchors\DriveOrphanSpacesService::decideAboutSpace()}): the space's facts, the
 * action (`ERASED`, `WOULD_ERASE`, `KEEP_HAS_CONTENT`, `KEEP_RECENT`, `ERROR`) and its reason.
 */
class DriveOrphanSpaceDecision extends ValueObject
{
    public int $driveSpaceId = 0;

    public string $spaceKind = '';

    public string $spaceKey = '';

    public string $title = '';

    public int $fileCount = 0;

    public int $usedBytes = 0;

    /** @var string `DriveOrphanSpacesService::ACTION_*` */
    public string $action = '';

    /** @var string The anchor's gone reason, an eval scratch space's age rule; after a refused erase with the service's message */
    public string $reason = '';

    public static function ofSpace(DriveSpace $driveSpace, string $action, string $reason): static
    {
        $driveOrphanSpaceDecision = new static();
        $driveOrphanSpaceDecision->driveSpaceId = (int)$driveSpace->id;
        $driveOrphanSpaceDecision->spaceKind = (string)($driveSpace->spaceKind ?? '');
        $driveOrphanSpaceDecision->spaceKey = (string)($driveSpace->spaceKey ?? '');
        $driveOrphanSpaceDecision->title = (string)($driveSpace->title ?? '');
        $driveOrphanSpaceDecision->fileCount = (int)($driveSpace->fileCount ?? 0);
        $driveOrphanSpaceDecision->usedBytes = (int)($driveSpace->usedBytes ?? 0);
        $driveOrphanSpaceDecision->action = $action;
        $driveOrphanSpaceDecision->reason = $reason;
        return $driveOrphanSpaceDecision;
    }

    public static function compareBySpaceId(DriveOrphanSpaceDecision $driveOrphanSpaceDecision, DriveOrphanSpaceDecision $otherDriveOrphanSpaceDecision): int
    {
        return $driveOrphanSpaceDecision->driveSpaceId <=> $otherDriveOrphanSpaceDecision->driveSpaceId;
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic((string)$this->driveSpaceId);
    }
}
