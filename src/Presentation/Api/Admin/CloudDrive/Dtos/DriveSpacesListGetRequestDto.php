<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Admin\CloudDrive\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** The space list (`spaces/list`). */
class DriveSpacesListGetRequestDto extends RequestDto
{
    /**
     * @var bool|null Also the spaces the host hides in a list (e.g. the scratch spaces of eval runs); honoured only for a
     * caller the host lets see them ({@see \DDD\Domain\CloudDrive\Services\DriveSpacesService::mayListHiddenSpaces()})
     */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?bool $includeHiddenSpaces = null;
}
