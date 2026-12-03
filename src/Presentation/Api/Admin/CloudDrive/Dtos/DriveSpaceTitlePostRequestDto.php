<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Admin\CloudDrive\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** The new name of a drive space whose name no record sets (a library, a free space): `POST …/spaces/{driveSpaceId}/title`. */
class DriveSpaceTitlePostRequestDto extends RequestDto
{
    /** @var int The drive space */
    #[Parameter(in: Parameter::PATH, required: true)]
    public int $driveSpaceId;

    /** @var string The new name, 1 to 120 characters (spaces at both ends are dropped, inner runs of white space become one) */
    #[Parameter(in: Parameter::BODY, required: true)]
    public string $title;
}
