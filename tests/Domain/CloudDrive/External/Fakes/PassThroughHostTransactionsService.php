<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\External\Fakes;

use DDD\Domain\CloudDrive\Services\Outbox\DriveHostTransactionsService;
use Throwable;

/** The host transaction without a database: runs the callback, counts the transactions and savepoints and records a rollback */
class PassThroughHostTransactionsService extends DriveHostTransactionsService
{
    public int $transactionCount = 0;

    public int $rollbackCount = 0;

    public int $depth = 0;

    public int $savepointCount = 0;

    public int $savepointRollbackCount = 0;

    public function runInTransaction(callable $callback, mixed ...$arguments): mixed
    {
        $this->transactionCount++;
        $this->depth++;
        try {
            return $callback(...$arguments);
        } catch (Throwable $throwable) {
            $this->rollbackCount++;
            throw $throwable;
        } finally {
            $this->depth--;
        }
    }

    public function runInSavepoint(callable $callback, mixed ...$arguments): mixed
    {
        $this->savepointCount++;
        try {
            return $callback(...$arguments);
        } catch (Throwable $throwable) {
            $this->savepointRollbackCount++;
            throw $throwable;
        }
    }

    public function isInTransaction(): bool
    {
        return $this->depth > 0;
    }
}
