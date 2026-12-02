<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Outbox;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Infrastructure\Services\Service;
use Throwable;

/**
 * The host's own database transaction around what must commit together: mirror rows and an outbox
 * entry on revoke, a feed consumer's effects and its cursor, a host change and the outbox entry that tells the drive
 * service. Nested calls join the running transaction (Doctrine's nesting). A test replaces this service with one that
 * runs the callback without a database.
 */
class DriveHostTransactionsService extends Service
{
    /** @var int Names the savepoints of this process apart */
    protected int $savepointSequence = 0;

    /**
     * Runs `$callback(...$arguments)` inside one host transaction: committed when it returns, rolled back when it
     * throws. Pass a method as `$this->method(...)` with its arguments instead of a closure.
     *
     * @template T
     * @param callable(mixed ...): T $callback
     * @return T
     * @throws Throwable
     */
    public function runInTransaction(callable $callback, mixed ...$arguments): mixed
    {
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $connection->beginTransaction();
        try {
            $result = $callback(...$arguments);
            $connection->commit();
            return $result;
        } catch (Throwable $throwable) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $throwable;
        }
    }

    /**
     * Runs `$callback(...$arguments)` inside a savepoint of the running host transaction (a new transaction when none runs): a throw
     * rolls back to the savepoint only and is thrown on, the transaction stays usable. On PostgreSQL an error inside a
     * transaction aborts all of it unless a savepoint is rolled back, so a caller that catches an error of a step and
     * goes on runs that step here (the feed consumer per event, the lifecycle port per listener).
     *
     * @template T
     * @param callable(mixed ...): T $callback
     * @return T
     * @throws Throwable
     */
    public function runInSavepoint(callable $callback, mixed ...$arguments): mixed
    {
        $connection = EntityManagerFactory::getInstance()->getConnection();
        if (!$connection->isTransactionActive()) {
            return $this->runInTransaction($callback, ...$arguments);
        }
        $savepointName = 'clouddrive_savepoint_' . (++$this->savepointSequence);
        $connection->createSavepoint($savepointName);
        try {
            $result = $callback(...$arguments);
        } catch (Throwable $throwable) {
            if ($connection->isTransactionActive()) {
                $connection->rollbackSavepoint($savepointName);
            }
            throw $throwable;
        }
        $connection->releaseSavepoint($savepointName);
        return $result;
    }

    /** Whether the caller runs inside a host transaction now (a call to the service then goes through the outbox) */
    public function isInTransaction(): bool
    {
        $entityManager = EntityManagerFactory::getExistingInstance(EntityManagerFactory::SCOPE_DEFAULT);
        return $entityManager !== null && $entityManager->getConnection()->isTransactionActive();
    }
}
