<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Admin\CloudDrive\Dtos;

use DDD\Domain\CloudDrive\Entities\Uploads\DriveUploadNameChecks;
use DDD\Presentation\Base\Dtos\RestResponseDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** One check per asked name, in the asked order */
class DriveUploadNameChecksResponseDto extends RestResponseDto
{
    /** @var DriveUploadNameChecks Free or taken, the "keep both" name, whether a new version may be written */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public DriveUploadNameChecks $items;
}
