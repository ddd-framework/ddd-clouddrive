<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Feed;

use DDD\Tests\CloudDrive\Unit\Feed\Fakes\ScriptedDriveFeedConsumerService;
use DDD\Tests\CloudDrive\Unit\Feed\Fakes\StagedDriveFeedConsumeCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * A halted consumer (cursor from another epoch): a single run fails, a worker stays up, says so once, waits and reads
 * on after the reset — no exit a process manager would turn into a crash loop.
 */
class DriveFeedConsumeHaltedWorkerTest extends TestCase
{
    public function testASingleRunOfAHaltedConsumerFails(): void
    {
        $staged = new StagedDriveFeedConsumeCommand(new ScriptedDriveFeedConsumerService());
        $commandTester = new CommandTester($staged);
        $this->assertSame(Command::FAILURE, $commandTester->execute([]));
        $this->assertStringContainsString('is halted (CURSOR_FROM_OTHER_EPOCH)', $commandTester->getDisplay());
        $this->assertSame([], $staged->haltedSleeps);
    }

    public function testAWorkerWaitsWhileHaltedAndReadsOnAfterTheReset(): void
    {
        $scriptedDriveFeedConsumerService = new ScriptedDriveFeedConsumerService();
        $staged = new StagedDriveFeedConsumeCommand($scriptedDriveFeedConsumerService);
        $staged->resetAfterHaltedSleeps = 3;
        $commandTester = new CommandTester($staged);
        $exitCode = $commandTester->execute(['--loopSeconds' => '1', '--haltedSleepSeconds' => '30', '--sleepSeconds' => '1']);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertSame([1, 1, 1], $staged->haltedSleeps, 'a pause never outlasts the loop');
        $this->assertGreaterThanOrEqual(4, $scriptedDriveFeedConsumerService->consumeCount);
        $display = $commandTester->getDisplay();
        $this->assertSame(1, substr_count($display, 'is halted'), 'the halt is said once');
        $this->assertStringContainsString('is no longer halted', $display);
        $this->assertStringContainsString('(caught up)', $display);
    }
}
