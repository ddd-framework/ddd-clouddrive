<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Admin\CloudDrive\Dtos;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchRequest;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** A search over every space of ours the caller reads, in the one request shape of every drive search. */
class DriveCrossSpaceSearchGetRequestDto extends RequestDto
{
    use DriveSearchUnderstandingDtoTrait;

    /** @var string Words of the name (case and accents do not matter); empty with at least one filter */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public string $query = '';

    /** @var string|null Comma list of FILE, FOLDER, PDF, DOCUMENT, SPREADSHEET, PRESENTATION, IMAGE, TEXT, GOOGLE_DOC, GOOGLE_SHEET, GOOGLE_SLIDES */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?string $kinds = null;

    /**
     * @var string|null Files of any of these families, comma-separated: PDF, SPREADSHEET, DOCUMENT, PRESENTATION, CODE,
     *     TEXT, IMAGE, VECTOR, VIDEO, AUDIO, ARCHIVE, OTHER (the name every search route takes, as on one space)
     */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?string $families = null;

    /** @var string|null One family (adds to `families`) */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?string $family = null;

    /** @var string|null Changed on or after this day (`Y-m-d`) */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?string $changedSince = null;

    /** @var string|null Changed on or before this day (`Y-m-d`) */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?string $changedUntil = null;

    /** @var string|null Created on or after this day (`Y-m-d`); a drive service before the created range in its search ignores it */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?string $createdFrom = null;

    /** @var string|null Created on or before this day (`Y-m-d`) */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?string $createdTo = null;

    /** @var string|null Only what this principal created (uploaded): a `principalKey` of the uploaders route (e.g. `account:7`) */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?string $uploadedBy = null;

    /** @var bool|null Only what the caller created (uploaded) */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?bool $createdByMe = null;

    /** @var string|null Only files of these node origins, one or a comma list: UPLOAD, AGENT, COPY, IMPORT, MIGRATED (an unknown value answers 400); folders are then left out */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?string $origin = null;

    /** @var int|null Files of at least this many bytes */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?int $minSizeBytes = null;

    /** @var int|null Files of at most this many bytes */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?int $maxSizeBytes = null;

    /**
     * @var bool|null Also search the content (words and meaning) where the drive service has its content index; a
     *     service without it answers `true` in `unsupportedFilters` and searches the names
     */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?bool $inContent = null;

    /** @var string|null The `nextContinuation` of the previous page */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?string $continuation = null;

    /** @var int|null Hits per page (default 50, at most 200) */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?int $limit = null;

    /** @var string|null Only these spaces, comma-separated ids (a space the caller does not read yields no hit); absent = every readable space */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?string $spaceIds = null;

    /** @var bool|null System nodes (`work/`, `.agent/`): true shows them (a service before 0.5.0 never does), false or not given hides them */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?bool $includeSystem = null;

    /** @var bool|null A content search also answers its hits below the quality cut (after the others, `isBelowCut`); default false */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?bool $includeBelowCut = null;

    /**
     * @throws BadRequestException
     */
    public function buildSearchRequest(): DriveSearchRequest
    {
        $driveSearchRequest = new DriveSearchRequest();
        $driveSearchRequest->query = $this->query;
        $driveSearchRequest->kinds = DriveSearchRequest::parseKinds($this->kinds);
        $driveSearchRequest->families = DriveSearchRequest::parseFamilies($this->family, $this->families);
        $driveSearchRequest->changedSince = DriveSearchRequest::parseDay($this->changedSince, 'changedSince');
        $driveSearchRequest->changedUntil = DriveSearchRequest::parseDay($this->changedUntil, 'changedUntil');
        $driveSearchRequest->minSizeBytes = $this->minSizeBytes;
        $driveSearchRequest->maxSizeBytes = $this->maxSizeBytes;
        $driveSearchRequest->inContent = $this->inContent;
        $driveSearchRequest->continuation = $this->continuation;
        $driveSearchRequest->limit = $this->limit;
        $driveSearchRequest->includeSystem = $this->includeSystem ?? false;
        $driveSearchRequest->includeBelowCut = $this->includeBelowCut ?? false;
        $this->applySearchUnderstandingTo($driveSearchRequest);
        return $driveSearchRequest;
    }

    /**
     * @return int[] the spaces of `spaceIds`, each once; empty = every readable space
     * @throws BadRequestException
     */
    public function getSpaceIds(): array
    {
        $spaceIds = [];
        foreach (explode(',', (string)$this->spaceIds) as $spaceIdText) {
            $spaceIdText = trim($spaceIdText);
            if ($spaceIdText === '') {
                continue;
            }
            if (!ctype_digit($spaceIdText)) {
                throw new BadRequestException('spaceIds are space ids separated by commas.');
            }
            $spaceIds[] = (int)$spaceIdText;
        }
        return array_values(array_unique($spaceIds));
    }
}
