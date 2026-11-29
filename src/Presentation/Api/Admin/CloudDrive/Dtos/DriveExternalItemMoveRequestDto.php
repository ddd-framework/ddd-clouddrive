<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Admin\CloudDrive\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** Renames and/or moves an item inside its own external drive. */
class DriveExternalItemMoveRequestDto extends RequestDto
{
    /** @var int The item of an external drive */
    #[Parameter(in: Parameter::PATH, required: true)]
    public int $driveExternalItemId;

    /** @var int|null The new folder: an item id of the SAME space */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?int $targetParentItemId = null;

    /** @var string|null The new name */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?string $name = null;
}
