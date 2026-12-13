<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Feed\Fakes;

use DDD\Domain\CloudDrive\Services\Feed\DriveFeedConsumerService;
use DDD\Symfony\Commands\CloudDriveClient\DriveFeedConsume;

/**
 * The feed command without cache and container: a cache that can hold locks (whatever APCu does in this PHP), a lock that always holds, the scripted consumer; a halted pause
 * records its length and, after {@see $resetAfterHaltedSleeps} pauses, resets the halt (an operator's reset-cursor).
 */
class StagedDriveFeedConsumeCommand extends DriveFeedConsume
{
    /** @var int[] the halted pauses asked for, in seconds */
    public array $haltedSleeps = [];

    public ?int $resetAfterHaltedSleeps = null;

    /** @var int[] the pauses while the tenant was unavailable, in seconds */
    public array $tenantUnavailableSleeps = [];

    /** @var int[] the pauses while the drive service was busy, in seconds */
    public array $busyServiceSleeps = [];

    public function __construct(public ScriptedDriveFeedConsumerService $scriptedDriveFeedConsumerService)
    {
        parent::__construct();
    }

    protected function getDriveFeedConsumerService(): DriveFeedConsumerService
    {
        return $this->scriptedDriveFeedConsumerService;
    }

    protected function canHoldConsumerLock(): bool
    {
        return true;
    }

    protected function acquireConsumerLock(): ?string
    {
        return 'test-lock';
    }

    protected function releaseConsumerLock(): void
    {
    }

    protected function refreshLock(): bool
    {
        return true;
    }

    protected function sleepWhileHalted(int $seconds): void
    {
        $this->haltedSleeps[] = $seconds;
        if ($this->resetAfterHaltedSleeps !== null && count($this->haltedSleeps) >= $this->resetAfterHaltedSleeps) {
            $this->scriptedDriveFeedConsumerService->isHalted = false;
        }
    }

    protected function sleepWhileServiceBusy(int $seconds): void
    {
        $this->busyServiceSleeps[] = $seconds;
    }

    protected function sleepWhileTenantUnavailable(int $seconds): void
    {
        $this->tenantUnavailableSleeps[] = $seconds;
    }
}
