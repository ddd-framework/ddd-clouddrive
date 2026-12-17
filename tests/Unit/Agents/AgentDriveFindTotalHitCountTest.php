<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents;

use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Drives\AgentDriveFindRequest;
use DDD\Domain\AI\Entities\Drives\AgentDriveFindResult;
use DDD\Domain\AI\Entities\Drives\AgentDriveMount;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListPage;
use DDD\Domain\CloudDrive\Services\AI\AgentDriveServiceCallsService;
use DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveFileFinderService;
use DDD\Domain\CloudDrive\Services\AI\MountSearches\Grouped\CloudDriveAgentDriveGroupedMountSearchLoaderService;
use DDD\Domain\CloudDrive\Services\AI\MountSearches\TimedOut\CloudDriveAgentDriveQuickAnsweringMountSearchLoaderService;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceResponse;
use DDD\Tests\CloudDrive\Unit\Agents\Support\PlainSpacesCloudDriveAgentDriveFileFinderService;
use DDD\Tests\CloudDrive\Unit\Agents\Support\TotalHitCountCloudDriveAgentDriveFileFinderService;
use PHPUnit\Framework\TestCase;

/**
 * `findFiles` states the total of a place ("2 of 352 hits", ddd-agents 3.3.0): the first page of a place asks the drive
 * service for its place counts (`placeCounts=true`), the count of the searched place becomes the result's
 * `totalHitCount` (`isTotalHitCountAtLeast` for a lower bound); a count the service skipped stays unknown; a grouped
 * search across spaces carries the joint count once, so the sum per place is right; an older ddd-agents without the
 * fields gets nothing and no error.
 */
class AgentDriveFindTotalHitCountTest extends TestCase
{
    public function testTheFirstPageOfAPlaceAsksForItsCountsAndAContinuedPageDoesNot(): void
    {
        $finder = new PlainSpacesCloudDriveAgentDriveFileFinderService();
        $callProvenance = new AgentToolCallProvenance();

        $firstPlan = $finder->buildSearchPlan($callProvenance, static::buildMount('11'), static::buildRequest());
        $continuedPlan = $finder->buildSearchPlan($callProvenance, static::buildMount('11'), static::buildRequest(continuation: '20'));

        self::assertTrue($firstPlan->searchParameters['placeCounts']);
        self::assertNull($continuedPlan->searchParameters['placeCounts'], 'a space\'s continued page would make the service count every readable space again');
        self::assertArrayNotHasKey('placeCounts', CloudDriveAgentDriveQuickAnsweringMountSearchLoaderService::buildNamesOnlySearchParameters($firstPlan->searchParameters), 'a quick answer counts nothing');
        self::assertTrue(AgentDriveServiceCallsService::buildSearchSpaceCall(11, $firstPlan->searchParameters)->query['placeCounts']);
        self::assertTrue(CloudDriveAgentDriveGroupedMountSearchLoaderService::buildCrossSpaceSearchCall([11, 12], $firstPlan->searchParameters)->query['placeCounts'], 'the grouped first page asks through its plans');
    }

    public function testAKnownTotalIsTheCountOfTheSearchedPlace(): void
    {
        $finder = new TotalHitCountCloudDriveAgentDriveFileFinderService();
        $callProvenance = new AgentToolCallProvenance();
        $agentDriveFindRequest = static::buildRequest();
        $driveMountSearchPlan = $finder->buildSearchPlan($callProvenance, static::buildMount('11'), $agentDriveFindRequest);
        $driveNodeListPage = static::readPage([
            'scope' => ['kind' => 'SPACE', 'driveSpaceId' => 11],
            'placeCounts' => ['elements' => [
                ['kind' => 'SPACE', 'driveSpaceId' => 11, 'count' => 352, 'isAtLeast' => false],
                ['kind' => 'ALL_SPACES', 'count' => 900, 'isAtLeast' => false],
            ]],
        ]);

        self::assertSame(352, $driveNodeListPage->totalHitCount, 'the space searched, not every space');
        $agentDriveFindResult = $finder->buildFindResultOfPlan($callProvenance, $agentDriveFindRequest, $driveMountSearchPlan, $driveNodeListPage);

        self::assertSame(2, $agentDriveFindResult->agentDriveFiles->count());
        self::assertSame(352, $agentDriveFindResult->totalHitCount);
        self::assertFalse($agentDriveFindResult->isTotalHitCountAtLeast);
    }

