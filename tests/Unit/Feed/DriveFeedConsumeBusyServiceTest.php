<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Feed;

use DDD\Domain\CloudDrive\Exceptions\DriveServiceUnavailableException;
use DDD\Symfony\Commands\CloudDriveClient\DriveFeedConsume;
use DDD\Tests\CloudDrive\Unit\Feed\Fakes\ScriptedDriveFeedConsumerService;
use DDD\Tests\CloudDrive\Unit\Feed\Fakes\StagedDriveFeedConsumeCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * A busy drive service (no free slot, after the client's own wait) is a warning, never an uncaught exception that the
 * console logs as CRITICAL: a single run fails and says so, a worker says so once, waits with a growing pause and
 * reads on. A refusal that needs a fix still propagates.
 */
class DriveFeedConsumeBusyServiceTest extends TestCase
{
    public function testASingleRunWarnsAndFailsWithoutAnUncaughtException(): void
    {
        $scriptedDriveFeedConsumerService = new ScriptedDriveFeedConsumerService();
        $scriptedDriveFeedConsumerService->isHalted = false;
        $scriptedDriveFeedConsumerService->busyServiceRuns = 1;
        $staged = new StagedDriveFeedConsumeCommand($scriptedDriveFeedConsumerService);
        $commandTester = new CommandTester($staged);

        $this->assertSame(Command::FAILURE, $commandTester->execute([]));
        $this->assertStringContainsString('busy', $commandTester->getDisplay());
        $this->assertSame([], $staged->busyServiceSleeps);
    }

    public function testAWorkerWarnsOnceWaitsLongerEachTimeAndReadsOn(): void
    {
        $scriptedDriveFeedConsumerService = new ScriptedDriveFeedConsumerService();
        $scriptedDriveFeedConsumerService->isHalted = false;
        $scriptedDriveFeedConsumerService->busyServiceRuns = 3;
        $staged = new StagedDriveFeedConsumeCommand($scriptedDriveFeedConsumerService);
        $commandTester = new CommandTester($staged);

        $this->assertSame(Command::SUCCESS, $commandTester->execute(['--loopSeconds' => '1', '--sleepSeconds' => '1']));
        $this->assertCount(3, $staged->busyServiceSleeps);
        $display = $commandTester->getDisplay();
        $this->assertSame(1, substr_count($display, 'is busy right now'), 'said once');
        $this->assertStringContainsString('answers again', $display);
        $this->assertStringContainsString('(caught up)', $display);
    }

    public function testAPermanentRefusalStillPropagates(): void
    {
        $scriptedDriveFeedConsumerService = new ScriptedDriveFeedConsumerService();
        $scriptedDriveFeedConsumerService->throwsPermanentRefusal = true;
        $commandTester = new CommandTester(new StagedDriveFeedConsumeCommand($scriptedDriveFeedConsumerService));
        $this->expectException(DriveServiceUnavailableException::class);
        $commandTester->execute([]);
    }

    public function testTheWorkersPauseGrowsHonoursRetryAfterAndStaysBounded(): void
    {
        $this->assertSame(5, DriveFeedConsume::computeBusyServicePauseSeconds(5, 1, 600), 'at least the Retry-After');
        $this->assertSame(DriveFeedConsume::MIN_BUSY_SERVICE_SLEEP_SECONDS, DriveFeedConsume::computeBusyServicePauseSeconds(null, 1, 600));
        $this->assertSame(DriveFeedConsume::MIN_BUSY_SERVICE_SLEEP_SECONDS * 4, DriveFeedConsume::computeBusyServicePauseSeconds(1, 3, 600));
        $this->assertSame(DriveFeedConsume::MAX_BUSY_SERVICE_SLEEP_SECONDS, DriveFeedConsume::computeBusyServicePauseSeconds(null, 40, 600));
        $this->assertSame(1, DriveFeedConsume::computeBusyServicePauseSeconds(30, 1, 0), 'never past the loop');
    }
}
