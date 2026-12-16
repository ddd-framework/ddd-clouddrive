<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Usage;

use DDD\Domain\CloudDrive\Repo\Argus\Search\QueryTranslation\ArgusDriveQueryTranslation;
use DDD\Domain\CloudDrive\Services\Search\QueryTranslation\DriveSearchQueryTranslationModelService;

/** The model service of the query translation with the envelope-gated op */
class EnvelopeGatedDriveSearchQueryTranslationModelService extends DriveSearchQueryTranslationModelService
{
    protected function createQueryTranslation(): ArgusDriveQueryTranslation
    {
        return new EnvelopeGatedArgusDriveQueryTranslation();
    }
}
