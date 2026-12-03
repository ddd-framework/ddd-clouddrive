<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Admin\CloudDrive\Dtos;

use DDD\Domain\CloudDrive\Entities\External\DriveExternalBulkItemResults;
use DDD\Presentation\Base\Dtos\RestResponseDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** The result per item of a bulk move or trash: done, or skipped with `reasonCode` and `reason`. */
class DriveExternalItemsBulkResponseDto extends RestResponseDto
{
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public DriveExternalBulkItemResults $results;

    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public int $okCount = 0;

    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public int $skippedCount = 0;

    /** @var int Copy: the files copied over all items (folders: the files below them) */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public int $copiedFileCount = 0;

    /** @var string[] Copy: each file not copied over all items, "path: reason" */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public array $refusedLines = [];

    public static function ofResults(DriveExternalBulkItemResults $driveExternalBulkItemResults): static
    {
        $responseDto = new static();
        $responseDto->results = $driveExternalBulkItemResults;
        $responseDto->okCount = $driveExternalBulkItemResults->countOk();
        $responseDto->skippedCount = $driveExternalBulkItemResults->count() - $responseDto->okCount;
        foreach ($driveExternalBulkItemResults->getElements() as $driveExternalBulkItemResult) {
            $responseDto->copiedFileCount += $driveExternalBulkItemResult->copiedFileCount;
            $responseDto->refusedLines = array_merge($responseDto->refusedLines, $driveExternalBulkItemResult->refusedLines);
        }
        return $responseDto;
    }
}
