<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Admin\CloudDrive\Dtos;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchRequest;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** Files and folders whose name contains the query (case and accents do not matter). */
class DriveSearchGetRequestDto extends RequestDto
{
    use DriveSearchUnderstandingDtoTrait;

    /** @var int The drive space */
    #[Parameter(in: Parameter::PATH, required: true)]
    public int $driveSpaceId;

    /** @var string Words of the name (case and accents do not matter); empty with at least one filter */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public string $query = '';

    /** @var int|null The most hits (default 50, at most 200) */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?int $limit = null;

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

    /** @var string|null The `nextCursor` of the previous page (only with filters or an order) */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?string $cursor = null;

    /** @var string|null Only these files and folders, comma-separated node ids (at most 500): e.g. the ones an application linked to something */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?string $driveNodeIds = null;

    /** @var string|null Changed on or after this day (`Y-m-d`) */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?string $modifiedFrom = null;

    /** @var string|null Changed on or before this day (`Y-m-d`) */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?string $modifiedTo = null;

    /** @var int|null Files of at least this many bytes */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?int $minSizeBytes = null;

    /** @var int|null Files of at most this many bytes */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?int $maxSizeBytes = null;

    /** @var int|null Only what lies anywhere below this folder (a node id) */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?int $inFolderId = null;

    /** @var string|null Comma list of FILE, FOLDER, PDF, DOCUMENT, SPREADSHEET, PRESENTATION, IMAGE, TEXT, GOOGLE_DOC, GOOGLE_SHEET, GOOGLE_SLIDES (a node of one of them; wins over `family`) */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?string $kinds = null;

    /** @var string|null Changed on or after this day (`Y-m-d`; wins over `modifiedFrom`) */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?string $changedSince = null;

    /** @var string|null Changed on or before this day (`Y-m-d`; wins over `modifiedTo`) */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?string $changedUntil = null;

    /**
     * @var bool|null Also search the content (words and meaning) where the drive service has its content index; a
     *     service without it answers `true` in `unsupportedFilters` and searches the names
     */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?bool $inContent = null;

    /** @var bool|null System nodes (`work/`, `.agent/`): true shows them (a service before 0.5.0 never does), false or not given hides them */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?bool $includeSystem = null;

    /** @var bool|null A content search also answers its hits below the quality cut (after the others, `isBelowCut`); default false */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?bool $includeBelowCut = null;

    /** @var string|null The `nextContinuation` (or `nextCursor`) of the previous page (wins over `cursor`) */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?string $continuation = null;

    /**
     * Refuses a search without words and without any filter of this route (a filter-only search lists every match,
     * newest change first)
     *
     * @throws BadRequestException
     */
    public function requireWordsOrFilter(): void
    {
        $filterValues = [$this->family, $this->families, $this->createdFrom, $this->createdTo, $this->createdByMe, $this->updatedFrom, $this->updatedTo, $this->uploadedBy,
            $this->origin, $this->driveNodeIds, $this->modifiedFrom, $this->modifiedTo, $this->minSizeBytes, $this->maxSizeBytes, $this->kinds, $this->changedSince, $this->changedUntil, $this->unreadable];
        if (trim($this->query) === '' && array_filter($filterValues, static fn (mixed $value): bool => $value !== null && $value !== '' && $value !== false) === []) {
            throw new BadRequestException(DriveSearchRequest::WORDS_OR_FILTER_REQUIRED_MESSAGE);
        }
    }

    /**
     * The request in the one shape of every search; the older names (`modifiedFrom`, `modifiedTo`) stand in for the
     * new ones when those are absent.
     *
     * @throws BadRequestException
     */
    public function buildSearchRequest(): DriveSearchRequest
    {
        $driveSearchRequest = new DriveSearchRequest();
        $driveSearchRequest->query = $this->query;
        $driveSearchRequest->kinds = DriveSearchRequest::parseKinds($this->kinds);
        $driveSearchRequest->families = DriveSearchRequest::parseFamilies($this->family, $this->families);
        $driveSearchRequest->changedSince = DriveSearchRequest::parseDay($this->changedSince ?? $this->modifiedFrom, $this->changedSince !== null ? 'changedSince' : 'modifiedFrom');
        $driveSearchRequest->changedUntil = DriveSearchRequest::parseDay($this->changedUntil ?? $this->modifiedTo, $this->changedUntil !== null ? 'changedUntil' : 'modifiedTo');
        $driveSearchRequest->minSizeBytes = $this->minSizeBytes;
        $driveSearchRequest->maxSizeBytes = $this->maxSizeBytes;
        $driveSearchRequest->inContent = $this->inContent;
        $driveSearchRequest->continuation = $this->continuation ?? $this->cursor;
        $driveSearchRequest->limit = $this->limit;
        $driveSearchRequest->includeSystem = $this->includeSystem ?? false;
        $driveSearchRequest->includeBelowCut = $this->includeBelowCut ?? false;
        $this->applySearchUnderstandingTo($driveSearchRequest);
        return $driveSearchRequest;
    }
}
