<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Core\QueryTranslation;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchRequest;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchResult;
use DDD\Domain\CloudDrive\Services\Search\DriveSearchQueryTranslationService;
use PHPUnit\Framework\TestCase;

/**
 * The host's query translation: off without a model, only short queries that are no file names, cached per query (a
 * failure a short while), a web request never waits for the model (pending, translated after the response), the query
 * itself never among the terms.
 */
class DriveSearchQueryTranslationTest extends TestCase
{
    protected function createService(): RecordingDriveSearchQueryTranslationService
    {
        $driveSearchQueryTranslationService = new RecordingDriveSearchQueryTranslationService();
        $driveSearchQueryTranslationService->settings = ['model' => 'cheap-text-model'];
        $driveSearchQueryTranslationService->modelTerms = ['eye', 'eyes', 'Auge'];
        return $driveSearchQueryTranslationService;
    }

    public function testShortQueryIsTranslatedOnceAndThenCached(): void
    {
        $driveSearchQueryTranslationService = $this->createService();
        $firstTranslation = $driveSearchQueryTranslationService->translateQuery('Auge');
        $this->assertSame(['eye', 'eyes'], $firstTranslation->terms);
        $this->assertNull($firstTranslation->skippedReason);
        $this->assertSame(['de', 'en'], $driveSearchQueryTranslationService->lastLanguages);
        $this->assertSame(DriveSearchQueryTranslationService::DEFAULT_MODEL_TIMEOUT_MILLISECONDS, $driveSearchQueryTranslationService->lastTimeoutMilliseconds, 'the model call has its own timeout, not the search deadline');

        $secondTranslation = $driveSearchQueryTranslationService->translateQuery('auge');
        $this->assertSame(['eye', 'eyes'], $secondTranslation->terms);
        $this->assertTrue($secondTranslation->isCached);
        $this->assertSame(1, $driveSearchQueryTranslationService->modelCallCount);
    }

    public function testNoModelLongQueryFileNamesAndLiteralSearchAreNotTranslated(): void
    {
        $driveSearchQueryTranslationService = $this->createService();
        $this->assertSame([], $driveSearchQueryTranslationService->translateQuery('was gibt es bei der Aktion')->terms);
        foreach (['english-body-emotion-cards', 'report_2024', 'notes.md', 'lernkarten 2'] as $fileNameQuery) {
            $this->assertTrue(DriveSearchQueryTranslationService::looksLikeFileName($fileNameQuery), $fileNameQuery);
            $this->assertSame([], $driveSearchQueryTranslationService->translateQuery($fileNameQuery)->terms);
        }
        $this->assertFalse(DriveSearchQueryTranslationService::looksLikeFileName('e-bike leasing'), 'one hyphen is a word');
        $driveSearchQueryTranslationService->settings['model'] = null;
        $this->assertSame([], $driveSearchQueryTranslationService->translateQuery('auge')->terms);
        $this->assertSame(0, $driveSearchQueryTranslationService->modelCallCount);

        $driveSearchQueryTranslationService->settings['model'] = 'cheap-text-model';
        $driveSearchRequest = new DriveSearchRequest();
        $driveSearchRequest->query = 'auge';
        $driveSearchRequest->inContent = true;
        $driveSearchRequest->literalQuery = true;
        $this->assertNull($driveSearchQueryTranslationService->applyToRequest($driveSearchRequest));
        $this->assertSame([], $driveSearchRequest->translatedTerms);
    }

    public function testAWebSearchDoesNotWaitAndTheModelCallFillsTheCacheAfterTheResponse(): void
    {
        $driveSearchQueryTranslationService = $this->createService();
        $driveSearchQueryTranslationService->modelDelayMilliseconds = 400;
        $driveSearchRequest = new DriveSearchRequest();
        $driveSearchRequest->query = 'auge';
        $driveSearchRequest->inContent = true;
        $startedAt = hrtime(true);
        $driveSearchQueryTranslation = $driveSearchQueryTranslationService->applyQueryTranslationToRequest($driveSearchRequest, true);
        $this->assertLessThan(100, (hrtime(true) - $startedAt) / 1_000_000, 'the search never waits for a new word');
        $this->assertTrue($driveSearchQueryTranslation->isPending);
        $this->assertNull($driveSearchQueryTranslation->skippedReason);
        $this->assertSame([], $driveSearchRequest->translatedTerms);
        $this->assertSame(0, $driveSearchQueryTranslationService->modelCallCount);
        $this->assertFalse($driveSearchQueryTranslation->isInFlightElsewhere);
        $driveSearchQueryTranslationService->deferTranslation('auge');
        $this->assertCount(1, $driveSearchQueryTranslationService->callbacksAfterResponse);

        // a second request meanwhile sees the call in flight and waits at most the short deadline, not deferring again
        $driveSearchQueryTranslationService->settings['deadlineMilliseconds'] = 60;
        $whileInFlight = $driveSearchQueryTranslationService->translateQuery('auge', true);
        $this->assertTrue($whileInFlight->isPending);
        $this->assertTrue($whileInFlight->isInFlightElsewhere);

        // kernel.terminate: the call runs to its end (400 ms, past any search deadline) and fills the cache
        $driveSearchQueryTranslationService->terminate();
        $this->assertSame(1, $driveSearchQueryTranslationService->modelCallCount);
        $cacheKey = $driveSearchQueryTranslationService->findCacheKeyOfQuery('auge');
        $this->assertArrayNotHasKey($cacheKey . DriveSearchQueryTranslationService::IN_FLIGHT_KEY_SUFFIX, $driveSearchQueryTranslationService->cachedValuesByKey);
        $secondSearch = $driveSearchQueryTranslationService->translateQuery('auge', true);
        $this->assertSame(['eye', 'eyes'], $secondSearch->terms, 'the second search is translated');
        $this->assertFalse($secondSearch->isPending);
    }

