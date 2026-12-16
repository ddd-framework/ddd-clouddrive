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
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Throwable;

/**
 * Translations of a short content search query into the index languages, by the host's language model (the drive
 * service has none): "auge" finds the picture named "body-eye.png". The terms go to the service as `translatedTerms`
 * and rank as TRANSLATED_WORDS there (below the literal classes, above meaning).
 *
 * No model answers within the time a search may wait (measured: 0.55 to 1.7 s for a new word), so a search never waits
 * for one. A query met for the first time is searched at once without translations (`queryTranslationPending`), and
 * the model call runs AFTER the response (`kernel.terminate`, after the response is sent: {@see deferTranslation()})
 * with its own timeout and fills the cache; the screen asks once more after about 1.5 s and gets the translated hits.
 * A search that finds the call still running waits at most `deadlineMilliseconds` for it. Outside a web request (the
 * agent's search, a command) the call runs at once with its own timeout.
 *
 * Typed searches ask the model only for a query the typing rested on ({@see translateTypedQuery()}): the first request
 * of a query is answered pending without a model call, and only a request that says the typing rested
 * (`translateQuery=true`, sent by the screen `restMilliseconds` later when the query is still the same) starts it, so
 * the prefixes of a word typed with pauses ("au", "aug") never reach the model. A known translation applies at once.
 *
 * Settings `CloudDrive.settings.search.queryTranslation`: `model` (an AI model name of ddd-ai; null = off, nothing is
 * sent anywhere), `reasoningEffort` (the model's effort, e.g. `none`; null = the model's default;
 * {@see \DDD\Domain\CloudDrive\Repo\Argus\Search\QueryTranslation\ArgusDriveQueryTranslation::REASONING_EFFORT_SETTING_PATH}),
 * `languages` (the index languages, default de and en), `maxQueryWords` (3), `minQueryLetters` (3:
 * a query with fewer letters, digits and signs not counted, is never translated), `restMilliseconds` (1200: how long
 * the screen waits after a pending answer before it asks with `translateQuery=true`), `deadlineMilliseconds`
 * (300: how long a search waits for a call another request started), `modelTimeoutMilliseconds` (8000: the model
 * call's own timeout), `cacheTtlSeconds` (30 days per query, model and languages), `failureCacheTtlSeconds` (300: a
 * failed or empty answer is kept that long, so the model is not asked again on every search; a call the host's AI
 * model call gate refused is not cached, {@see isModelCallRefusal()}). The model call needs mgamadeus/ddd-ai
 * ({@see DriveSearchQueryTranslationModelService}); its usage is recorded under `CLOUDDRIVE.SEARCH.QUERY_TRANSLATION`,
 * inside the envelope `ENVELOPE.CLOUDDRIVE.SEARCH.QUERY_TRANSLATION` when none is open
 * ({@see \DDD\Domain\CloudDrive\Entities\Usage\DriveAIUsageScope}).
 */
class DriveSearchQueryTranslationService extends Service
{
    public const string SETTINGS_PATH = 'CloudDrive.settings.search.queryTranslation';

    /**
     * The cache's version: raised when the rules of a cached answer change, so answers cached under the old rules are
     * not read (v2: no correction's terms under the typed query, no term equal to the query)
     */
    public const string CACHE_VERSION = 'v2';

    public const string CACHE_KEY_PREFIX = 'clouddrive.searchQueryTranslation.' . self::CACHE_VERSION . '.';

    /** The cache value of a failed or empty answer (kept `failureCacheTtlSeconds`) */
    public const string CACHED_FAILURE = 'FAILED';

    /** The suffix of the cache key that marks a model call in flight */
    public const string IN_FLIGHT_KEY_SUFFIX = '.inFlight';

    public const int DEFAULT_MAX_QUERY_WORDS = 3;

    public const int DEFAULT_MIN_QUERY_LETTERS = 3;

    public const int DEFAULT_REST_MILLISECONDS = 1200;

    public const int DEFAULT_DEADLINE_MILLISECONDS = 300;

    public const int DEFAULT_MODEL_TIMEOUT_MILLISECONDS = 8000;

    public const int DEFAULT_CACHE_TTL_SECONDS = 2592000;

    public const int DEFAULT_FAILURE_CACHE_TTL_SECONDS = 300;

