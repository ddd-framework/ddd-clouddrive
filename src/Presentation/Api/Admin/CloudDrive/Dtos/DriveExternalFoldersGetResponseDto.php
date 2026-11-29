<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Admin\CloudDrive\Dtos;

use DDD\Domain\CloudDrive\Entities\External\DriveExternalNodeListItems;
use DDD\Presentation\Base\Dtos\RestResponseDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** Every folder of an external drive that is known so far, flat (a folder tree in one call). */
class DriveExternalFoldersGetResponseDto extends RestResponseDto
{
    /** @var DriveExternalNodeListItems The folders, the root included (it has no `parentNodeId`) */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public DriveExternalNodeListItems $items;

    /** @var bool More folders are known than one call answers */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public bool $isTruncated = false;
}