    public function testACountAtTheCandidateLimitIsALowerBound(): void
    {
        $finder = new TotalHitCountCloudDriveAgentDriveFileFinderService();
        $callProvenance = new AgentToolCallProvenance();
        $agentDriveFindRequest = static::buildRequest();
        $driveMountSearchPlan = $finder->buildSearchPlan($callProvenance, static::buildMount('11'), $agentDriveFindRequest);
        $driveNodeListPage = static::readPage([
            'scope' => ['kind' => 'FOLDER', 'driveSpaceId' => 11, 'folderNodeId' => 5],
            'placeCounts' => ['elements' => [
                ['kind' => 'FOLDER', 'driveSpaceId' => 11, 'folderNodeId' => 5, 'count' => 400, 'isAtLeast' => true],
                ['kind' => 'SPACE', 'driveSpaceId' => 11, 'count' => 400, 'isAtLeast' => true],
            ]],
        ]);

        $agentDriveFindResult = $finder->buildFindResultOfPlan($callProvenance, $agentDriveFindRequest, $driveMountSearchPlan, $driveNodeListPage);

        self::assertSame(400, $agentDriveFindResult->totalHitCount);
        self::assertTrue($agentDriveFindResult->isTotalHitCountAtLeast, 'the heading reads "at least 400"');
    }

    public function testACountTheServiceSkippedStaysUnknown(): void
    {
        $finder = new TotalHitCountCloudDriveAgentDriveFileFinderService();
        $callProvenance = new AgentToolCallProvenance();
        $agentDriveFindRequest = static::buildRequest();
        $driveMountSearchPlan = $finder->buildSearchPlan($callProvenance, static::buildMount('11'), $agentDriveFindRequest);

        foreach ([
            'past the budget' => ['scope' => ['kind' => 'SPACE', 'driveSpaceId' => 11], 'skippedStages' => ['PLACE_COUNTS']],
            'skipped beside counts' => ['skippedStages' => ['FACETS', 'PLACE_COUNTS'], 'placeCounts' => ['elements' => [['kind' => 'SPACE', 'driveSpaceId' => 11, 'count' => 3]]]],
            'not counted' => ['scope' => ['kind' => 'SPACE', 'driveSpaceId' => 11], 'placeCounts' => ['elements' => [['kind' => 'SPACE', 'driveSpaceId' => 11, 'count' => null]]]],
            'an older service' => [],
        ] as $caseName => $answerFields) {
            $driveNodeListPage = static::readPage($answerFields);
            self::assertNull($driveNodeListPage->totalHitCount, $caseName);
            $agentDriveFindResult = $finder->buildFindResultOfPlan($callProvenance, $agentDriveFindRequest, $driveMountSearchPlan, $driveNodeListPage);
            self::assertNull($agentDriveFindResult->totalHitCount, $caseName);
            self::assertFalse($agentDriveFindResult->isTotalHitCountAtLeast, $caseName);
        }
    }

    public function testHitsFilteredHereHaveNoTotalOfTheService(): void
    {
        $finder = new TotalHitCountCloudDriveAgentDriveFileFinderService();
        $callProvenance = new AgentToolCallProvenance();
        $taggedRequest = static::buildRequest();
        $taggedRequest->tags = ['invoice'];
        $foldersRequest = static::buildRequest();
        $foldersRequest->kinds = [AgentDriveFindRequest::KIND_FOLDER];
        $familyRequest = static::buildRequest();
        $familyRequest->kinds = [array_key_first(CloudDriveAgentDriveFileFinderService::FAMILIES_BY_KIND)];

        self::assertFalse(CloudDriveAgentDriveFileFinderService::isHitCountOfService($taggedRequest, $finder->buildSearchPlan($callProvenance, static::buildMount('11'), $taggedRequest)), 'tags are filtered here');
        self::assertFalse(CloudDriveAgentDriveFileFinderService::isHitCountOfService($foldersRequest, $finder->buildSearchPlan($callProvenance, static::buildMount('11'), $foldersRequest)), 'FOLDER with words is filtered here');
        self::assertTrue(CloudDriveAgentDriveFileFinderService::isHitCountOfService($familyRequest, $finder->buildSearchPlan($callProvenance, static::buildMount('11'), $familyRequest)), 'the service filters families');
        $extensionRequest = static::buildRequest('report *.pdf');
        self::assertFalse(CloudDriveAgentDriveFileFinderService::isHitCountOfService($extensionRequest, $finder->buildSearchPlan($callProvenance, static::buildMount('11'), $extensionRequest)), 'the ending is checked here');
    }

