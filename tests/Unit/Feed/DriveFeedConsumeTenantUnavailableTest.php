<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Feed;

use DDD\Symfony\Commands\CloudDriveClient\DriveFeedConsume;
use DDD\Tests\CloudDrive\Unit\Feed\Fakes\ScriptedDriveFeedConsumerService;
use DDD\Tests\CloudDrive\Unit\Feed\Fakes\StagedDriveFeedConsumeCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * A multi-tenant drive service answers 503 `TENANT_UNAVAILABLE`: a single run fails and says so, a worker says so
 * once, waits at least the minimum pause (longer when `Retry-After` asks) and reads on — no crash loop, no burst.
 */
class DriveFeedConsumeTenantUnavailableTest extends TestCase
{
    public function testASingleRunFailsAndSaysWhy(): void
    {
        $scriptedDriveFeedConsumerService = new ScriptedDriveFeedConsumerService();
        $scriptedDriveFeedConsumerService->isHalted = false;
        $scriptedDriveFeedConsumerService->tenantUnavailableRuns = 1;
        $staged = new StagedDriveFeedConsumeCommand($scriptedDriveFeedConsumerService);
        $commandTester = new CommandTester($staged);

        $this->assertSame(Command::FAILURE, $commandTester->execute([]));
        $this->assertStringContainsString('TENANT_UNAVAILABLE', $commandTester->getDisplay());
        $this->assertSame(1, $scriptedDriveFeedConsumerService->consumeCount);
        $this->assertSame([], $staged->tenantUnavailableSleeps);
    }

    public function testAWorkerWaitsAndReadsOnWhenTheServiceTakesTheTenantAgain(): void
    {
        $scriptedDriveFeedConsumerService = new ScriptedDriveFeedConsumerService();
        $scriptedDriveFeedConsumerService->isHalted = false;
        $scriptedDriveFeedConsumerService->tenantUnavailableRuns = 2;
        $scriptedDriveFeedConsumerService->tenantRetryAfterSeconds = 40;
        $staged = new StagedDriveFeedConsumeCommand($scriptedDriveFeedConsumerService);
        $commandTester = new CommandTester($staged);

        $this->assertSame(Command::SUCCESS, $commandTester->execute(['--loopSeconds' => '1', '--sleepSeconds' => '1']));
        $this->assertCount(2, $staged->tenantUnavailableSleeps);
        $this->assertSame([1, 1], $staged->tenantUnavailableSleeps, 'a pause never outlasts the loop');
        $this->assertGreaterThanOrEqual(3, $scriptedDriveFeedConsumerService->consumeCount);
        $display = $commandTester->getDisplay();
        $this->assertSame(1, substr_count($display, 'TENANT_UNAVAILABLE'), 'said once');
        $this->assertStringContainsString('takes the tenant again', $display);
        $this->assertStringContainsString('(caught up)', $display);
    }

    public function testTheWorkersPauseIsAtLeastTheMinimumAndHonoursRetryAfter(): void
    {
        $this->assertSame(DriveFeedConsume::MIN_TENANT_UNAVAILABLE_SLEEP_SECONDS, DriveFeedConsume::computeTenantUnavailablePauseSeconds(null, 600));
        $this->assertSame(DriveFeedConsume::MIN_TENANT_UNAVAILABLE_SLEEP_SECONDS, DriveFeedConsume::computeTenantUnavailablePauseSeconds(2, 600));
        $this->assertSame(90, DriveFeedConsume::computeTenantUnavailablePauseSeconds(90, 600));
        $this->assertSame(DriveFeedConsume::getMaxPauseSeconds(), DriveFeedConsume::computeTenantUnavailablePauseSeconds(3600, 6000), 'never past half the lock');
        $this->assertSame(1, DriveFeedConsume::computeTenantUnavailablePauseSeconds(90, 0));
    }
}
