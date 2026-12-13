<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Admin\CloudDrive\Dtos;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchRequest;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** A search of the provider inside one external drive space. */
class DriveExternalSearchGetRequestDto extends RequestDto
{
    /** @var int The drive space of an external drive */
    #[Parameter(in: Parameter::PATH, required: true)]
    public int $driveSpaceId;

    /** @var string The words to search for; empty with at least one filter */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public string $query = '';

    /** @var string|null The `nextContinuation` of the previous page */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?string $continuation = null;

    /** @var int|null Hits per page (default 50, at most 100) */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?int $limit = null;

    /** @var string|null Changed on or after this day (Y-m-d) */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?string $modifiedFrom = null;

    /** @var string|null Changed on or before this day (Y-m-d) */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?string $modifiedTo = null;

    /** @var string|null Created on or after this day (Y-m-d) */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?string $createdFrom = null;

    /** @var string|null Created on or before this day (Y-m-d) */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?string $createdTo = null;

    /** @var string|null Comma list of FOLDER, PDF, DOCUMENT, SPREADSHEET, PRESENTATION, IMAGE, TEXT, GOOGLE_DOC, GOOGLE_SHEET, GOOGLE_SLIDES */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?string $types = null;

    /** @var int|null At least this many bytes (a native document has none and is left out) */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?int $minSizeBytes = null;

    /** @var int|null At most this many bytes */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?int $maxSizeBytes = null;

    /** @var int|null A folder of this space (its item id as the lists name it): the search stays below it */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?int $inFolderId = null;

    /** @var string|null Comma list of FILE, FOLDER, PDF, DOCUMENT, SPREADSHEET, PRESENTATION, IMAGE, TEXT, GOOGLE_DOC, GOOGLE_SHEET, GOOGLE_SLIDES (wins over `types`) */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?string $kinds = null;

    /**
     * @var string|null Families as on our own spaces (comma list): those that are kinds (PDF, DOCUMENT, SPREADSHEET,
     *     PRESENTATION, IMAGE, TEXT) are applied as kinds, the others are answered in `unsupportedFilters`
     */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?string $families = null;

    /** @var string|null Changed on or after this day (`Y-m-d`; wins over `modifiedFrom`) */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?string $changedSince = null;

    /** @var string|null Changed on or before this day (`Y-m-d`; wins over `modifiedTo`) */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?string $changedUntil = null;

    /** @var bool|null true = name and content (the provider's search), false = hits whose name holds the words; absent = the provider's way (name and content) */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?bool $inContent = null;

    /**
     * The request in the one shape of every search; the older names (`types`, `modifiedFrom`, `modifiedTo`) stand in
     * for the new ones when those are absent (a `types` value that is no kind, e.g. SHARED_DRIVE, stays in `types`).
     *
     * @throws BadRequestException
     */
    public function buildSearchRequest(): DriveSearchRequest
    {
        $driveSearchRequest = new DriveSearchRequest();
        $driveSearchRequest->query = $this->query;
        $driveSearchRequest->kinds = DriveSearchRequest::parseKinds($this->kinds ?? implode(',', array_values(array_intersect($this->getTypeNames(), DriveSearchRequest::KINDS))));
        $families = DriveSearchRequest::parseFamilies($this->families);
        // a family that is a kind is the provider's kind; the others no provider knows
        $driveSearchRequest->kinds = array_values(array_unique([...$driveSearchRequest->kinds, ...array_intersect($families, DriveSearchRequest::KINDS)]));
        $driveSearchRequest->families = array_values(array_diff($families, DriveSearchRequest::KINDS));
        $driveSearchRequest->changedSince = DriveSearchRequest::parseDay($this->changedSince ?? $this->modifiedFrom, $this->changedSince !== null ? 'changedSince' : 'modifiedFrom');
        $driveSearchRequest->changedUntil = DriveSearchRequest::parseDay($this->changedUntil ?? $this->modifiedTo, $this->changedUntil !== null ? 'changedUntil' : 'modifiedTo');
        $driveSearchRequest->minSizeBytes = $this->minSizeBytes;
        $driveSearchRequest->maxSizeBytes = $this->maxSizeBytes;
        $driveSearchRequest->inContent = $this->inContent;
        $driveSearchRequest->continuation = $this->continuation;
        $driveSearchRequest->limit = $this->limit;
        return $driveSearchRequest;
    }

    /**
     * Refuses a search without words and without any filter of this route
     *
     * @throws BadRequestException
     */
    public function requireWordsOrFilter(): void
    {
        $filterValues = [$this->modifiedFrom, $this->modifiedTo, $this->createdFrom, $this->createdTo, $this->types, $this->minSizeBytes, $this->maxSizeBytes, $this->inFolderId, $this->kinds, $this->families, $this->changedSince, $this->changedUntil];
        if (trim($this->query) === '' && array_filter($filterValues, static fn (mixed $value): bool => $value !== null && $value !== '') === []) {
            throw new BadRequestException(DriveSearchRequest::WORDS_OR_FILTER_REQUIRED_MESSAGE);
        }
    }

    /** @return string[] the types of `types` that are no kind of {@see DriveSearchRequest::KINDS} (SHARED_DRIVE), kept as provider types */
    public function getProviderOnlyTypeNames(): array
    {
        return $this->kinds !== null ? [] : array_values(array_diff($this->getTypeNames(), DriveSearchRequest::KINDS));
    }

    /** @return string[] the types of `types`, upper case, each once */
    public function getTypeNames(): array
    {
        $typeNames = [];
        foreach (explode(',', (string)$this->types) as $typeName) {
            $typeName = strtoupper(trim($typeName));
            if ($typeName !== '') {
                $typeNames[] = $typeName;
            }
        }
        return array_values(array_unique($typeNames));
    }
}

