<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents;

use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Drives\AgentDriveMount;
use DDD\Domain\AI\Entities\Drives\AgentDrivePath;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Modules\CloudDrive\CloudDriveModule;
use DDD\Tests\CloudDrive\Unit\Agents\Support\SlotLimitedAgentFileSinkService;
use DDD\Tests\CloudDrive\Unit\Agents\Support\SlotRecordingExternalDriveAgentStoreService;
use DDD\Tests\CloudDrive\Unit\Agents\Support\WriteSlotAgentDriveStoreService;
use DDD\Tests\CloudDrive\Unit\Feed\Fakes\InMemoryLockCache;
use PHPUnit\Framework\TestCase;

/**
 * A file of a connected drive is copied into our drive inside one of the host's write slots: the background copy of
 * ddd-agents runs several slices side by side in processes of their own, and the slots keep them within the drive
 * service's write budget. The slot is given back after the copy, also when the copy is refused; without a slot limit
 * the copy runs as before.
 */
class ConnectedDriveCopyWriteSlotTest extends TestCase
{
    protected function setUp(): void
    {
        if (!interface_exists(CloudDriveModule::AGENT_FILE_SINK_CLASS)) {
            self::markTestSkipped('needs a ddd-agents release with the AgentFileSink port');
        }
    }

    protected function buildStore(InMemoryLockCache $inMemoryLockCache, ?int $maxConcurrentWrites): WriteSlotAgentDriveStoreService
    {
        return new WriteSlotAgentDriveStoreService(
            new SlotLimitedAgentFileSinkService($inMemoryLockCache, $maxConcurrentWrites),
            new SlotRecordingExternalDriveAgentStoreService($inMemoryLockCache)
        );
    }

    public function testTheCopyRunsInsideAWriteSlotAndGivesItBack(): void
    {
        $inMemoryLockCache = new InMemoryLockCache();
        $store = $this->buildStore($inMemoryLockCache, 2);

        $store->copyExternalItem(AgentToolCallProvenance::forDirectCallWithoutAgent(), new AgentDrivePath(), new DriveSpace(), new AgentDriveMount());

        self::assertSame([1], $store->slotRecordingExternalDriveAgentStoreService->heldSlotCounts);
        self::assertSame([], $inMemoryLockCache->lockTokensByKey, 'the slot is free again');
    }

    public function testARefusedCopyGivesItsSlotBack(): void
    {
        $inMemoryLockCache = new InMemoryLockCache();
        $store = $this->buildStore($inMemoryLockCache, 2);
        $store->slotRecordingExternalDriveAgentStoreService->refusesTheCopy = true;

        try {
            $store->copyExternalItem(AgentToolCallProvenance::forDirectCallWithoutAgent(), new AgentDrivePath(), new DriveSpace(), new AgentDriveMount());
            self::fail('the refusal reaches the caller');
        } catch (BadRequestException) {
        }
        self::assertSame([], $inMemoryLockCache->lockTokensByKey);
    }

    public function testWithoutASlotLimitTheCopyRunsAsBefore(): void
    {
        $inMemoryLockCache = new InMemoryLockCache();
        $store = $this->buildStore($inMemoryLockCache, 0);

        $store->copyExternalItem(AgentToolCallProvenance::forDirectCallWithoutAgent(), new AgentDrivePath(), new DriveSpace(), new AgentDriveMount());

        self::assertSame([0], $store->slotRecordingExternalDriveAgentStoreService->heldSlotCounts);
    }
}
