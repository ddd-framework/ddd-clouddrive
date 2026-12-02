<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodes;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\Transfers\DriveSpaceTransferPreview;
use DDD\Domain\CloudDrive\Entities\Transfers\DriveSpaceTransferResult;
use DDD\Domain\CloudDrive\Entities\Transfers\DriveTransferLostLinks;
use DDD\Domain\CloudDrive\Entities\Transfers\DriveTransferredNodes;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceNotFoundException;
use DDD\Domain\CloudDrive\Services\Outbox\DriveHostTransactionsService;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceCallsTrait;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\Exception;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Contracts\Service\Attribute\Required;
use Throwable;

/**
 * Moves files and folders to another space in two steps of the drive service (contract H1-H4): a preview first (H1;
 * the links of the application that are lost come from the {@see DriveSpaceTransferListener} port), then step 1 (H2:
 * the target is written, the source stays untouched and locked), the application re-links its rows in one host
 * transaction ({@see DriveSpaceTransferListener::onNodesTransferred()}; a throw stops here, the transfer stays
 * PREPARED), then step 2 (H4: the moved source nodes are purged).
 *
 * An asynchronous transfer of the service answers QUEUED: the host's feed consumer finishes it on TRANSFER_PREPARED with
 * {@see self::completePreparedTransfer()}. Needs the write right on both spaces.
 */
class DriveSpaceTransfersService extends Service
{
    use DriveServiceCallsTrait;

    /** @var int The most files one transfer moves (subtrees included) */
    public const int MAX_TRANSFERRED_FILES = 2000;

    /** @var iterable<DriveSpaceTransferListener> */
    protected iterable $listeners = [];

    /** @param iterable<DriveSpaceTransferListener> $listeners */
    #[Required]
    public function setListeners(
        #[AutowireIterator(DriveSpaceTransferListener::TAG)]
        iterable $listeners
    ): void {
        $this->listeners = $listeners;
    }

    /**
     * H1: what moving the nodes (all of one space) into the target would do; nothing is written. `lostLinks` comes from
     * the host's listeners.
     *
     * @throws BadRequestException
     * @throws Exception
     */
    public function previewTransfer(DriveNodes $driveNodes, DriveSpace $targetDriveSpace, ?DriveNode $targetFolderNode): DriveSpaceTransferPreview
    {
        $sourceDriveSpaceId = $this->requireSourceSpaceId($driveNodes);
        $driveServiceResponse = $this->readFromService('POST', '/spaces/' . $sourceDriveSpaceId . '/nodes/transfer/preview', [], $this->buildTransferBody($driveNodes, $targetDriveSpace, $targetFolderNode));
        $driveSpaceTransferPreview = $driveServiceResponse->hydrate('preview', DriveSpaceTransferPreview::class) ?? new DriveSpaceTransferPreview();
        foreach ($this->findLinksLostOnTransfer($driveNodes, $targetDriveSpace)->getElements() as $driveTransferLostLink) {
            $driveSpaceTransferPreview->lostLinks->add($driveTransferLostLink);
        }
        return $driveSpaceTransferPreview;
    }

    /**
     * Moves the nodes (all of one space) into a folder of the target space (its root when none is given): H2, then
     * the listeners and H4 ({@see self::completePreparedTransfer()}). Whether step 1 runs as a job of the service
     * (answer `isQueued`, state QUEUED) is the service's configuration (`asyncTransfer`); `$async` is kept for the
     * callers of 0.9 and not sent.
     *
     * @throws BadRequestException
     * @throws Exception
     */
    public function transferNodes(DriveNodes $driveNodes, DriveSpace $targetDriveSpace, ?DriveNode $targetFolderNode, ?bool $async = null): DriveSpaceTransferResult
    {
        $sourceDriveSpaceId = $this->requireSourceSpaceId($driveNodes);
        $driveServiceResponse = $this->writeToService('POST', '/spaces/' . $sourceDriveSpaceId . '/nodes/transfer', $this->buildTransferBody($driveNodes, $targetDriveSpace, $targetFolderNode));
        $driveSpaceTransferResult = $this->hydrateResult($driveServiceResponse->hydrate('result', DriveSpaceTransferResult::class));
        if ($driveSpaceTransferResult->state !== DriveSpaceTransferResult::STATE_PREPARED) {
            return $driveSpaceTransferResult;
        }
        $sourceDriveSpace = $this->getDriveSpacesService()->requireSpaceWithRight($sourceDriveSpaceId);
        return $this->completePreparedTransfer($driveSpaceTransferResult, $driveNodes, $sourceDriveSpace, $targetDriveSpace);
    }

