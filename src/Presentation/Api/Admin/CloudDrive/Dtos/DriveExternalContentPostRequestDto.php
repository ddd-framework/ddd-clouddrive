<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Admin\CloudDrive\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** A short-lived content URL of an item of an external drive. */
class DriveExternalContentPostRequestDto extends RequestDto
{
    /** @var int The item of an external drive */
    #[Parameter(in: Parameter::PATH, required: true)]
    public int $driveExternalItemId;

    /** @var string|null DOWNLOAD (default) or INLINE */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?string $purpose = null;
}
