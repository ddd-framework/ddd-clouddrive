<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Admin\CloudDrive\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** An offered space by its offer key (`offeredSpaces` of the space list). */
class DriveSpaceOfferOpenRequestDto extends RequestDto
{
    /** @var string The offer's key (e.g. `personal`) */
    #[Parameter(in: Parameter::PATH, required: true)]
    public string $offerKey;
}
