<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Concurrency;

use DDD\Domain\CloudDrive\Services\AI\FileSink\CloudDriveAgentFileSinkService;
use DDD\Modules\CloudDrive\CloudDriveModule;
use PHPUnit\Framework\TestCase;

/**
 * The load of a host with dozens of turn workers: several conversation trees, each with up to 5 model sub-agents and 12
 * tool runs, writing to the drive at once. Real processes compete:
 * - for the agent file sink's write slots (a shared lock directory): never more than `maxConcurrentWrites` hold one,
 *   and every writer of a wave of 34 gets one within the default wait;
 * - for the slots of a busy drive (`php -S` with workers, 4 calls at once, 429 with `Retry-After` beyond): 20 callers
 *   with the shipped retry settings all get through within the wait budget, never more than 4 at once.
 */
class DriveWritesUnderLoadTest extends TestCase
{
    protected string $directory = '';

    /** @var resource|null */
    protected $serverProcess = null;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/drive-load-test-' . bin2hex(random_bytes(4));
        mkdir($this->directory . '/locks', 0700, true);
    }

    protected function tearDown(): void
    {
        $this->stopServer();
        exec('rm -rf ' . escapeshellarg($this->directory));
    }

    /**
     * Stops the busy drive with its workers: `php -S` with PHP_CLI_SERVER_WORKERS forks worker processes that outlive a
     * terminated parent, so the workers are ended first (while they are still its children), then the parent
     */
    protected function stopServer(): void
    {
        if (!is_resource($this->serverProcess)) {
            return;
        }
        $serverProcessId = (int)(proc_get_status($this->serverProcess)['pid'] ?? 0);
        if ($serverProcessId > 0) {
            exec('pkill -TERM -P ' . $serverProcessId . ' 2>/dev/null');
        }
        proc_terminate($this->serverProcess);
        proc_close($this->serverProcess);
        $this->serverProcess = null;
    }

    public function testAWaveOfThirtyFourWritersSharesTheDefaultWriteSlots(): void
    {
        if (!interface_exists(CloudDriveModule::AGENT_FILE_SINK_CLASS)) {
            self::markTestSkipped('needs a ddd-agents release with the AgentFileSink port');
        }
        $holdersFile = $this->directory . '/holders';
        $writerCount = 34;
        $outcomes = $this->runProcesses(array_fill(0, $writerCount, [
            __DIR__ . '/bin/write-slot-writer.php',
            $this->directory . '/locks',
            $holdersFile,
            (string)CloudDriveAgentFileSinkService::DEFAULT_MAX_CONCURRENT_WRITES,
            (string)CloudDriveAgentFileSinkService::DEFAULT_WRITE_SLOT_WAIT_SECONDS,
            '300',
        ]));

        self::assertCount($writerCount, $outcomes);
        self::assertSame($writerCount, count(array_filter($outcomes, static fn(array $outcome): bool => $outcome['gotSlot'] === true)), 'every writer of the wave gets a slot within the default wait');
        [$currentHolders, $maximumHolders] = array_map('intval', explode(' ', trim((string)file_get_contents($holdersFile))));
        self::assertSame(0, $currentHolders);
        self::assertSame(CloudDriveAgentFileSinkService::DEFAULT_MAX_CONCURRENT_WRITES, $maximumHolders, 'the slots are used to the limit, never beyond');
        self::assertLessThan(CloudDriveAgentFileSinkService::DEFAULT_WRITE_SLOT_WAIT_SECONDS * 1000, max(array_column($outcomes, 'waitedMilliseconds')));
    }

    public function testTwentyCallersGetThroughABusyDriveWithinTheWaitBudget(): void
    {
        $port = $this->findFreePort();
        $stateFile = $this->directory . '/drive-state';
        $environment = getenv() + ['PHP_CLI_SERVER_WORKERS' => '24', 'DRIVE_TEST_STATE' => $stateFile, 'DRIVE_TEST_SLOTS' => '4', 'DRIVE_TEST_HOLD_MS' => '300'];
        $environment['PHP_CLI_SERVER_WORKERS'] = '24';
        $this->serverProcess = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, __DIR__ . '/bin/busy-drive-router.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, $environment);
        // a fatal error or an abort skips tearDown()
        register_shutdown_function(fn() => $this->stopServer());
        $this->waitForPort($port);

        $callerCount = 20;
        $outcomes = $this->runProcesses(array_fill(0, $callerCount, [__DIR__ . '/bin/busy-drive-caller.php', 'http://127.0.0.1:' . $port, '20']));

        self::assertCount($callerCount, $outcomes);
        foreach ($outcomes as $outcome) {
            self::assertTrue($outcome['isWritten'], 'refused: ' . (string)$outcome['message']);
            self::assertLessThan(20000 + 10000, $outcome['elapsedMilliseconds']);
        }
        [, $maximumAtOnce, $refusedCalls] = array_map('intval', explode(' ', trim((string)file_get_contents($stateFile))));
        self::assertLessThanOrEqual(4, $maximumAtOnce);
        self::assertGreaterThan(0, $refusedCalls, 'the drive was busy: callers waited for it');
    }

    /**
     * Starts every process at once and collects the JSON line each prints
     *
     * @param string[][] $argumentLists the script and its arguments, per process
     * @return array<int, array<string, mixed>>
     */
    protected function runProcesses(array $argumentLists): array
    {
        $processes = [];
        foreach ($argumentLists as $index => $arguments) {
            $process = proc_open(array_merge([PHP_BINARY], $arguments), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $processes[$index] = [$process, $pipes];
        }
        $outcomes = [];
        foreach ($processes as $index => [$process, $pipes]) {
            $output = (string)stream_get_contents($pipes[1]);
            $errorOutput = (string)stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);
            $outcome = json_decode(trim(substr($output, (int)strrpos($output, '{'))), true);
            self::assertIsArray($outcome, 'process ' . $index . ' printed: ' . $output . $errorOutput);
            $outcomes[$index] = $outcome;
        }
        return $outcomes;
    }

    protected function findFreePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int)substr((string)stream_socket_get_name($socket, false), strrpos((string)stream_socket_get_name($socket, false), ':') + 1);
        fclose($socket);
        return $port;
    }

    protected function waitForPort(int $port): void
    {
        for ($attempt = 0; $attempt < 100; $attempt++) {
            $connection = @fsockopen('127.0.0.1', $port, $errorNumber, $errorMessage, 0.1);
            if ($connection !== false) {
                fclose($connection);
                return;
            }
            usleep(50000);
        }
        self::fail('the busy drive did not start');
    }
}