    /**
     * @var string[] The exceptions of ddd-ai's AI model call gate (by name: ddd-ai is optional): a call they refuse is
     *     not cached as a failed translation ({@see isModelCallRefusal()})
     */
    public const array MODEL_CALL_REFUSAL_EXCEPTION_CLASSES = [
        'DDD\\Domain\\AI\\Exceptions\\MissingAIEnvelopeException',
        'DDD\\Domain\\AI\\Exceptions\\MissingAIScopeException',
        'DDD\\Domain\\AI\\Exceptions\\AIScopeNotEligibleException',
        'DDD\\Domain\\AI\\Exceptions\\AiBudgetExceededException',
    ];

    /** How often a search looks into the cache while it waits for a call in flight */
    public const int IN_FLIGHT_POLL_MILLISECONDS = 50;

    /** @var string[] */
    public const array DEFAULT_LANGUAGES = ['de', 'en'];

    /**
     * The request's translations for a content search: set on `translatedTerms` when the host translates and the query
     * is short; the answer's `queryTranslationSkippedReason` when it should have and could not. A request that names
     * its own terms keeps them. The model call runs at once (the agent's search, commands);
     * {@see applyQueryTranslationToRequest()} lets a web request answer first.
     */
    public function applyToRequest(DriveSearchRequest $driveSearchRequest): ?string
    {
        return $this->applyQueryTranslationToRequest($driveSearchRequest, false)->skippedReason;
    }

    /**
     * The request's translations for a content search (`translatedTerms`), the translation with its skipped reason and
     * whether it is still pending. `$mayDefer`: a query met for the first time is left pending; the caller then hands
     * it to {@see deferTranslation()}.
     */
    public function applyQueryTranslationToRequest(DriveSearchRequest $driveSearchRequest, bool $mayDefer): DriveSearchQueryTranslation
    {
        if ($driveSearchRequest->inContent !== true || $driveSearchRequest->translatedTerms !== [] || $driveSearchRequest->literalQuery) {
            return DriveSearchQueryTranslation::create([]);
        }
        $driveSearchQueryTranslation = $this->translateQuery($driveSearchRequest->query, $mayDefer);
        $driveSearchRequest->translatedTerms = $driveSearchQueryTranslation->terms;
        return $driveSearchQueryTranslation;
    }

    /**
     * The translations of a query typed by a person (the screen's searches): a known translation applies at once, a
     * call in flight is awaited as in {@see translateQuery()}; a new query starts the model call only when
     * `$isTypingRested` (the request's `translateQuery=true`), marked in flight and left pending for
     * {@see deferTranslation()}. Without it the answer is pending with `isAwaitingRestedQuery` and nothing is sent to
     * the model. Never throws.
     */
    public function translateTypedQuery(string $query, bool $isTypingRested): DriveSearchQueryTranslation
    {
        return $this->translateQueryWithModelCallDecision($query, true, $isTypingRested);
    }

    /**
     * How long the screen waits after an answer pending with `isAwaitingRestedQuery` before it asks again with
     * `translateQuery=true` (setting `restMilliseconds`)
     */
    public function findRestMilliseconds(): int
    {
        return max(0, (int)($this->readSetting('restMilliseconds') ?? static::DEFAULT_REST_MILLISECONDS));
    }

    /**
     * The translations of a query of at most `maxQueryWords` words and at least `minQueryLetters` letters: cached (a
     * failure too, for a short time); a call in flight is awaited up to `deadlineMilliseconds`; else, with `$mayDefer`,
     * the query is marked in flight and left pending (the caller hands it to {@see deferTranslation()}), without it
     * the call is made at once. Empty for a longer or shorter query, without a model and without ddd-ai. Never throws.
     */
    public function translateQuery(string $query, bool $mayDefer = false): DriveSearchQueryTranslation
    {
        return $this->translateQueryWithModelCallDecision($query, $mayDefer, true);
    }

