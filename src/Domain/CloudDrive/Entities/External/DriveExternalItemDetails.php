<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\External;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * One item of an EXTERNAL space with where it lies: its path of display names and the folders above it. A completed
 * upload that met a file of the same name answers that file and the conflict instead of writing.
 */
class DriveExternalItemDetails extends ValueObject
{
    public DriveExternalNodeListItem $item;

    /** @var string The display names from the root, `/` for the root itself */
    public string $path = '/';

    /** @var string|null The path the agent reads the item under: `drivespaces/<mount>/<filesystem names below the root>` (null when the space has no mount name) */
    public ?string $agentPath = null;

    /** @var DriveExternalNodeListItems The folders above it, the root first and its own folder last */
    public DriveExternalNodeListItems $ancestors;

    /** @var bool|null Nothing was written: a file of that name exists (or changed since the revision the caller saw) */
    public ?bool $isConflict = null;

    public ?string $conflictReason = null;

    public function __construct()
    {
        $this->ancestors = new DriveExternalNodeListItems();
        parent::__construct();
    }
}
