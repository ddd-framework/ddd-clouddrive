<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Admin\CloudDrive\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** Who created the live files and folders of a space, of a folder's children or (with `recursive`) of a folder's subtree */
class DriveUploadersGetRequestDto extends RequestDto
{
    /** @var int The drive space */
    #[Parameter(in: Parameter::PATH, required: true)]
    public int $driveSpaceId;

    /** @var int|null The folder; omitted = the whole space */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?int $folderNodeId = null;

    /** @var bool|null With a folder: the folder and everything below it, not only its children */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?bool $recursive = null;

    /** @var bool|null System folders (`work/`, `.agent/`): true shows them, false or not given hides them (always sent to the service) */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?bool $includeSystem = null;
}