    /**
     * {@see translateQuery()} with the decision whether this request may start the model call: without
     * `$mayStartModelCall` a query neither cached nor in flight is left pending with `isAwaitingRestedQuery` (no call,
     * nothing marked). The logic of both {@see translateQuery()} and {@see translateTypedQuery()}.
     */
    protected function translateQueryWithModelCallDecision(string $query, bool $mayDefer, bool $mayStartModelCall): DriveSearchQueryTranslation
    {
        $query = trim((string)preg_replace('/\s+/u', ' ', $query));
        $modelName = $this->readSetting('model');
        if ($query === '' || !is_string($modelName) || trim($modelName) === '' || !class_exists(DriveSearchQueryTranslationModelService::class)) {
            return DriveSearchQueryTranslation::create([]);
        }
        $maxQueryWords = max(1, (int)($this->readSetting('maxQueryWords') ?? static::DEFAULT_MAX_QUERY_WORDS));
        if (count(explode(' ', $query)) > $maxQueryWords || mb_strlen($query) > 60 || static::looksLikeFileName($query)) {
            return DriveSearchQueryTranslation::create([]);
        }
        $minQueryLetters = max(0, (int)($this->readSetting('minQueryLetters') ?? static::DEFAULT_MIN_QUERY_LETTERS));
        if (static::countLetters($query) < $minQueryLetters) {
            return DriveSearchQueryTranslation::create([]);
        }
        $cacheKey = $this->buildCacheKey($query);
        $cachedTranslation = $this->findCachedTranslation($cacheKey, $query);
        if ($cachedTranslation !== null) {
            return $cachedTranslation;
        }
        if ($this->readCachedValue($cacheKey . static::IN_FLIGHT_KEY_SUFFIX) !== null) {
            // another request asks the model: wait for its answer a short while, never for the call itself
            $deadlineMilliseconds = max(0, (int)($this->readSetting('deadlineMilliseconds') ?? static::DEFAULT_DEADLINE_MILLISECONDS));
            $waitUntil = hrtime(true) + $deadlineMilliseconds * 1_000_000;
            while (hrtime(true) < $waitUntil) {
                usleep(static::IN_FLIGHT_POLL_MILLISECONDS * 1000);
                $cachedTranslation = $this->findCachedTranslation($cacheKey, $query);
                if ($cachedTranslation !== null) {
                    return $cachedTranslation;
                }
            }
            return DriveSearchQueryTranslation::create([], null, false, true, true);
        }
        if (!$mayStartModelCall) {
            // typing may go on: the model is asked by the request that says the typing rested on this query
            return DriveSearchQueryTranslation::create([], null, false, true, false, true);
        }
        if ($mayDefer) {
            $this->storeCachedValue($cacheKey . static::IN_FLIGHT_KEY_SUFFIX, true, (int)ceil($this->findModelTimeoutMilliseconds() / 1000) + 5);
            return DriveSearchQueryTranslation::create([], null, false, true);
        }
        return $this->translateWithModel($query, $cacheKey);
    }

    /**
     * The model call of a pending query after the response (`kernel.terminate`: the response is sent by then): it fills
     * the cache under `$query` with the terms of `$query` itself or a short-lived failure. A correction of the service
     * is translated as a query of its own, under its own key ({@see deferTranslationOfCorrection()}), never under the
     * typed query: "zahn" is a real word whose translation "tooth" finds files, "zahl" is not its translation.
     *
     * @param string|null $translatedQuery @deprecated ignored since the translation cache v2 (kept so overrides still
     *     match): the typed query itself is translated
     */
    public function deferTranslation(string $query, ?string $translatedQuery = null): void
    {
        $query = trim((string)preg_replace('/\s+/u', ' ', $query));
        if ($query === '') {
            return;
        }
        $this->runAfterResponse(function () use ($query): void {
            $this->translateAfterResponse($query);
        });
    }

    /**
     * The translation of the service's correction (`correctedQuery`), after the response and under the correction's
     * own key: only when the typed query's translation is known and found nothing (the service corrects only then);
     * nothing when it is cached or in flight already
     */
    public function deferTranslationOfCorrection(string $correctedQuery): void
    {
        $driveSearchQueryTranslation = $this->translateQuery($correctedQuery, true);
        if ($driveSearchQueryTranslation->isPending && !$driveSearchQueryTranslation->isInFlightElsewhere) {
            $this->deferTranslation($correctedQuery);
        }
    }

