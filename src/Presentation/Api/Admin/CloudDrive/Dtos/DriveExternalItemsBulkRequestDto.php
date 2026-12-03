<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Admin\CloudDrive\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** One action on several items of a connected drive (at most 200), item by item. */
class DriveExternalItemsBulkRequestDto extends RequestDto
{
    /** @var int The external space */
    #[Parameter(in: Parameter::PATH, required: true)]
    public int $driveSpaceId;

    /** @var int[] The items */
    #[Parameter(in: Parameter::BODY, required: true)]
    public array $driveExternalItemIds = [];

    /** @var int|null Move only: the target folder, an item of the SAME space */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?int $targetParentItemId = null;
}
