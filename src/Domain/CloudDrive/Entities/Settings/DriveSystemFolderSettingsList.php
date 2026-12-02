<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Settings;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * @property DriveSystemFolderSettings[] $elements
 * @method DriveSystemFolderSettings[] getElements()
 */
class DriveSystemFolderSettingsList extends ObjectSet
{
    /** @return string[] */
    public function getNames(): array
    {
        return array_values(array_map(static fn(DriveSystemFolderSettings $driveSystemFolderSettings): string => $driveSystemFolderSettings->name, $this->getElements()));
    }
}
