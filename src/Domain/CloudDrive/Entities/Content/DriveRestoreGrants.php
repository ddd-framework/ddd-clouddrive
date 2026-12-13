<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Content;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * I14B: the restore grants of several blobs of one working copy, one per blob
 * ({@see \DDD\Domain\CloudDrive\Services\DriveContentGrantsService::createWorkspaceRestoreGrants()})
 *
 * @property DriveRestoreGrant[] $elements
 * @method DriveRestoreGrant[] getElements()
 * @method DriveRestoreGrant|null getByUniqueKey(string $uniqueKey)
 */
class DriveRestoreGrants extends ObjectSet
{
    /** The grant of a blob; null when the service refused it */
    public function findByDriveBlobId(int $driveBlobId): ?DriveRestoreGrant
    {
        return $this->getByUniqueKey(DriveRestoreGrant::uniqueKeyStatic((string)$driveBlobId));
    }
}
