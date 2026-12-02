<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Uploads;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * The parts of an upload in part number order ({@see \DDD\Domain\CloudDrive\Services\DriveBlobsService::buildPartRanges()})
 *
 * @property DriveUploadPartRange[] $elements
 * @method DriveUploadPartRange[] getElements()
 * @method DriveUploadPartRange|null first()
 */
class DriveUploadPartRanges extends ObjectSet
{
}
