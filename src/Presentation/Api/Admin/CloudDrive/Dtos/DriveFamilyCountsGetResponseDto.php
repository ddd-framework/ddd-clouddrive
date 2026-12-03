<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Admin\CloudDrive\Dtos;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveFamilyCounts;
use DDD\Presentation\Base\Dtos\RestResponseDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** The file count per family of a list under its filters except `family` / `families`, plus its files and folders */
class DriveFamilyCountsGetResponseDto extends RestResponseDto
{
    /** @var DriveFamilyCounts Every family of `DriveFileFamily::FAMILIES` in that order, count 0 included */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public DriveFamilyCounts $items;

    /** @var int Files of the list (the sum of `items`) */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public int $fileCount = 0;

    /** @var int Folders of the list */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public int $folderCount = 0;
}
