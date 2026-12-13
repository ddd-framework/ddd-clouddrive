<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Core\QueryTranslation;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchRequest;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchResult;
use PHPUnit\Framework\TestCase;

/**
 * The host's query translation: off without a model, only short queries, cached per query, bounded by the deadline
 * (past it: no terms and the reason DEADLINE), the query itself never among the terms.
 */
class DriveSearchQueryTranslationTest extends TestCase
{
    protected function createService(): RecordingDriveSearchQueryTranslationService
    {
        $driveSearchQueryTranslationService = new RecordingDriveSearchQueryTranslationService();
        $driveSearchQueryTranslationService->settings = ['model' => 'cheap-text-model', 'deadlineMilliseconds' => 300];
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

        $secondTranslation = $driveSearchQueryTranslationService->translateQuery('auge');
        $this->assertSame(['eye', 'eyes'], $secondTranslation->terms);
        $this->assertTrue($secondTranslation->isCached);
        $this->assertSame(1, $driveSearchQueryTranslationService->modelCallCount);
    }

    public function testNoModelLongQueryAndLiteralSearchAreNotTranslated(): void
    {
        $driveSearchQueryTranslationService = $this->createService();
        $this->assertSame([], $driveSearchQueryTranslationService->translateQuery('was gibt es bei der Aktion')->terms);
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

    public function testSlowModelLeavesTheSearchWithoutTranslationsAndSaysSo(): void
    {
        $driveSearchQueryTranslationService = $this->createService();
        $driveSearchQueryTranslationService->settings['deadlineMilliseconds'] = 60;
        $driveSearchQueryTranslationService->modelDelayMilliseconds = 80;
        $driveSearchRequest = new DriveSearchRequest();
        $driveSearchRequest->query = 'auge';
        $driveSearchRequest->inContent = true;
        $startedAt = hrtime(true);
        $skippedReason = $driveSearchQueryTranslationService->applyToRequest($driveSearchRequest);
        $this->assertLessThan(500, (hrtime(true) - $startedAt) / 1_000_000);
        $this->assertSame(DriveSearchResult::QUERY_TRANSLATION_SKIPPED_DEADLINE, $skippedReason);
        $this->assertSame([], $driveSearchRequest->translatedTerms);
        $this->assertSame([], $driveSearchQueryTranslationService->cachedTermsByKey);
    }

    public function testFailedModelCallIsNamed(): void
    {
        $driveSearchQueryTranslationService = $this->createService();
        $driveSearchQueryTranslationService->modelTerms = null;
        $this->assertSame(DriveSearchResult::QUERY_TRANSLATION_SKIPPED_FAILED, $driveSearchQueryTranslationService->translateQuery('auge')->skippedReason);
    }
}
