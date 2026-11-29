<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Admin\CloudDrive\Dtos;

use DDD\Domain\CloudDrive\Entities\External\DriveExternalConnectionListItems;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalSpaceListItems;
use DDD\Presentation\Base\Dtos\RestResponseDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** The external drive spaces the signed-in account reaches through its drive connections. */
class DriveExternalSpacesGetResponseDto extends RestResponseDto
{
    /** @var DriveExternalSpaceListItems The spaces as a picker draws them, each with the facts of its connection and root */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public DriveExternalSpaceListItems $items;

    /** @var DriveExternalConnectionListItems Every drive connection the account reaches, also one without a released root, with its state and its number of places */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public DriveExternalConnectionListItems $connections;
}
