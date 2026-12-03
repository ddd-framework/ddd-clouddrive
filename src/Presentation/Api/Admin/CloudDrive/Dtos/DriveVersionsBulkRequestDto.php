<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Admin\CloudDrive\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** One action on several trashed versions of a space (at most 200): delete them for good. */
class DriveVersionsBulkRequestDto extends RequestDto
{
    /** @var int The drive space */
    #[Parameter(in: Parameter::PATH, required: true)]
    public int $driveSpaceId;

    /** @var int[] The versions */
    #[Parameter(in: Parameter::BODY, required: true)]
    public array $driveFileVersionIds = [];
}
