<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Versions;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Infrastructure\Base\DateTime\DateTime;

/**
 * An older version of a live file in the trash on its own, as a trash list draws it: the file it belongs to (its name
 * and path: the version's original place), its number and date, who put it in the trash and when, and when the
 * maintenance deletes it for good. Restoring it puts it back into the file's history, never as the current version.
 */
class DriveTrashedVersion extends ValueObject
{
    /** @var int The version */
    public int $id = 0;

    public int $driveSpaceId = 0;

    /** @var int The file the version belongs to */
    public int $driveNodeId = 0;

    public int $versionNumber = 0;

    public ?int $sizeBytes = null;

    public ?string $contentType = null;

    /** @var string|null The file's name */
    public ?string $fileName = null;

    /** @var string|null The file's path in its space (`Reports/Q3.pdf`): where the version is restored to */
    public ?string $filePath = null;

    /** @var DateTime|null When the version was written */
    public ?DateTime $versionCreatedAt = null;

    public ?DateTime $trashedAt = null;

    /** @var string|null Who put it in the trash (principal key; removed for a SHARED audience) */
    public ?string $trashedByPrincipalKey = null;

    /** @var string|null That person as the audience sees them */
    public ?string $trashedByName = null;

    /** @var DateTime|null When the maintenance deletes it for good (the space's trash retention) */
    public ?DateTime $purgeAfter = null;

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic((string)$this->id);
    }
}
