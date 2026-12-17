<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents\Support;

use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Drives\AgentDrivePath;
use DDD\Domain\CloudDrive\Entities\Imports\DriveImportResult;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveAgentStoreService;
use DDD\Infrastructure\Cache\Cache as LockCache;
use DDD\Infrastructure\Exceptions\BadRequestException;

/** The connected-drive store of the tests: a copy into the drive records how many write slots were held while it ran */
class SlotRecordingExternalDriveAgentStoreService extends ExternalDriveAgentStoreService
{
    /** @var int[] The write slots held while each copy ran */
    public array $heldSlotCounts = [];

    public bool $refusesTheCopy = false;

    public function __construct(public LockCache $inMemoryLockCache)
    {
    }

    public function copyItemIntoDrive(AgentToolCallProvenance $callProvenance, AgentDrivePath $sourcePath, DriveSpace $targetSpace, string $targetFolderPath, bool $hasOwnerConsent): DriveImportResult
    {
        $this->heldSlotCounts[] = count($this->inMemoryLockCache->lockTokensByKey);
        if ($this->refusesTheCopy) {
            throw new BadRequestException('a folder is copied by its files');
        }
        return new DriveImportResult();
    }
}
