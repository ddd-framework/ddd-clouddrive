<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents\Support;

use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Drives\AgentDriveMount;
use DDD\Domain\AI\Entities\Drives\AgentDrivePath;
use DDD\Domain\CloudDrive\Entities\Imports\DriveImportResult;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveStoreService;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveAgentStoreService;
use DDD\Domain\CloudDrive\Services\AI\FileSink\CloudDriveAgentFileSinkService;

/** The agent's drive store with the write slots and the connected-drive store of the tests */
class WriteSlotAgentDriveStoreService extends CloudDriveAgentDriveStoreService
{
    public function __construct(public SlotLimitedAgentFileSinkService $slotLimitedAgentFileSinkService, public SlotRecordingExternalDriveAgentStoreService $slotRecordingExternalDriveAgentStoreService)
    {
    }

    public function copyExternalItem(AgentToolCallProvenance $callProvenance, AgentDrivePath $sourcePath, DriveSpace $targetSpace, AgentDriveMount $targetMount): DriveImportResult
    {
        return $this->copyExternalItemIntoDriveInWriteSlot($callProvenance, $sourcePath, $targetSpace, 'Plans', $targetMount);
    }

    protected function getCloudDriveAgentFileSinkService(): CloudDriveAgentFileSinkService
    {
        return $this->slotLimitedAgentFileSinkService;
    }

    protected function getExternalDriveAgentStoreService(): ExternalDriveAgentStoreService
    {
        return $this->slotRecordingExternalDriveAgentStoreService;
    }
}
