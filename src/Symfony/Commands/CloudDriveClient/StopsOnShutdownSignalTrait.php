<?php

declare(strict_types=1);

namespace DDD\Symfony\Commands\CloudDriveClient;

use Symfony\Component\Console\SignalRegistry\SignalRegistry;

/**
 * A lock-holding loop command ({@see DriveFeedConsume}, {@see DriveOutboxSend}) that stops cleanly on SIGTERM (a
 * rollout), SIGQUIT (the stop signal the official PHP images set, `STOPSIGNAL SIGQUIT`, sent by a container runtime to a
 * command started without a shell in front), SIGINT and SIGHUP: the first signal lets the current page or entry finish, the loop takes no new work and
 * the command's `finally` releases its lock with its own token, so the next run takes the lock at once instead of
 * waiting for its TTL. Without this, the console application exits on SIGTERM / SIGINT right away and `finally` never
 * runs. A second signal stops at once: the lock is released here (an exit skips `finally`) and the process ends with
 * `128 + signal`. Without pcntl nothing is subscribed; the lock then expires by its TTL as before.
 */
trait StopsOnShutdownSignalTrait
{
    /** The shutdown signal this process received (SIGTERM, SIGINT, SIGHUP, SIGQUIT); null = none */
    protected ?int $receivedShutdownSignal = null;

    /**
     * @return int[] SIGTERM, SIGINT, SIGHUP and SIGQUIT where the console can handle signals, else none
     */
    public function getSubscribedSignals(): array
    {
        if (!SignalRegistry::isSupported()) {
            return [];
        }
        return array_values(array_filter(
            [
                defined('SIGTERM') ? SIGTERM : null,
                defined('SIGINT') ? SIGINT : null,
                defined('SIGHUP') ? SIGHUP : null,
                defined('SIGQUIT') ? SIGQUIT : null,
            ]
        ));
    }

    /**
     * The first signal: false (the process goes on; the loop stops after the current item and releases its lock). A
     * second signal: the lock is released now and the process exits with `128 + signal`.
     */
    public function handleSignal(int $signal, int|false $previousExitCode = 0): int|false
    {
        if ($this->receivedShutdownSignal === null) {
            $this->receivedShutdownSignal = $signal;
            return false;
        }
        $this->releaseHeldLock();
        return 128 + $signal;
    }

    /** Whether a shutdown signal arrived: the loop takes no new work */
    public function isShutdownRequested(): bool
    {
        return $this->receivedShutdownSignal !== null;
    }

    /** The exit code of a run stopped by a signal: `128 + signal`, the shell convention */
    protected function getShutdownExitCode(): int
    {
        return 128 + (int)$this->receivedShutdownSignal;
    }

    /** Releases the lock this process holds, with its own token; a no-op when it holds none */
    abstract protected function releaseHeldLock(): void;
}
