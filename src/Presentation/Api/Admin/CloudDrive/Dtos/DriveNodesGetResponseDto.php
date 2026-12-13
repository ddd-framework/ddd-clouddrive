<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Admin\CloudDrive\Dtos;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItems;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodes;
use DDD\Presentation\Base\Dtos\RestResponseDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** Files and folders, and the cursor of the next page. */
class DriveNodesGetResponseDto extends RestResponseDto
{
    /** @var DriveNodes The files and folders */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public DriveNodes $driveNodes;

    /** @var DriveNodeListItems|null The same nodes as a file manager draws them (family, scan status, names, thumbnails) */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public ?DriveNodeListItems $items = null;

    /** @var string|null Pass it as `cursor` for the next page */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public ?string $nextCursor = null;

    /** @var int|null About how many entries the whole list has (from counters, for "about N"); null for a filtered list */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public ?int $approximateTotalCount = null;

    /** @var string[] The filters this list takes (set by the search) */
    public array $supportedSearchFilters = [];

    /** @var string|null The search's next page (the same value as `nextCursor`), pass as `continuation` */
    public ?string $nextContinuation = null;

    /** @var string[] The search's filters that were set but not applied (`inContent`: the service has no content search) */
    public array $unsupportedFilters = [];

    /** @var bool The search stopped before covering everything it should (always false for one space of ours) */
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

    /**
     * @var bool The service skipped the meaning (dense) part of this content search (e.g. past its deadline for the
     *     query's embedding): the items were found by words and names only; false when it searched by meaning, did not
     *     search the content, or is older and does not send the flag
     */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public bool $meaningSkipped = false;

    /**
     * @var string|null Why the meaning part was skipped ({@see \DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchResult::MEANING_SKIPPED_REASON_DEADLINE},
     *     `EMBEDDER_UNAVAILABLE`); null when it was not skipped or the service does not send a reason
     */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public ?string $meaningSkippedReason = null;
}
