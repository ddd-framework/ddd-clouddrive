<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceClient;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeBulkResult;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodes;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceCallsTrait;
use DDD\Infrastructure\Base\DateTime\DateTime;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\Exception;
use DDD\Infrastructure\Services\Service;

/**
 * What remains of the drive's maintenance in a host: purges and erasure it asks the drive service for. The sweeps,
 * retention, ingest repairs and the content type backfill run inside the service (`app:drive:maintain` there).
 *
 * K6, K7 and K8 are SYSTEM routes: a caller runs them where it switched the rights off or inside
 * {@see DriveCallContextsService::runAsSystem()}; a USER call is refused (403 `SYSTEM_ONLY`). G4 and G5 need MANAGE.
 *
 * The node lifecycle listeners ({@see DriveNodeLifecycleListenersService}) are told by the host's change-feed consumer
 * (PURGED, SPACE_ERASED), not here: a purge requested here is seen once, through the feed, like every other purge.
 */
class DriveMaintenanceService extends Service
{
    use DriveServiceCallsTrait;

    /** @var int The most nodes one purge or empty-trash call handles */
    public const int MAX_NODES_PER_EMPTY_TRASH = 200;

    /** @var int The most nodes K6 answers */
    public const int MAX_EXPIRED_NODES = 1000;

    /**
     * K8: erases a space with every row and object; the service writes SPACE_ERASED. Answers the service's result lines.
     *
     * @return string[]
     * @throws Exception
     */
    public function eraseSpace(DriveSpace $driveSpace): array
    {
        $driveServiceResponse = $this->writeToService('POST', '/system/spaces/' . (int)$driveSpace->id . '/erase');
        return array_values(array_map('strval', (array)($driveServiceResponse->get('resultLines') ?? [])));
    }

    /**
     * G4: deletes trashed nodes of a space for good, now (at most {@see DriveNodeBulkResult::MAX_NODES}; MANAGE)
     *
     * @param int[] $driveNodeIds
     * @throws Exception
     */
    public function purgeTrashedNodes(DriveSpace $driveSpace, array $driveNodeIds): DriveNodeBulkResult
    {
        $driveServiceResponse = $this->writeToService('POST', '/spaces/' . (int)$driveSpace->id . '/nodes/purge', ['driveNodeIds' => static::normalizeNodeIds($driveNodeIds)]);
        return $driveServiceResponse->hydrate('result', DriveNodeBulkResult::class) ?? new DriveNodeBulkResult();
    }

    /**
     * G5: empties the trash of a space, at most {@see self::MAX_NODES_PER_EMPTY_TRASH} nodes per call (`hasMore`; MANAGE)
     *
     * @throws Exception
     */
    public function emptyTrash(DriveSpace $driveSpace): DriveNodeBulkResult
    {
        $driveServiceResponse = $this->writeToService('POST', '/spaces/' . (int)$driveSpace->id . '/trash/empty');
        return $driveServiceResponse->hydrate('result', DriveNodeBulkResult::class) ?? new DriveNodeBulkResult();
    }

    /**
     * K7: deletes one live or trashed node for good, without the trash (SYSTEM)
     *
     * @throws BadRequestException when the service skipped it (the reason)
     * @throws Exception
     */
    public function purgeNode(DriveNode $driveNode): void
    {
        $driveNodeBulkResult = $this->purgeNodes([(int)$driveNode->id]);
        foreach ($driveNodeBulkResult->skipped->getElements() as $driveNodeBulkSkip) {
            throw new BadRequestException(sprintf('Node %d not purged: %s', (int)$driveNode->id, $driveNodeBulkSkip->reason));
        }
    }

    /**
     * K7: deletes live or trashed nodes of any space for good, without the trash (SYSTEM; at most
     * {@see DriveNodeBulkResult::MAX_NODES})
     *
     * @param int[] $driveNodeIds
     * @throws Exception
     */
    public function purgeNodes(array $driveNodeIds): DriveNodeBulkResult
    {
        $driveNodeIds = static::normalizeNodeIds($driveNodeIds);
        if ($driveNodeIds === []) {
            return new DriveNodeBulkResult();
        }
        $driveServiceResponse = $this->writeToService('POST', '/system/nodes/purge', ['driveNodeIds' => $driveNodeIds]);
        return $driveServiceResponse->hydrate('result', DriveNodeBulkResult::class) ?? new DriveNodeBulkResult();
    }

    /**
     * K6: nodes over all spaces whose expiry lies before `$expiresBefore`, oldest first (SYSTEM; at most
     * {@see self::MAX_EXPIRED_NODES})
     *
     * @throws Exception
     */
    public function findNodesExpiringBefore(DateTime $expiresBefore, int $limit = self::MAX_EXPIRED_NODES): DriveNodes
    {
        $driveServiceResponse = $this->readFromService('POST', '/system/nodes/query', [], [
            'expiresBefore' => $expiresBefore->format(DATE_ATOM),
            'limit' => max(1, min(self::MAX_EXPIRED_NODES, $limit)),
        ]);
        return $driveServiceResponse->hydrate('driveNodes', DriveNodes::class) ?? new DriveNodes();
    }

    /**
     * @param array<int|string> $driveNodeIds
     * @return int[]
     */
    public static function normalizeNodeIds(array $driveNodeIds): array
    {
        return DriveServiceClient::normalizePositiveIds($driveNodeIds);
    }
}
