<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents\Support;

use DDD\Domain\CloudDrive\Services\AI\FileSink\CloudDriveAgentFileSinkService;
use DDD\Infrastructure\Cache\Cache as LockCache;

/** The agent file sink with its write slots in memory, its settings given and its pauses recorded instead of slept */
class SlotLimitedAgentFileSinkService extends CloudDriveAgentFileSinkService
{
    /** @var int[] the pauses before another look for a free write slot, in milliseconds */
    public array $writeSlotPauses = [];

    /** True: the pauses are slept for real (several processes compete for the slots) */
    public bool $sleepsForReal = false;

    public function __construct(public LockCache $inMemoryLockCache, public ?int $maxConcurrentWritesForTest = 2, public ?int $writeSlotWaitSecondsForTest = 1)
    {
    }

    protected function getAgentFileSinkSetting(string $name): mixed
    {
        return match ($name) {
            'maxConcurrentWrites' => $this->maxConcurrentWritesForTest,
            'writeSlotWaitSeconds' => $this->writeSlotWaitSecondsForTest,
            default => null,
        };
    }

    protected function getWriteSlotLockCache(): ?LockCache
    {
        return $this->inMemoryLockCache;
    }

    protected function waitForWriteSlot(int $pauseMilliseconds): void
    {
        $this->writeSlotPauses[] = $pauseMilliseconds;
        if ($this->sleepsForReal) {
            usleep($pauseMilliseconds * 1000);
        }
    }
}
