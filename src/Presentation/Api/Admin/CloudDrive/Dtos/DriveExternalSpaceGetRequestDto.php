<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Admin\CloudDrive\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** One external drive space. */
class DriveExternalSpaceGetRequestDto extends RequestDto
{
    /** @var int The drive space of an external drive */
    #[Parameter(in: Parameter::PATH, required: true)]
    public int $driveSpaceId;
}
