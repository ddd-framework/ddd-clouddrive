<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Admin\CloudDrive\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** One item (file or folder) of an external drive. */
class DriveExternalItemGetRequestDto extends RequestDto
{
    /** @var int The item of an external drive */
    #[Parameter(in: Parameter::PATH, required: true)]
    public int $driveExternalItemId;
}
