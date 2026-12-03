<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Admin\CloudDrive\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** Items of a connected drive as one ZIP download (folders with everything below them; Google Docs as PDF). */
class DriveExternalArchiveCreateRequestDto extends RequestDto
{
    /** @var int The external space */
    #[Parameter(in: Parameter::PATH, required: true)]
    public int $driveSpaceId;

    /** @var int[] The selected items (at most 200) */
    #[Parameter(in: Parameter::BODY, required: true)]
    public array $driveExternalItemIds = [];

    /** @var string|null The ZIP's name (`.zip` is added) */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?string $fileName = null;
}
