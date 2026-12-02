<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Settings;

use DDD\Domain\Base\Entities\ValueObject;

/** The defaults of one space kind of the drive service (L2 `spaceKinds`): its label (the picker group) and limits */
class DriveSpaceKindSettings extends ValueObject
{
    public string $kind = '';

    public ?string $label = null;

    public ?int $quotaBytes = null;

    public ?int $maxFileSizeBytes = null;

    public ?int $keptVersions = null;

    public ?int $versionRetentionDays = null;

    public ?int $trashRetentionDays = null;

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic($this->kind);
    }
}
