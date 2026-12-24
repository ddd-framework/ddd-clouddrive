<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Admin\CloudDrive\Dtos;

use DDD\Domain\CloudDrive\Entities\External\DriveExternalNodeListItem;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalNodeListItems;
use DDD\Presentation\Base\Dtos\RestResponseDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** One item of an external drive with its path; the answer of every write too. */
class DriveExternalItemGetResponseDto extends RestResponseDto
{
    /** @var DriveExternalNodeListItem The file or folder as a file manager draws it */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public DriveExternalNodeListItem $item;

    /** @var string The display names from the root (`/Reports/2026/Plan`); `/` for the root */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public string $path;

    /** @var DriveExternalNodeListItems The folders above it, the root first and its own folder last */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public DriveExternalNodeListItems $ancestors;

    /** @var bool|null An upload only: true when nothing was written because a file of that name exists or changed */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public ?bool $isConflict = null;

    /** @var string|null Why the upload is a conflict, in plain words */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public ?string $conflictReason = null;

    /**
     * @var string|null An upload only: PENDING while the malware scan of the bytes still runs. Nothing is written yet,
     *      the upload is kept; `item` is the folder (or the file it replaces). Send the same completion again after
     *      `retryAfterSeconds`
     */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public ?string $uploadState = null;

    /** @var string|null Why the upload is PENDING: SCAN_PENDING */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public ?string $reasonCode = null;

    /** @var int|null After how many seconds the same completion is sent again */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public ?int $retryAfterSeconds = null;
}
