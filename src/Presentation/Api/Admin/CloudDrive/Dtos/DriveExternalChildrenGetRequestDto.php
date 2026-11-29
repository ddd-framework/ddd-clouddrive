<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Admin\CloudDrive\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** One page of a folder of an external drive (folders first, then by name). */
class DriveExternalChildrenGetRequestDto extends RequestDto
{
    /** @var int The drive space of an external drive */
    #[Parameter(in: Parameter::PATH, required: true)]
    public int $driveSpaceId;

    /** @var int|null The folder (an item id of this space); omitted = the root */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?int $parentItemId = null;

    /** @var string|null The `nextCursor` of the previous page */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?string $cursor = null;

    /** @var int|null Entries per page (default 200, at most 1000) */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?int $limit = null;
}
