<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Admin\CloudDrive\Dtos;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItems;
use DDD\Presentation\Base\Dtos\RestResponseDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** One page of hits over every space of ours the caller reads, files first, each with its `driveSpaceId`. */
class DriveCrossSpaceSearchGetResponseDto extends RestResponseDto
{
    /** @var DriveNodeListItems The hits as a file manager draws them */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public DriveNodeListItems $items;

    /** @var string|null Pass as `continuation` for the next page; absent at the end */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public ?string $nextContinuation = null;

    /** @var string[] The filters this search applies (`kinds`, `changedSince`, `changedUntil`, `minSizeBytes`, `maxSizeBytes`) */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public array $supportedSearchFilters = [];

    /** @var string[] The filters of the request that were set but not applied (`inContent`: the service has no content search) */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public array $unsupportedFilters = [];

    /** @var bool Not every readable space was searched (the caller reads more spaces than one search covers) */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public bool $isCut = false;

    /**
     * @var bool The service searched the files' content (`inContent=true` on a service with the content index): the
     *     items carry `passage`, `page` and `matchedBy`; false = names only, `inContent` is then in `unsupportedFilters`
     */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public bool $isContentSearchAvailable = false;

    /** @var bool The meaning (dense) part of the content search answered; false = words and names only */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public bool $isMeaningSearchAvailable = false;
}
