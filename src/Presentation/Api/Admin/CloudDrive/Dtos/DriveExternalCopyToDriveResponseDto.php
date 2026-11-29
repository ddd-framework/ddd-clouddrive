<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Admin\CloudDrive\Dtos;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItem;
use DDD\Presentation\Base\Dtos\RestResponseDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/**
 * The copy of an external drive's file in one of the drive's own spaces; or, when the flow rule asks for the owner's
 * consent first, `needsOwnerConsent` with the reason and no node.
 */
class DriveExternalCopyToDriveResponseDto extends RestResponseDto
{
    /** @var DriveNode|null The file in the drive's own space */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public ?DriveNode $driveNode = null;

    /** @var DriveNodeListItem|null The file as a file manager draws it */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public ?DriveNodeListItem $item = null;

    /** @var string|null Its path in the space */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public ?string $path = null;

    /** @var bool The same bytes were there already: no new version */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public bool $isUnchanged = false;

    /** @var bool Nothing was copied: the target is seen by more people; ask the person, then send `hasOwnerConsent` */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public bool $needsOwnerConsent = false;

    /** @var string|null Why nothing was copied (with `needsOwnerConsent`) */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public ?string $refusalReason = null;
}