    /**
     * Step 2 of a PREPARED transfer: the listeners re-link the application's rows to the target nodes in one host
     * transaction, then H4 purges the moved source nodes. A listener that throws: nothing re-linked, no H4, the transfer
     * stays PREPARED and the error is thrown. The feed consumer calls this on TRANSFER_PREPARED of an asynchronous transfer; repeatable
     * (H4 is), the listeners must be idempotent.
     *
     * @throws Exception
     */
    public function completePreparedTransfer(DriveSpaceTransferResult $driveSpaceTransferResult, DriveNodes $movedSourceNodes, DriveSpace $sourceDriveSpace, DriveSpace $targetDriveSpace): DriveSpaceTransferResult
    {
        $this->notifyNodesTransferred($movedSourceNodes, $sourceDriveSpace, $targetDriveSpace, $driveSpaceTransferResult);
        $finalizedResult = $this->finalizeTransfer((int)$driveSpaceTransferResult->driveTransferId);
        if ($finalizedResult->transferredNodes->count() === 0 && $driveSpaceTransferResult->transferredNodes->count() > 0) {
            $finalizedResult->transferredNodes = $driveSpaceTransferResult->transferredNodes;
        }
        if ($finalizedResult->skipped->count() === 0 && $driveSpaceTransferResult->skipped->count() > 0) {
            $finalizedResult->skipped = $driveSpaceTransferResult->skipped;
        }
        return $finalizedResult;
    }

    /** H3: a transfer by id (read right on its source or target space); null when unknown or not readable */
    public function findTransfer(int $driveTransferId): ?DriveSpaceTransferResult
    {
        try {
            $driveServiceResponse = $this->readFromService('GET', '/transfers/' . $driveTransferId);
        } catch (DriveServiceNotFoundException) {
            return null;
        }
        return $this->hydrateResult($driveServiceResponse->hydrate('result', DriveSpaceTransferResult::class));
    }

    /**
     * H4: purges the moved source nodes of a PREPARED transfer; repeatable (409 `TRANSFER_NOT_PREPARED` otherwise)
     *
     * @throws Exception
     */
    public function finalizeTransfer(int $driveTransferId): DriveSpaceTransferResult
    {
        $driveServiceResponse = $this->writeToService('POST', '/transfers/' . $driveTransferId . '/finalize');
        return $this->hydrateResult($driveServiceResponse->hydrate('result', DriveSpaceTransferResult::class));
    }

    /** @return array<string, mixed> the body of H1 and H2 */
    protected function buildTransferBody(DriveNodes $driveNodes, DriveSpace $targetDriveSpace, ?DriveNode $targetFolderNode): array
    {
        $driveNodeIds = [];
        foreach ($driveNodes->getElements() as $driveNode) {
            $driveNodeIds[] = (int)$driveNode->id;
        }
        $body = ['driveNodeIds' => $driveNodeIds, 'targetDriveSpaceId' => (int)$targetDriveSpace->id];
        if ($targetFolderNode !== null) {
            $body['targetFolderNodeId'] = (int)$targetFolderNode->id;
        }
        return $body;
    }

