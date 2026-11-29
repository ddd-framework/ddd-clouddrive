<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Admin\CloudDrive\Dtos;

use DDD\Domain\CloudDrive\Entities\External\DriveExternalSpaceListItem;
use DDD\Presentation\Base\Dtos\RestResponseDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** One external drive space with the facts of its connection and root. */
class DriveExternalSpaceGetResponseDto extends RestResponseDto
{
    /** @var DriveExternalSpaceListItem The space */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public DriveExternalSpaceListItem $item;
}
