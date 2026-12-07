<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Admin\CloudDrive\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/**
 * One page of a folder (folders first, then files, by name), or with filters, another order or `recursive` one page
 * of the matching nodes (then `nextCursor` is an offset cursor).
 */
class DriveChildrenGetRequestDto extends RequestDto
{
    /** @var int The drive space */
    #[Parameter(in: Parameter::PATH, required: true)]
    public int $driveSpaceId;

    /** @var int|null The folder; omitted = the root */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?int $folderNodeId = null;

    /** @var string|null The `nextCursor` of the previous page */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?string $cursor = null;

    /** @var int|null Entries per page (default 100, at most 1000) */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?int $limit = null;

    /** @var bool|null System folders (`work/`, `.agent/`): true shows them, false or not given hides them (always sent to the service) */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?bool $includeSystem = null;

    /** @var bool|null Every node below `folderNodeId` (its subtree), without `folderNodeId` the whole space (for search and filters) */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?bool $recursive = null;

    /** @var string|null Words of the name (case and accents do not matter) */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?string $query = null;

    /** @var string|null Files of one family: PDF, SPREADSHEET, DOCUMENT, PRESENTATION, CODE, TEXT, IMAGE, VECTOR, VIDEO, ARCHIVE, OTHER */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?string $family = null;

    /** @var string|null Created on or after this day (`Y-m-d`) */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?string $createdFrom = null;

    /** @var string|null Created on or before this day (`Y-m-d`) */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?string $createdTo = null;

    /** @var bool|null Only what the caller created (uploaded) */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?bool $createdByMe = null;

    /** @var string|null `name` (default, natural order), `created`, `updated`, `size`, `kind`, `extension`, `status` or `uploader`; folders always come first */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?string $orderBy = null;

    /** @var string|null `asc` (default) or `desc` */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?string $orderDirection = null;

    /** @var string|null Files of any of these families, comma-separated: PDF, SPREADSHEET, DOCUMENT, PRESENTATION, CODE, TEXT, IMAGE, VECTOR, VIDEO, ARCHIVE, OTHER (adds to `family`) */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?string $families = null;

    /** @var string|null Changed (never changed: created) on or after this day (`Y-m-d`) */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?string $updatedFrom = null;

    /** @var string|null Changed (never changed: created) on or before this day (`Y-m-d`) */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?string $updatedTo = null;

    /** @var string|null Only what this principal created: a `principalKey` of the uploaders route (e.g. `account:7`) */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?string $uploadedBy = null;

    /** @var string|null `orderBy=uploader`: the creators in this order (comma-separated principal keys); the host's controller sets it from the names, a browser need not send it */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?string $uploaderOrder = null;

    /**
     * @var string|null Only files of these node origins, one or a comma list: UPLOAD, AGENT, COPY, IMPORT, MIGRATED (an
     *     unknown value answers 400; a service before 0.4.0 ignores it); a recursive list then leaves folders out, a folder
     *     listing keeps its folders. The list then carries no `approximateTotalCount`
     */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?string $origin = null;

    /** @var string|null Only these files and folders, comma-separated node ids (at most 500): e.g. the ones an application linked to something */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?string $driveNodeIds = null;
}
