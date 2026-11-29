<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Admin\CloudDrive\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** A search of the provider inside one external drive space. */
class DriveExternalSearchGetRequestDto extends RequestDto
{
    /** @var int The drive space of an external drive */
    #[Parameter(in: Parameter::PATH, required: true)]
    public int $driveSpaceId;

    /** @var string The words to search for */
    #[Parameter(in: Parameter::QUERY, required: true)]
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

