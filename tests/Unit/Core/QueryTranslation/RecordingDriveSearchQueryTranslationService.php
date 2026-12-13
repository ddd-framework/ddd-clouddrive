<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Core\QueryTranslation;

use DDD\Domain\CloudDrive\Services\Search\DriveSearchQueryTranslationService;

/** The query translation with its settings, cache and model call in memory */
class RecordingDriveSearchQueryTranslationService extends DriveSearchQueryTranslationService
{
    /** @var array<string, mixed> */
    public array $settings = [];

    /** @var array<string, string[]> */
    public array $cachedTermsByKey = [];

    /** @var string[]|null What the model answers (null: failed) */
    public ?array $modelTerms = [];

    /** How long the model call takes */
    public int $modelDelayMilliseconds = 0;

    public int $modelCallCount = 0;

    /** @var string[] */
    public array $lastLanguages = [];

    protected function requestTranslatedTerms(string $query, array $languages, string $modelName, int $deadlineMilliseconds): ?array
    {
        ++$this->modelCallCount;
        $this->lastLanguages = $languages;
        if ($this->modelDelayMilliseconds > 0) {
            usleep($this->modelDelayMilliseconds * 1000);
        }
        return $this->modelDelayMilliseconds >= $deadlineMilliseconds ? null : $this->modelTerms;
    }

    protected function readCachedTerms(string $cacheKey): ?array
    {
        return $this->cachedTermsByKey[$cacheKey] ?? null;
    }

    protected function storeCachedTerms(string $cacheKey, array $translatedTerms): void
    {
        $this->cachedTermsByKey[$cacheKey] = $translatedTerms;
    }

    protected function readSetting(string $name): mixed
    {
        return $this->settings[$name] ?? null;
    }
}
