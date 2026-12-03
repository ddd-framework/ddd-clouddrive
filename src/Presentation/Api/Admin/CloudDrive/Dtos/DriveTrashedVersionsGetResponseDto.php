<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Admin\CloudDrive\Dtos;

use DDD\Domain\CloudDrive\Entities\Versions\DriveTrashedVersions;
use DDD\Presentation\Base\Dtos\RestResponseDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** One page of the versions a space holds in its trash on their own, most recently trashed first. */
class DriveTrashedVersionsGetResponseDto extends RestResponseDto
{
    /** @var DriveTrashedVersions The trashed versions */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public DriveTrashedVersions $items;

    /** @var string|null The cursor of the next page; null on the last one */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public ?string $nextCursor = null;
}