    /**
     * The deferred model call itself (see {@see deferTranslation()}); never throws, clears the in-flight mark
     *
     * @param string|null $translatedQuery @deprecated ignored since the translation cache v2 (kept so overrides still
     *     match): the typed query itself is translated
     */
    public function translateAfterResponse(string $query, ?string $translatedQuery = null): void
    {
        $cacheKey = $this->buildCacheKey($query);
        try {
            $this->translateWithModel($query, $cacheKey);
        } catch (Throwable) {
        }
        $this->deleteCachedValue($cacheKey . static::IN_FLIGHT_KEY_SUFFIX);
    }

    /**
     * Whether a query looks like a file name, not words to translate: a word with an underscore, a dot or a digit, or
     * joined by two or more hyphens ("english-body-emotion-cards", "report_2024", "notes.md"); one hyphen is a word
     * ("e-bike")
     */
    public static function looksLikeFileName(string $query): bool
    {
        foreach (explode(' ', trim($query)) as $word) {
            if (preg_match('/[_.\p{N}]/u', $word) === 1 || substr_count($word, '-') >= 2) {
                return true;
            }
        }
        return false;
    }

    /** The letters of a query (`\p{L}`): digits, spaces, hyphens and other signs are not counted */
    public static function countLetters(string $query): int
    {
        return (int)preg_match_all('/\p{L}/u', $query);
    }

