<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Admin\CloudDrive\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** Copies one file of an external drive into a folder of one of the drive's own spaces. */
class DriveExternalCopyToDriveRequestDto extends RequestDto
{
    /** @var int The file of an external drive */
    #[Parameter(in: Parameter::PATH, required: true)]
    public int $driveExternalItemId;

    /** @var int The space the copy goes to (the caller needs the write right on it) */
    #[Parameter(in: Parameter::BODY, required: true)]
    public int $targetDriveSpaceId = 0;

    /** @var int|null The target folder; omitted (and no path) = the space's root */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?int $targetFolderNodeId = null;

    /** @var string|null The target folder as a path in the space, created when missing; ignored beside `targetFolderNodeId` */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?string $targetFolderPath = null;

    /** @var bool|null The person's yes to a copy the flow rule asks the owner's consent for (after `needsOwnerConsent`) */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?bool $hasOwnerConsent = null;
}
