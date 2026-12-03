<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Admin\CloudDrive\Dtos;

use DDD\Domain\CloudDrive\Entities\Trash\DriveTrashAreas;
use DDD\Domain\CloudDrive\Entities\Trash\DriveTrashEntries;
use DDD\Presentation\Base\Dtos\RestResponseDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** The trash over spaces: the entries most recently trashed first, and per space its count and the caller's rights. */
class DriveTrashOverviewGetResponseDto extends RestResponseDto
{
    /** @var DriveTrashEntries Files, folders and versions in the trash, most recently trashed first */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public DriveTrashEntries $entries;

    /** @var DriveTrashAreas Every space asked about (also those with an empty trash) */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public DriveTrashAreas $areas;

    /** @var bool The drive service puts single versions in the trash (version entries can appear) */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public bool $includesVersions = false;

    /** @var string|null The next page (`cursor`); null = the last page */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public ?string $nextCursor = null;

    /**
     * @var bool The caller reads more spaces than one answer covers (the service's `MAX_SPACES`, 500): areas and
     * entries are those of the first spaces by id; narrow with `spaceIds`
     */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public bool $isCut = false;
}