    public function testAGroupedSearchCarriesTheJointCountOnceSoTheSumPerPlaceIsRight(): void
    {
        $answer = json_decode((string)json_encode([
            'items' => ['elements' => [
                ['id' => 1, 'driveSpaceId' => 12, 'name' => 'report-a.pdf', 'nodeType' => 'FILE'],
                ['id' => 2, 'driveSpaceId' => 11, 'name' => 'report-b.pdf', 'nodeType' => 'FILE'],
            ]],
            'nextContinuation' => '2',
            'placeCounts' => ['elements' => [['kind' => 'ALL_SPACES', 'count' => 57, 'isAtLeast' => false]]],
        ]));

        $pagesBySpaceId = CloudDriveAgentDriveGroupedMountSearchLoaderService::splitCrossSpaceAnswerIntoPages(new DriveServiceResponse(200, [], $answer), [11, 12, 13]);

        self::assertSame([57, 0, 0], array_map(static fn (DriveNodeListPage $driveNodeListPage): ?int => $driveNodeListPage->totalHitCount, array_values($pagesBySpaceId)));

        $answer->skippedStages = ['PLACE_COUNTS'];
        $skippedPagesBySpaceId = CloudDriveAgentDriveGroupedMountSearchLoaderService::splitCrossSpaceAnswerIntoPages(new DriveServiceResponse(200, [], $answer), [11, 12]);
        self::assertSame([null, null], array_map(static fn (DriveNodeListPage $driveNodeListPage): ?int => $driveNodeListPage->totalHitCount, array_values($skippedPagesBySpaceId)), 'skipped: unknown on every page, never 0');
    }

    public function testAnOlderDddAgentsWithoutTheFieldsGetsNothingAndNoError(): void
    {
        $agentDriveFindResult = new AgentDriveFindResult();
        if (property_exists($agentDriveFindResult, 'totalHitCount')) {
            self::markTestSkipped('the installed ddd-agents has the total fields (3.3.0+)');
        }

        CloudDriveAgentDriveFileFinderService::applyTotalHitCount($agentDriveFindResult, 352, true);
        self::assertFalse(property_exists($agentDriveFindResult, 'totalHitCount'), 'no field made up');

        $finder = new PlainSpacesCloudDriveAgentDriveFileFinderService();
        $callProvenance = new AgentToolCallProvenance();
        $agentDriveFindRequest = static::buildRequest();
        $driveMountSearchPlan = $finder->buildSearchPlan($callProvenance, static::buildMount('11'), $agentDriveFindRequest);
        $foundResult = $finder->buildFindResultOfPlan($callProvenance, $agentDriveFindRequest, $driveMountSearchPlan, static::readPage([
            'placeCounts' => ['elements' => [['kind' => 'SPACE', 'driveSpaceId' => 11, 'count' => 352]]],
        ]));
        self::assertSame(2, $foundResult->agentDriveFiles->count());
        self::assertFalse(property_exists($foundResult, 'totalHitCount'));
    }

    /** @param array<string, mixed> $answerFields */
    protected static function readPage(array $answerFields): DriveNodeListPage
    {
        $driveNodeListPage = AgentDriveServiceCallsService::readSearchPage(new DriveServiceResponse(200, [], json_decode((string)json_encode([
            'items' => ['elements' => [
                ['id' => 1, 'driveSpaceId' => 11, 'name' => 'report-2026.pdf', 'nodeType' => 'FILE'],
                ['id' => 2, 'driveSpaceId' => 11, 'name' => 'report-team.pdf', 'nodeType' => 'FILE'],
            ]],
            'nextContinuation' => '2',
            ...$answerFields,
        ]))));
        CloudDriveAgentDriveFileFinderService::fillNodesOfItems($driveNodeListPage);
        return $driveNodeListPage;
    }

    protected static function buildRequest(string $query = 'report', ?string $continuation = null): AgentDriveFindRequest
    {
        $agentDriveFindRequest = new AgentDriveFindRequest();
        $agentDriveFindRequest->query = $query;
        $agentDriveFindRequest->limit = 2;
        $agentDriveFindRequest->continuation = $continuation;
        return $agentDriveFindRequest;
    }

    protected static function buildMount(string $spaceKey): AgentDriveMount
    {
        $agentDriveMount = new AgentDriveMount();
        $agentDriveMount->storeName = 'clouddrive';
        $agentDriveMount->spaceKey = $spaceKey;
        $agentDriveMount->isOwnDrive = true;
        $agentDriveMount->mountName = '';
        $agentDriveMount->title = 'Space ' . $spaceKey;
        return $agentDriveMount;
    }
}
