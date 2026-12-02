<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Settings;

use DDD\Domain\Base\Entities\ValueObject;

/** One system folder of the drive service (L2 `systemFolders`, e.g. `work`): its name and the expiry of its files */
class DriveSystemFolderSettings extends ValueObject
{
    public string $name = '';

    public ?int $expiryDays = null;

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic($this->name);
    }
}
