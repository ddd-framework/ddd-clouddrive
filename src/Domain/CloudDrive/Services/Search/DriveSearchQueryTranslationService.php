<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Search;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchQueryTranslation;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchRequest;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchResult;
use DDD\Domain\CloudDrive\Services\Search\QueryTranslation\DriveSearchQueryTranslationModelService;
use DDD\Infrastructure\Cache\Cache;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;
use Throwable;

/**
 * Translations of a short content search query into the index languages, by the host's language model (the drive
 * service has none): "auge" finds the picture named "body-eye.png". The terms go to the service as `translatedTerms`
 * and rank as TRANSLATED_WORDS there (below the literal classes, above meaning).
 *
 * Settings `CloudDrive.settings.search.queryTranslation`: `model` (an AI model name of ddd-ai; null = off, nothing is
 * sent anywhere), `languages` (the index languages, default de and en), `maxQueryWords` (3), `deadlineMilliseconds`
 * (300: the search waits at most this long for the model; past it the query is searched without translations and the
 * answer says DEADLINE), `cacheTtlSeconds` (30 days per query, model and languages). The model call needs
 * mgamadeus/ddd-ai ({@see DriveSearchQueryTranslationModelService}); its usage is recorded under
 * `CLOUDDRIVE.SEARCH.QUERY_TRANSLATION`.
 */
class DriveSearchQueryTranslationService extends Service
{
    public const string SETTINGS_PATH = 'CloudDrive.settings.search.queryTranslation';

    public const string CACHE_KEY_PREFIX = 'clouddrive.searchQueryTranslation.';

    public const int DEFAULT_MAX_QUERY_WORDS = 3;

    public const int DEFAULT_DEADLINE_MILLISECONDS = 300;

    public const int DEFAULT_CACHE_TTL_SECONDS = 2592000;

    /** @var string[] */
    public const array DEFAULT_LANGUAGES = ['de', 'en'];

    /**
     * The request's translations for a content search: set on `translatedTerms` when the host translates and the query
     * is short; the answer's `queryTranslationSkippedReason` when it should have and could not. A request that names
     * its own terms keeps them.
     */
    public function applyToRequest(DriveSearchRequest $driveSearchRequest): ?string
    {
        if ($driveSearchRequest->inContent !== true || $driveSearchRequest->translatedTerms !== [] || $driveSearchRequest->literalQuery) {
            return null;
        }
        $driveSearchQueryTranslation = $this->translateQuery($driveSearchRequest->query);
        $driveSearchRequest->translatedTerms = $driveSearchQueryTranslation->terms;
        return $driveSearchQueryTranslation->skippedReason;
    }

    /**
     * The translations of a query of at most `maxQueryWords` words: cached, else asked from the model within the
     * deadline; empty for a longer query, without a model and without ddd-ai. Never throws.
     */
    public function translateQuery(string $query): DriveSearchQueryTranslation
    {
        $query = trim((string)preg_replace('/\s+/u', ' ', $query));
        $modelName = $this->readSetting('model');
        if ($query === '' || !is_string($modelName) || trim($modelName) === '' || !class_exists(DriveSearchQueryTranslationModelService::class)) {
            return DriveSearchQueryTranslation::create([]);
        }
        $maxQueryWords = max(1, (int)($this->readSetting('maxQueryWords') ?? static::DEFAULT_MAX_QUERY_WORDS));
        if (count(explode(' ', $query)) > $maxQueryWords || mb_strlen($query) > 60) {
            return DriveSearchQueryTranslation::create([]);
        }
        $languages = array_values(array_filter(array_map('strval', (array)($this->readSetting('languages') ?? static::DEFAULT_LANGUAGES)), static fn (string $language): bool => preg_match('/^[a-z]{2}$/', $language) === 1));
        $languages = $languages !== [] ? $languages : static::DEFAULT_LANGUAGES;
        $cacheKey = static::CACHE_KEY_PREFIX . hash('sha256', (string)json_encode([mb_strtolower($query), trim($modelName), $languages]));
        $cachedTerms = $this->readCachedTerms($cacheKey);
        if ($cachedTerms !== null) {
            return DriveSearchQueryTranslation::create($cachedTerms, null, true);
        }
        $deadlineMilliseconds = max(50, (int)($this->readSetting('deadlineMilliseconds') ?? static::DEFAULT_DEADLINE_MILLISECONDS));
        $startedAt = hrtime(true);
        try {
            $translatedTerms = $this->requestTranslatedTerms($query, $languages, trim($modelName), $deadlineMilliseconds);
        } catch (Throwable $throwable) {
            DDDService::instance()->getLogger()->info('[CloudDrive] query translation failed: ' . substr($throwable->getMessage(), 0, 200));
            $translatedTerms = null;
        }
        if ($translatedTerms === null) {
            $elapsedMilliseconds = (hrtime(true) - $startedAt) / 1_000_000;
            return DriveSearchQueryTranslation::create([], $elapsedMilliseconds >= $deadlineMilliseconds ? DriveSearchResult::QUERY_TRANSLATION_SKIPPED_DEADLINE : DriveSearchResult::QUERY_TRANSLATION_SKIPPED_FAILED);
        }
        $translatedTerms = DriveSearchRequest::parseTranslatedTerms(implode('|', array_filter($translatedTerms, static fn (string $term): bool => mb_strtolower(trim($term)) !== mb_strtolower($query))));
        $this->storeCachedTerms($cacheKey, $translatedTerms);
        return DriveSearchQueryTranslation::create($translatedTerms);
    }

    /**
     * The model's terms for a query, null when the call failed or ran past the deadline (the seam a test replaces)
     *
     * @param string[] $languages
     * @return string[]|null
     */
    protected function requestTranslatedTerms(string $query, array $languages, string $modelName, int $deadlineMilliseconds): ?array
    {
        /** @var DriveSearchQueryTranslationModelService $driveSearchQueryTranslationModelService */
        $driveSearchQueryTranslationModelService = DDDService::instance()->getService(DriveSearchQueryTranslationModelService::class);
        return $driveSearchQueryTranslationModelService->translateQueryWithinDeadline($query, $languages, $modelName, $deadlineMilliseconds);
    }

    /** @return string[]|null */
    protected function readCachedTerms(string $cacheKey): ?array
    {
        try {
            $cachedTerms = Cache::instance()->get($cacheKey);
        } catch (Throwable) {
            return null;
        }
        return is_array($cachedTerms) ? array_values(array_map('strval', $cachedTerms)) : null;
    }

    /** @param string[] $translatedTerms */
    protected function storeCachedTerms(string $cacheKey, array $translatedTerms): void
    {
        try {
            Cache::instance()->set($cacheKey, $translatedTerms, max(60, (int)($this->readSetting('cacheTtlSeconds') ?? static::DEFAULT_CACHE_TTL_SECONDS)));
        } catch (Throwable) {
            // no cache: the next search asks the model again
        }
    }

    protected function readSetting(string $name): mixed
    {
        try {
            return Config::getSetting(static::SETTINGS_PATH . '.' . $name);
        } catch (Throwable) {
            return null;
        }
    }
}
