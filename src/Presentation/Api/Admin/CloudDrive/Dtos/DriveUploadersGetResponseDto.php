<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Admin\CloudDrive\Dtos;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveUploaders;
use DDD\Presentation\Base\Dtos\RestResponseDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** The creators by name (unnamed last), at most 500 (`isTruncated`) */
class DriveUploadersGetResponseDto extends RestResponseDto
{
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public DriveUploaders $items;

    /** @var bool More creators than one answer holds */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public bool $isTruncated = false;
}