    /** A term compared with the query: lower case, without spaces, hyphens and other separators */
    public static function foldTermWithoutSeparators(string $term): string
    {
        return (string)preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($term));
    }

    /** One model call with its own timeout; its terms (or a failure) cached */
    protected function translateWithModel(string $query, string $cacheKey): DriveSearchQueryTranslation
    {
        $modelName = trim((string)$this->readSetting('model'));
        try {
            $translatedTerms = $this->requestTranslatedTerms($query, $this->findLanguages(), $modelName, $this->findModelTimeoutMilliseconds());
        } catch (Throwable $throwable) {
            if ($this->isModelCallRefusal($throwable)) {
                // the host's gate refused the call before any model was asked: nothing is cached, a later search (with
                // the cause fixed) asks again; the refusal costs no model call
                DDDService::instance()->getLogger()->info('[CloudDrive] query translation refused: ' . substr($throwable->getMessage(), 0, 200));
                return DriveSearchQueryTranslation::create([], DriveSearchResult::QUERY_TRANSLATION_SKIPPED_FAILED);
            }
            DDDService::instance()->getLogger()->info('[CloudDrive] query translation failed: ' . substr($throwable->getMessage(), 0, 200));
            $translatedTerms = null;
        }
        $translatedTerms = $translatedTerms === null ? [] : static::filterTranslatedTerms($query, $translatedTerms);
        if ($translatedTerms === []) {
            // no answer or nothing to add: kept a short while, so the next searches do not ask the model again
            $this->storeCachedValue($cacheKey, static::CACHED_FAILURE, max(1, (int)($this->readSetting('failureCacheTtlSeconds') ?? static::DEFAULT_FAILURE_CACHE_TTL_SECONDS)));
            return DriveSearchQueryTranslation::create([], DriveSearchResult::QUERY_TRANSLATION_SKIPPED_FAILED);
        }
        $this->storeCachedValue($cacheKey, $translatedTerms, max(60, (int)($this->readSetting('cacheTtlSeconds') ?? static::DEFAULT_CACHE_TTL_SECONDS)));
        return DriveSearchQueryTranslation::create($translatedTerms);
    }

    /**
     * Whether a throw of the model call is a refusal by the AI model call gate (mgamadeus/ddd-ai: no usage scope or
     * envelope, an ineligible billed scope, the budget; {@see MODEL_CALL_REFUSAL_EXCEPTION_CLASSES}), not a failure of
     * the model: a refusal is not cached as a failed translation. A host whose gate throws its own exceptions adds them
     * here.
     */
    protected function isModelCallRefusal(Throwable $throwable): bool
    {
        foreach (static::MODEL_CALL_REFUSAL_EXCEPTION_CLASSES as $refusalExceptionClass) {
            if (is_a($throwable, $refusalExceptionClass)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The terms worth searching beside `$query`: parsed like the request's (`DriveSearchRequest::parseTranslatedTerms()`)
     * and without a term equal to the query but for case, spaces and hyphens ("E-Bike-Leasing" for "e-bike leasing");
     * applied to the model's answer and to every cached answer
     *
     * @param string[] $terms
     * @return string[]
     */
    public static function filterTranslatedTerms(string $query, array $terms): array
    {
        $foldedQuery = static::foldTermWithoutSeparators($query);
        return DriveSearchRequest::parseTranslatedTerms(implode('|', array_filter(array_map('strval', $terms), static fn (string $term): bool => static::foldTermWithoutSeparators($term) !== $foldedQuery)));
    }

    /**
     * The cached answer of a query: its terms (filtered again by today's rules, {@see filterTranslatedTerms()}), a
     * failure kept a short while, null when nothing is cached
     */
    protected function findCachedTranslation(string $cacheKey, string $query): ?DriveSearchQueryTranslation
    {
        $cachedValue = $this->readCachedValue($cacheKey);
        if ($cachedValue === static::CACHED_FAILURE) {
            return DriveSearchQueryTranslation::create([], DriveSearchResult::QUERY_TRANSLATION_SKIPPED_FAILED, true);
        }
        return is_array($cachedValue) ? DriveSearchQueryTranslation::create(static::filterTranslatedTerms($query, array_values($cachedValue)), null, true) : null;
    }

    protected function buildCacheKey(string $query): string
    {
        return static::CACHE_KEY_PREFIX . hash('sha256', (string)json_encode([mb_strtolower($query), trim((string)$this->readSetting('model')), $this->findLanguages()]));
    }

    /** @return string[] */
    protected function findLanguages(): array
    {
        $languages = array_values(array_filter(array_map('strval', (array)($this->readSetting('languages') ?? static::DEFAULT_LANGUAGES)), static fn (string $language): bool => preg_match('/^[a-z]{2}$/', $language) === 1));
        return $languages !== [] ? $languages : static::DEFAULT_LANGUAGES;
    }

    protected function findModelTimeoutMilliseconds(): int
    {
        return max(100, (int)($this->readSetting('modelTimeoutMilliseconds') ?? static::DEFAULT_MODEL_TIMEOUT_MILLISECONDS));
    }

    /**
     * Runs a call after the response: on `kernel.terminate` (after the response is sent), or at the end of the process
     * without an event dispatcher (the seam a test replaces)
     */
    protected function runAfterResponse(callable $callback): void
    {
        try {
            $eventDispatcher = DDDService::instance()->getService('event_dispatcher');
        } catch (Throwable) {
            $eventDispatcher = null;
        }
        if ($eventDispatcher instanceof EventDispatcherInterface) {
            $eventDispatcher->addListener(KernelEvents::TERMINATE, static function () use ($callback): void {
                $callback();
            });
            return;
        }
        register_shutdown_function($callback);
    }

    /**
     * The model's terms for a query, null when the call failed or timed out (the seam a test replaces)
     *
     * @param string[] $languages
     * @return string[]|null
     */
    protected function requestTranslatedTerms(string $query, array $languages, string $modelName, int $timeoutMilliseconds): ?array
    {
        /** @var DriveSearchQueryTranslationModelService $driveSearchQueryTranslationModelService */
        $driveSearchQueryTranslationModelService = DDDService::instance()->getService(DriveSearchQueryTranslationModelService::class);
        return $driveSearchQueryTranslationModelService->translateQueryWithinDeadline($query, $languages, $modelName, $timeoutMilliseconds);
    }

    /** A cached value, null when the key is missing (the cache itself answers a miss with false) */
    protected function readCachedValue(string $cacheKey): mixed
    {
        try {
            $cachedValue = $this->readValueFromCache($cacheKey);
        } catch (Throwable) {
            return null;
        }
        return $cachedValue === false ? null : $cachedValue;
    }

    /** The cache's own answer: false for a missing key */
    protected function readValueFromCache(string $cacheKey): mixed
    {
        return Cache::instance()->get($cacheKey);
    }

    protected function storeCachedValue(string $cacheKey, mixed $value, int $ttlSeconds): void
    {
        try {
            Cache::instance()->set($cacheKey, $value, $ttlSeconds);
        } catch (Throwable) {
            // no cache: the next search asks the model again
        }
    }

    protected function deleteCachedValue(string $cacheKey): void
    {
        try {
            Cache::instance()->delete($cacheKey);
        } catch (Throwable) {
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
