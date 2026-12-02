<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services;

use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\Outbox\DriveHostTransactionsService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Contracts\Service\Attribute\Required;
use Throwable;

/**
 * Calls the host's node lifecycle listeners ({@see DriveNodeLifecycleListener}), each in its own savepoint of the host
 * transaction ({@see DriveHostTransactionsService::runInSavepoint()}): a listener that throws (a database error on
 * PostgreSQL included) is rolled back alone, the others still run, and the first throw is thrown on afterwards, so the
 * feed consumer retries the event and, after its attempts, reports it (no purge is lost silently).
 *
 * Purges happen inside the drive service (a request of the host, the trash retention, a transfer's step 2, the erase
 * of a space), so no client service calls this in process: the host's change-feed consumer calls
 * {@see self::notifyNodesPurged()} for every PURGED and SPACE_ERASED event, once per purge whoever started it.
 */
class DriveNodeLifecycleListenersService extends Service
{
    /** @var iterable<DriveNodeLifecycleListener> */
    protected iterable $listeners = [];

    /** @param iterable<DriveNodeLifecycleListener> $listeners */
    #[Required]
    public function setListeners(
        #[AutowireIterator(DriveNodeLifecycleListener::TAG)]
        iterable $listeners
    ): void {
        $this->listeners = $listeners;
    }

    /**
     * @param int[] $driveNodeIds
     * @throws Throwable the first listener that failed, after every listener ran
     */
    public function notifyNodesPurged(DriveSpace $driveSpace, array $driveNodeIds): void
    {
        $driveNodeIds = array_values(array_unique(array_filter(array_map('intval', $driveNodeIds))));
        if ($driveNodeIds === []) {
            return;
        }
        $firstThrowable = null;
        foreach ($this->listeners as $driveNodeLifecycleListener) {
            try {
                $this->getDriveHostTransactionsService()->runInSavepoint($driveNodeLifecycleListener->onNodesPurged(...), $driveSpace, $driveNodeIds);
            } catch (Throwable $throwable) {
                // the other listeners still run; the first failure fails the event afterwards
                $firstThrowable ??= $throwable;
            }
        }
        if ($firstThrowable !== null) {
            throw $firstThrowable;
        }
    }

    protected function getDriveHostTransactionsService(): DriveHostTransactionsService
    {
        /** @var DriveHostTransactionsService $driveHostTransactionsService */
        $driveHostTransactionsService = DDDService::instance()->getService(DriveHostTransactionsService::class);
        return $driveHostTransactionsService;
    }
}
