<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Admin\CloudDrive\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** Files and folders of a space as one ZIP download (folders with everything below them). */
class DriveArchiveCreateRequestDto extends RequestDto
{
    /** @var int The drive space */
    #[Parameter(in: Parameter::PATH, required: true)]
    public int $driveSpaceId;

    /** @var int[] The selected files and folders (at most 500) */
    #[Parameter(in: Parameter::BODY, required: true)]
    public array $driveNodeIds = [];

    /** @var string|null The ZIP's name (`.zip` is added); default: the one selected item's name, else the space's title */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?string $fileName = null;

    /** @var bool|null System folders (`work/`, `.agent/`): true shows them, false or not given hides them (always sent to the service) */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?bool $includeSystem = null;
}
