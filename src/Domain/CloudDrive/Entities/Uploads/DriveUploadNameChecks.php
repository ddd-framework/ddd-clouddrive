<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Uploads;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * The name checks of one batch of uploads into one folder, in the order of the asked names (each name once)
 *
 * @property DriveUploadNameCheck[] $elements
 * @method DriveUploadNameCheck[] getElements()
 * @method DriveUploadNameCheck|null getByUniqueKey(string $uniqueKey)
 */
class DriveUploadNameChecks extends ObjectSet
{
}
