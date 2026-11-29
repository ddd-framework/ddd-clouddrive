<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Admin\CloudDrive\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** A new folder in an external drive. */
class DriveExternalFolderCreateRequestDto extends RequestDto
{
    /** @var int The drive space of an external drive */
    #[Parameter(in: Parameter::PATH, required: true)]
    public int $driveSpaceId;

    /** @var int|null The parent folder (an item id of this space); omitted = the root */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?int $parentItemId = null;

    /** @var string The folder name (no slash) */
    #[Parameter(in: Parameter::BODY, required: true)]
    public string $name = '';
}
