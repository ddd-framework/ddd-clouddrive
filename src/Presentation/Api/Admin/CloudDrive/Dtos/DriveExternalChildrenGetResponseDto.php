<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Admin\CloudDrive\Dtos;

use DDD\Domain\CloudDrive\Entities\External\DriveExternalNodeListItems;
use DDD\Presentation\Base\Dtos\RestResponseDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** One page of a folder of an external drive. */
class DriveExternalChildrenGetResponseDto extends RestResponseDto
{
    /** @var DriveExternalNodeListItems The entries as a file manager draws them */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public DriveExternalNodeListItems $items;

    /** @var string|null Pass as `cursor` for the next page; absent at the end */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public ?string $nextCursor = null;
}
