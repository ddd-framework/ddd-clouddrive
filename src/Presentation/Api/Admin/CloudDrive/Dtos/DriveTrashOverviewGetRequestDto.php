<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Admin\CloudDrive\Dtos;

use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/**
 * The trash over every space the caller can read (connected drives excepted): one page, most recently trashed first.
 * The same request on the host route and on the drive service's C20 (`GET /trash`).
 */
class DriveTrashOverviewGetRequestDto extends RequestDto
{
    /** @var string|null Space ids separated by commas: the spaces asked about (areas and counts); empty = every readable space */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?string $spaceIds = null;

    /** @var int|null The area filter: only this space's entries (the areas and their counts stay those of every space asked about) */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?int $driveSpaceId = null;

    /** @var string|null The page after this cursor (`nextCursor` of the previous page) */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?string $cursor = null;

    /** @var int|null Entries per page (default 100, at most 1000) */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?int $limit = null;

    /** @var int|null Entries per space when the drive service has no trash over spaces (the host then asks space by space; default 100, at most 500) */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?int $limitPerSpace = null;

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
