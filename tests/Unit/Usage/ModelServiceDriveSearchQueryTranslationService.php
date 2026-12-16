<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Usage;

use DDD\Tests\CloudDrive\Unit\Core\QueryTranslation\RecordingDriveSearchQueryTranslationService;

/**
 * The query translation with settings and cache in memory whose model call goes through the real model service (its
 * envelope included) to the envelope-gated op
 */
class ModelServiceDriveSearchQueryTranslationService extends RecordingDriveSearchQueryTranslationService
{
    protected function requestTranslatedTerms(string $query, array $languages, string $modelName, int $timeoutMilliseconds): ?array
    {
        ++$this->modelCallCount;
        $this->lastModelQuery = $query;
        return (new EnvelopeGatedDriveSearchQueryTranslationModelService())->translateQueryWithinDeadline($query, $languages, $modelName, $timeoutMilliseconds);
    }
}
