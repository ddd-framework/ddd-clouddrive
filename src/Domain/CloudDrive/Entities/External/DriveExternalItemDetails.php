<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\External;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * One item of an EXTERNAL space with where it lies: its path of display names and the folders above it. A completed
 * upload that met a file of the same name answers that file and the conflict instead of writing. A completed upload
 * whose malware scan still runs answers the folder (or the file it replaces) with `uploadState` PENDING: nothing is
 * written yet, the upload is kept, and the same completion sent again continues once the scan has ended.
 */
class DriveExternalItemDetails extends ValueObject
{
    /** @var string The upload is kept and its malware scan still runs: send the same completion again */
    public const string UPLOAD_STATE_PENDING = 'PENDING';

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

    /** @var string|null An upload only: PENDING while the malware scan of the bytes still runs (nothing written yet) */
    public ?string $uploadState = null;

    /** @var string|null Why the upload is PENDING: SCAN_PENDING */
    public ?string $reasonCode = null;

    /** @var int|null After how many seconds the client sends the same completion again */
    public ?int $retryAfterSeconds = null;

    public function __construct()
    {
        $this->ancestors = new DriveExternalNodeListItems();
        parent::__construct();
    }
}
