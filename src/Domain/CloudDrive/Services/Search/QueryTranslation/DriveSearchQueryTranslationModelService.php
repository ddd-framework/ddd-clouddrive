<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Search\QueryTranslation;

use DDD\Domain\CloudDrive\Repo\Argus\Search\QueryTranslation\ArgusDriveQueryTranslation;
use DDD\Infrastructure\Services\Service;

/**
 * The model call of a query translation through ddd-ai ({@see ArgusDriveQueryTranslation}), with the deadline as the
 * call's timeout. Registered only beside ddd-ai (`CloudDriveModule::getNamespacesRequiringClasses()`).
 */
class DriveSearchQueryTranslationModelService extends Service
{
    /**
     * The translations of a query into the languages; null when the call failed or timed out
     *
     * @param string[] $languages
     * @return string[]|null
     */
    public function translateQueryWithinDeadline(string $query, array $languages, string $modelName, int $deadlineMilliseconds): ?array
    {
        $argusDriveQueryTranslation = $this->createQueryTranslation();
        $argusDriveQueryTranslation->query = $query;
        $argusDriveQueryTranslation->languages = $languages;
        $argusDriveQueryTranslation->useModelNamed($modelName);
        $argusDriveQueryTranslation->getArgusSettings()->timeout = $deadlineMilliseconds / 1000;
        $argusDriveQueryTranslation->argusLoad(useArgusEntityCache: false, useApiACallCache: false);
        return $argusDriveQueryTranslation->isTranslated ? $argusDriveQueryTranslation->terms : null;
    }

    /** The Argus op of one call (a test or a subclass may hand another one) */
    protected function createQueryTranslation(): ArgusDriveQueryTranslation
    {
        return ArgusDriveQueryTranslation::newInstance();
    }
}