    public function testAFailedOrEmptyAnswerIsCachedAShortWhile(): void
    {
        $driveSearchQueryTranslationService = $this->createService();
        $driveSearchQueryTranslationService->modelTerms = null;
        $this->assertSame(DriveSearchResult::QUERY_TRANSLATION_SKIPPED_FAILED, $driveSearchQueryTranslationService->translateQuery('auge')->skippedReason);
        $cacheKey = $driveSearchQueryTranslationService->findCacheKeyOfQuery('auge');
        $this->assertSame(DriveSearchQueryTranslationService::CACHED_FAILURE, $driveSearchQueryTranslationService->cachedValuesByKey[$cacheKey]);
        $this->assertSame(DriveSearchQueryTranslationService::DEFAULT_FAILURE_CACHE_TTL_SECONDS, $driveSearchQueryTranslationService->cacheTtlsByKey[$cacheKey]);
        $again = $driveSearchQueryTranslationService->translateQuery('auge', true);
        $this->assertSame(DriveSearchResult::QUERY_TRANSLATION_SKIPPED_FAILED, $again->skippedReason);
        $this->assertFalse($again->isPending);
        $this->assertSame(1, $driveSearchQueryTranslationService->modelCallCount, 'not asked again on every search');

        // only the query itself back (case, spaces, hyphens): nothing to add, cached as a failure too
        $driveSearchQueryTranslationService->modelTerms = ['E-Bike-Leasing', 'e bike leasing'];
        $this->assertSame([], $driveSearchQueryTranslationService->translateQuery('e-bike leasing')->terms);
        $this->assertSame(DriveSearchQueryTranslationService::CACHED_FAILURE, $driveSearchQueryTranslationService->cachedValuesByKey[$driveSearchQueryTranslationService->findCacheKeyOfQuery('e-bike leasing')]);
    }

    public function testACorrectionIsTranslatedUnderItsOwnKeyNeverUnderTheTypedQuery(): void
    {
        $driveSearchQueryTranslationService = $this->createService();
        // "zahn" is a real word: its own translation, cached under "zahn"
        $driveSearchQueryTranslationService->modelTerms = ['tooth', 'teeth'];
        $this->assertTrue($driveSearchQueryTranslationService->translateQuery('zahn', true)->isPending);
        $driveSearchQueryTranslationService->deferTranslation('zahn');
        $driveSearchQueryTranslationService->terminate();
        $this->assertSame('zahn', $driveSearchQueryTranslationService->lastModelQuery, 'the typed word is translated, not a correction');
        $this->assertSame(['tooth', 'teeth'], $driveSearchQueryTranslationService->translateQuery('zahn')->terms);

        // a correction the service applied ("lernkraten" found nothing with its translations): under "lernkarten"
        $driveSearchQueryTranslationService->modelTerms = ['flashcards', 'learning cards'];
        $driveSearchQueryTranslationService->deferTranslationOfCorrection('lernkarten');
        $driveSearchQueryTranslationService->terminate();
        $this->assertSame('lernkarten', $driveSearchQueryTranslationService->lastModelQuery);
        $this->assertSame(['flashcards', 'learning cards'], $driveSearchQueryTranslationService->translateQuery('lernkarten')->terms);
        $this->assertArrayNotHasKey($driveSearchQueryTranslationService->findCacheKeyOfQuery('lernkraten'), $driveSearchQueryTranslationService->cachedValuesByKey, 'never under the typed query');
        $modelCallCount = $driveSearchQueryTranslationService->modelCallCount;
        $driveSearchQueryTranslationService->deferTranslationOfCorrection('lernkarten');
        $driveSearchQueryTranslationService->terminate();
        $this->assertSame($modelCallCount, $driveSearchQueryTranslationService->modelCallCount, 'a cached correction is not asked again');
    }

    public function testAnswersCachedUnderOlderRulesAreNotReadAndCachedTermsAreFilteredAgain(): void
    {
        $driveSearchQueryTranslationService = $this->createService();
        $this->assertStringContainsString('.' . DriveSearchQueryTranslationService::CACHE_VERSION . '.', $driveSearchQueryTranslationService->findCacheKeyOfQuery('lernkraten'));
        // an answer of 2.10.0 under the unversioned key: not read
        $driveSearchQueryTranslationService->cachedValuesByKey[str_replace(DriveSearchQueryTranslationService::CACHE_VERSION . '.', '', $driveSearchQueryTranslationService->findCacheKeyOfQuery('lernkraten'))] = ['learning cards', 'Lernkarten'];
        $this->assertTrue($driveSearchQueryTranslationService->translateQuery('lernkraten', true)->isPending);
        // a cached term equal to the query is dropped when read
        $driveSearchQueryTranslationService->cachedValuesByKey[$driveSearchQueryTranslationService->findCacheKeyOfQuery('e-bike leasing')] = ['E-Bike-Leasing', 'bicycle leasing'];
        $this->assertSame(['bicycle leasing'], $driveSearchQueryTranslationService->translateQuery('e-bike leasing')->terms);
    }
}
