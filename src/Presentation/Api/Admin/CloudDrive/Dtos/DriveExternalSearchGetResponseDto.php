<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Admin\CloudDrive\Dtos;

use DDD\Domain\CloudDrive\Entities\External\DriveExternalNodeListItems;
use DDD\Presentation\Base\Dtos\RestResponseDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** The hits of a search inside one external drive space, files first. */
class DriveExternalSearchGetResponseDto extends RestResponseDto
{
    /** @var DriveExternalNodeListItems The hits as a file manager draws them */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public DriveExternalNodeListItems $items;

    /** @var string|null Pass as `continuation` for the next page; absent at the end */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public ?string $nextContinuation = null;

    /** @var string[] The filters this search applies, by the provider's names (`modifiedFrom`, `types`, `minSizeBytes`, `inFolderId`, …) and by the request names they stand for (`kinds`, `changedSince`, `changedUntil`, `inContent`, …) */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public array $supportedSearchFilters = [];

    /** @var string[] The filters of the request that were set but not applied (the provider cannot apply them), by their request names */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public array $unsupportedFilters = [];

    /** @var bool The provider search stopped before the page was full while more may follow (`nextContinuation` goes on) */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public bool $isCut = false;
}
