<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Settings;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * @property DriveSpaceKindSettings[] $elements
 * @method DriveSpaceKindSettings[] getElements()
 */
class DriveSpaceKindSettingsList extends ObjectSet
{
    public function findByKind(string $kind): ?DriveSpaceKindSettings
    {
        foreach ($this->getElements() as $driveSpaceKindSettings) {
            if ($driveSpaceKindSettings->kind === $kind) {
                return $driveSpaceKindSettings;
            }
        }
        return null;
    }
}
