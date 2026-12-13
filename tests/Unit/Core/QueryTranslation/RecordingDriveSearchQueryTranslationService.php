<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Core\QueryTranslation;

use DDD\Domain\CloudDrive\Services\Search\DriveSearchQueryTranslationService;

/** The query translation with its settings, cache and model call in memory */
class RecordingDriveSearchQueryTranslationService extends DriveSearchQueryTranslationService
{
    /** @var array<string, mixed> */
    public array $settings = [];

    /** @var array<string, mixed> cache key => value */
    public array $cachedValuesByKey = [];

    /** @var array<string, int> cache key => ttl seconds */
    public array $cacheTtlsByKey = [];

    /** @var string[]|null What the model answers (null: failed) */
    public ?array $modelTerms = [];

    /** How long the model call takes */
    public int $modelDelayMilliseconds = 0;

    public int $modelCallCount = 0;

    /** @var string[] */
    public array $lastLanguages = [];

    public ?string $lastModelQuery = null;

    public ?int $lastTimeoutMilliseconds = null;

    /** @var callable[] the calls registered to run after the response */
    public array $callbacksAfterResponse = [];

    protected function runAfterResponse(callable $callback): void
    {
        $this->callbacksAfterResponse[] = $callback;
    }

    /** What kernel.terminate does: runs the calls registered after the response */
    public function terminate(): void
    {
        $callbacksAfterResponse = $this->callbacksAfterResponse;
        $this->callbacksAfterResponse = [];
        foreach ($callbacksAfterResponse as $callbackAfterResponse) {
            $callbackAfterResponse();
        }
    }

    protected function requestTranslatedTerms(string $query, array $languages, string $modelName, int $timeoutMilliseconds): ?array
    {
        ++$this->modelCallCount;
        $this->lastLanguages = $languages;
        $this->lastModelQuery = $query;
        $this->lastTimeoutMilliseconds = $timeoutMilliseconds;
        if ($this->modelDelayMilliseconds > 0) {
            usleep($this->modelDelayMilliseconds * 1000);
        }
        return $this->modelDelayMilliseconds >= $timeoutMilliseconds ? null : $this->modelTerms;
    }

    /** Answers a miss with false, as the real cache does */
    protected function readValueFromCache(string $cacheKey): mixed
    {
        return $this->cachedValuesByKey[$cacheKey] ?? false;
    }

    protected function storeCachedValue(string $cacheKey, mixed $value, int $ttlSeconds): void
    {
        $this->cachedValuesByKey[$cacheKey] = $value;
        $this->cacheTtlsByKey[$cacheKey] = $ttlSeconds;
    }

    protected function deleteCachedValue(string $cacheKey): void
    {
        unset($this->cachedValuesByKey[$cacheKey], $this->cacheTtlsByKey[$cacheKey]);
    }

    protected function readSetting(string $name): mixed
    {
        return $this->settings[$name] ?? null;
    }

    /** The cache key of a query, as the service builds it */
    public function findCacheKeyOfQuery(string $query): string
    {
        return $this->buildCacheKey($query);
    }
}
