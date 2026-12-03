<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Admin\CloudDrive\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** The names of a batch of uploads into one folder, checked before any byte is sent */
class DriveUploadNameCheckRequestDto extends RequestDto
{
    /** @var int The drive space */
    #[Parameter(in: Parameter::PATH, required: true)]
    public int $driveSpaceId;

    /** @var int|null The target folder; null = the space's root */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?int $folderNodeId = null;

    /** @var string[] The file names (1 to 100; a name given twice is checked once) */
    #[Parameter(in: Parameter::BODY, required: true)]
    public array $names = [];
}
