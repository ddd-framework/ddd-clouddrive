<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Admin\CloudDrive\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** Files of our drive (at most 200) copied into one folder of a connected drive, file by file. */
class DriveExternalCopyFromDriveRequestDto extends RequestDto
{
    /** @var int The connected drive (its EXTERNAL space) the files go into */
    #[Parameter(in: Parameter::PATH, required: true)]
    public int $driveSpaceId;

    /** @var int[] The files of our drive (nodes the person may read; folders are skipped) */
    #[Parameter(in: Parameter::BODY, required: true)]
    public array $driveNodeIds = [];

    /** @var int The target folder: an item of the connected drive (its top folder included) */
    #[Parameter(in: Parameter::BODY, required: true)]
    public int $targetParentItemId;
}