    /**
     * The one space every node belongs to
     *
     * @throws BadRequestException
     */
    protected function requireSourceSpaceId(DriveNodes $driveNodes): int
    {
        $sourceDriveSpaceIds = [];
        foreach ($driveNodes->getElements() as $driveNode) {
            $sourceDriveSpaceIds[(int)$driveNode->driveSpaceId] = true;
        }
        if (count($sourceDriveSpaceIds) !== 1) {
            throw new BadRequestException('A transfer moves nodes of exactly one space.');
        }
        return (int)array_key_first($sourceDriveSpaceIds);
    }

    protected function hydrateResult(?DriveSpaceTransferResult $driveSpaceTransferResult): DriveSpaceTransferResult
    {
        $driveSpaceTransferResult ??= new DriveSpaceTransferResult();
        $driveSpaceTransferResult->isQueued = $driveSpaceTransferResult->isQueued || $driveSpaceTransferResult->state === DriveSpaceTransferResult::STATE_QUEUED;
        return $driveSpaceTransferResult;
    }

    protected function findLinksLostOnTransfer(DriveNodes $driveNodes, DriveSpace $targetDriveSpace): DriveTransferLostLinks
    {
        $driveTransferLostLinks = new DriveTransferLostLinks();
        foreach ($this->listeners as $driveSpaceTransferListener) {
            try {
                foreach ($driveSpaceTransferListener->findLinksLostOnTransfer($driveNodes, $targetDriveSpace)->getElements() as $driveTransferLostLink) {
                    $driveTransferLostLinks->add($driveTransferLostLink);
                }
            } catch (Throwable $throwable) {
                $this->logListenerFailure($driveSpaceTransferListener, 'findLinksLostOnTransfer', $throwable);
            }
        }
        return $driveTransferLostLinks;
    }

    /**
     * The re-links of every listener in ONE host transaction (H2 → H4): a listener that throws rolls all
     * of them back and the throw goes on, so H4 is not sent and the transfer stays PREPARED (a retry or the operator
     * finishes it); the application's links are never lost silently.
     *
     * @throws Throwable
     */
    protected function notifyNodesTransferred(DriveNodes $movedSourceNodes, DriveSpace $sourceDriveSpace, DriveSpace $targetDriveSpace, DriveSpaceTransferResult $driveSpaceTransferResult): void
    {
        $this->getDriveHostTransactionsService()->runInTransaction($this->callTransferListeners(...), $movedSourceNodes, $sourceDriveSpace, $targetDriveSpace, $driveSpaceTransferResult->transferredNodes);
    }

    /** Every listener's re-links, in order; a throw goes on (inside the host transaction of {@see self::notifyNodesTransferred()}) */
    protected function callTransferListeners(DriveNodes $movedSourceNodes, DriveSpace $sourceDriveSpace, DriveSpace $targetDriveSpace, DriveTransferredNodes $driveTransferredNodes): void
    {
        foreach ($this->listeners as $driveSpaceTransferListener) {
            $driveSpaceTransferListener->onNodesTransferred($movedSourceNodes, $sourceDriveSpace, $targetDriveSpace, $driveTransferredNodes);
        }
    }

    protected function logListenerFailure(DriveSpaceTransferListener $driveSpaceTransferListener, string $hookName, Throwable $throwable): void
    {
        DDDService::instance()->getLogger()->warning('[CloudDrive] space transfer listener failed', [
            'listener' => $driveSpaceTransferListener::class,
            'hook' => $hookName,
            'reason' => $throwable::class . ': ' . mb_substr($throwable->getMessage(), 0, 500),
        ]);
    }

    protected function getDriveHostTransactionsService(): DriveHostTransactionsService
    {
        /** @var DriveHostTransactionsService $driveHostTransactionsService */
        $driveHostTransactionsService = DDDService::instance()->getService(DriveHostTransactionsService::class);
        return $driveHostTransactionsService;
    }

    protected function getDriveSpacesService(): DriveSpacesService
    {
        /** @var DriveSpacesService $driveSpacesService */
        $driveSpacesService = DDDService::instance()->getService(DriveSpacesService::class);
        return $driveSpacesService;
    }
}
