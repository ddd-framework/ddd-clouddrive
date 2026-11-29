<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Versions;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * Copy origins of several files, by node id.
 *
 * @property DriveFileCopyOrigin[] $elements
 * @method DriveFileCopyOrigin|null getByUniqueKey(string $uniqueKey)
 * @method DriveFileCopyOrigin[] getElements()
 */
class DriveFileCopyOrigins extends ObjectSet
{
    public function findByDriveNodeId(int $driveNodeId): ?DriveFileCopyOrigin
    {
        return $this->getByUniqueKey(DriveFileCopyOrigin::class . '_' . $driveNodeId);
    }
}
