<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Settings;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * One system folder of the drive service (L2 `systemFolders`, e.g. `work`): its name, the expiry of its files and
 * whether they are malware-scanned
 */
class DriveSystemFolderSettings extends ValueObject
{
    public string $name = '';

    public ?int $expiryDays = null;

    /**
     * @var bool|null Whether files below the folder go through the malware scan (`.agent`) or are released unscanned
     *     (`work`); null from a service before 0.5.0, which does not name it
     *     ({@see \DDD\Domain\CloudDrive\Services\DriveServiceSettingsService::getUnscannedSystemFolderNames()})
     */
    public ?bool $scan = null;

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic($this->name);
    }
}
