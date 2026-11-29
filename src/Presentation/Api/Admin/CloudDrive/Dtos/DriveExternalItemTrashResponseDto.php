<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Admin\CloudDrive\Dtos;

use DDD\Presentation\Base\Dtos\RestResponseDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** An item of an external drive went to the provider's trash. */
class DriveExternalItemTrashResponseDto extends RestResponseDto
{
    /** @var int The item that was trashed (it left the lists) */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public int $trashedItemId = 0;

    /** @var int|null The folder it lay in */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public ?int $parentNodeId = null;
}
