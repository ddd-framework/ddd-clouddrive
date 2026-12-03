<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Nodes;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * One creator of the live files and folders of a space or folder (drive service C18), for the uploader filter of a
 * file list: the principal key the filter takes (`uploadedBy`), the host's display name and the counts. The service
 * answers `name` null; {@see \DDD\Domain\CloudDrive\Services\DriveActorNamesService} fills it.
 */
class DriveUploader extends ValueObject
{
    /** @var string|null The principal key (`account:<id>`, `system:<job>`); null for the SHARED audience (names only) */
    public ?string $principalKey = null;

    /**
     * @var string|null The display name the audience sees; for an account whose name no longer resolves the label of
     * {@see \DDD\Domain\CloudDrive\Services\DriveNodesService::buildDeletedUploaderLabel()} ("Deleted account"); null
     * for a system job
     */
    public ?string $name = null;

    /** @var bool The principal is an account whose name no longer resolves (deleted): `name` is the fallback label */
    public bool $isDeletedAccount = false;

    /** @var int Live files and folders this principal created in the scope */
    public int $nodeCount = 0;

    /** @var int Of them files */
    public int $fileCount = 0;

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic((string)$this->principalKey);
    }
}
