<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents;

use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Drives\AgentDriveFindRequest;
use DDD\Domain\AI\Entities\Drives\AgentDriveFindResult;
use DDD\Domain\AI\Entities\Drives\AgentDriveMount;
use DDD\Domain\AI\Entities\Drives\AgentDriveMountSearch;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItem;
use DDD\Domain\CloudDrive\Services\AI\AgentDriveServiceCallsService;
use DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveFileFinderService;
use DDD\Domain\CloudDrive\Services\AI\MountSearches\CloudDriveAgentDriveMountSearchLoaderService;
use DDD\Domain\CloudDrive\Services\AI\MountSearches\Grouped\CloudDriveAgentDriveGroupedMountSearchLoaderService;
use DDD\Domain\CloudDrive\Services\AI\MountSearches\TimedOut\CloudDriveAgentDriveQuickAnsweringMountSearchLoaderService;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceResponse;
use DDD\Tests\CloudDrive\Unit\Agents\Support\CannedQuickAnsweringMountSearchLoaderService;
use DDD\Tests\CloudDrive\Unit\Agents\Support\PlainSpacesCloudDriveAgentDriveFileFinderService;
use PHPUnit\Framework\TestCase;

/**
 * `findFiles` over our spaces with a slow drive service (2.21.1): the search sends what is left of the call's deadline
 * (`deadlineMilliseconds`); hits whose passages came too late are kept and named (`PASSAGES_NOT_LOADED`); a search that
 * did not answer by the deadline is answered by one quick search by name (`NAMES_ONLY`, never an empty "not searched in
 * time" while the names answer); when that fails too the place stays timed out.
 */
class AgentDriveSlowServiceSearchTest extends TestCase
{
    public function testTheSearchSendsWhatIsLeftOfTheDeadline(): void
    {
        $agentDriveFindRequest = new AgentDriveFindRequest();
        self::assertNull(CloudDriveAgentDriveFileFinderService::findServiceDeadlineMilliseconds($agentDriveFindRequest), 'one place: no deadline');
        if (!property_exists($agentDriveFindRequest, 'searchDeadlineHr')) {
            self::markTestSkipped('ddd-agents without searchDeadlineHr');
        }
        $nowHr = hrtime(true);
        $agentDriveFindRequest->searchDeadlineHr = $nowHr + 8_000_000_000;
        self::assertSame(7000, CloudDriveAgentDriveFileFinderService::findServiceDeadlineMilliseconds($agentDriveFindRequest, $nowHr), '8 s left, 1 s kept for the way back');
        $agentDriveFindRequest->searchDeadlineHr = $nowHr + 1_500_000_000;
        self::assertSame(1200, CloudDriveAgentDriveFileFinderService::findServiceDeadlineMilliseconds($agentDriveFindRequest, $nowHr), 'a fifth kept of a short rest');
        $agentDriveFindRequest->searchDeadlineHr = $nowHr - 1_000_000_000;
        self::assertSame(500, CloudDriveAgentDriveFileFinderService::findServiceDeadlineMilliseconds($agentDriveFindRequest, $nowHr), 'never below the service\'s floor');

        $agentDriveFindRequest->searchDeadlineHr = hrtime(true) + 8_000_000_000;
        $contentParameters = CloudDriveAgentDriveMountSearchLoaderService::withServiceDeadline(['query' => 'report', 'limit' => 100, 'inContent' => true], $agentDriveFindRequest);
        self::assertGreaterThan(6500, $contentParameters['deadlineMilliseconds']);
        self::assertLessThanOrEqual(7000, $contentParameters['deadlineMilliseconds']);
        $driveServiceCall = CloudDriveAgentDriveGroupedMountSearchLoaderService::buildCrossSpaceSearchCall([11, 12], $contentParameters);
        self::assertSame($contentParameters['deadlineMilliseconds'], $driveServiceCall->query['deadlineMilliseconds'], 'the grouped request carries it');
        self::assertArrayNotHasKey('deadlineMilliseconds', CloudDriveAgentDriveMountSearchLoaderService::withServiceDeadline(['query' => 'report', 'inContent' => null], $agentDriveFindRequest), 'a search by name needs none');
        self::assertSame('7000', (string)AgentDriveServiceCallsService::buildSearchSpaceCall(11, ['query' => 'x', 'deadlineMilliseconds' => 7000])->query['deadlineMilliseconds']);
    }

    public function testHitsWhosePassagesCameTooLateAreKeptAndNamed(): void
    {
        $finder = new PlainSpacesCloudDriveAgentDriveFileFinderService();
        $callProvenance = new AgentToolCallProvenance();
        $agentDriveFindRequest = static::buildRequest();
        $driveMountSearchPlan = $finder->buildSearchPlan($callProvenance, static::buildMount('11', true), $agentDriveFindRequest);
        $driveNodeListPage = AgentDriveServiceCallsService::readSearchPage(new DriveServiceResponse(200, [], json_decode((string)json_encode([
            'items' => ['elements' => [
                ['id' => 1, 'driveSpaceId' => 11, 'name' => 'download-1.html', 'nodeType' => 'FILE', 'passage' => 'the yearly report', 'matchedBy' => 'WORDS'],
                ['id' => 2, 'driveSpaceId' => 11, 'name' => 'download-2.json', 'nodeType' => 'FILE', 'matchedBy' => 'WORDS', 'passageOmittedReason' => 'BUDGET', 'rerankScore' => 0.01],
            ]],
            'isContentSearchAvailable' => true,
        ]))));
        CloudDriveAgentDriveFileFinderService::fillNodesOfItems($driveNodeListPage);
        self::assertSame(1, CloudDriveAgentDriveFileFinderService::countHitsWithPassagesNotLoaded($driveNodeListPage));
        $itemWithoutPassage = $driveNodeListPage->items->getElements()[1];
        $itemWithoutPassage->rerankScore = 0.01;
        self::assertFalse(CloudDriveAgentDriveFileFinderService::isWeakContentHit($itemWithoutPassage, 0.3), 'the rerank judged its name only: it stays');

        $agentDriveFindResult = $finder->buildFindResultOfPlan($callProvenance, $agentDriveFindRequest, $driveMountSearchPlan, $driveNodeListPage);
        self::assertSame(2, $agentDriveFindResult->agentDriveFiles->count(), 'no hit dropped');
        if (property_exists($agentDriveFindResult, 'partialReason')) {
            self::assertSame(AgentDriveFindResult::PARTIAL_REASON_PASSAGES_NOT_LOADED, $agentDriveFindResult->partialReason);
        } else {
            self::assertStringContainsString('content passages of 1 hits not loaded in time', $agentDriveFindResult->placeLine);
        }
        self::assertSame(DriveNodeListItem::PASSAGE_OMITTED_REASON_BUDGET, $itemWithoutPassage->passageOmittedReason);
    }

    public function testAGroupThatDidNotAnswerIsAnsweredByOneSearchByName(): void
    {
        static::skipWithoutQuickAnswerPort();
        $finder = new PlainSpacesCloudDriveAgentDriveFileFinderService();
        $nameAnswer = new DriveServiceResponse(200, [], json_decode((string)json_encode([
            'items' => ['elements' => [
                ['id' => 1, 'driveSpaceId' => 11, 'name' => 'report-2026.pdf', 'nodeType' => 'FILE', 'matchedBy' => 'NAME'],
                ['id' => 2, 'driveSpaceId' => 12, 'name' => 'report-team.pdf', 'nodeType' => 'FILE', 'matchedBy' => 'NAME'],
            ]],
            'nextContinuation' => '2',
        ])));
        $quickLoader = new CannedQuickAnsweringMountSearchLoaderService($nameAnswer, $finder);
        $callProvenance = new AgentToolCallProvenance();
        $agentDriveFindRequest = static::buildRequest();
        [$ownMount, $teamMount] = [static::buildMount('11', true), static::buildMount('12', false)];
        $groupSearch = new AgentDriveMountSearch();
        $groupSearch->mountKey = 'clouddrive-group';
        $quickLoader->seedUnansweredGroup($callProvenance, $groupSearch, [
            $finder->buildSearchPlan($callProvenance, $ownMount, $agentDriveFindRequest),
            $finder->buildSearchPlan($callProvenance, $teamMount, $agentDriveFindRequest),
        ]);

        $ownResult = $quickLoader->completeTimedOutMountSearch($callProvenance, $ownMount, $agentDriveFindRequest, $groupSearch);
        $teamResult = $quickLoader->completeTimedOutMountSearch($callProvenance, $teamMount, $agentDriveFindRequest, $groupSearch);

        self::assertCount(1, $quickLoader->sentQuickCalls, 'one quick search for the group');
        $quickCall = $quickLoader->sentQuickCalls[0];
        self::assertSame('/search', $quickCall->path);
        self::assertSame('11,12', $quickCall->query['spaceIds']);
        self::assertArrayNotHasKey('inContent', $quickCall->query, 'by name only');
        self::assertArrayNotHasKey('deadlineMilliseconds', $quickCall->query);
        self::assertSame(['report-2026.pdf'], array_map(static fn ($agentDriveFile): string => $agentDriveFile->name, array_values($ownResult->agentDriveFiles->getElements())));
        self::assertSame(['report-team.pdf'], array_map(static fn ($agentDriveFile): string => $agentDriveFile->name, array_values($teamResult->agentDriveFiles->getElements())));
        self::assertSame(AgentDriveFindResult::PARTIAL_REASON_NAMES_ONLY, $ownResult->partialReason);
        self::assertNull($ownResult->continuation, 'a page of the name search is no page of the content search');
        self::assertNull($quickLoader->completeTimedOutMountSearch(new AgentToolCallProvenance(), $ownMount, $agentDriveFindRequest, $groupSearch), 'only the call that kept the group');
    }

    public function testWhenTheQuickSearchFailsTooThePlaceStaysTimedOut(): void
    {
        static::skipWithoutQuickAnswerPort();
        $finder = new PlainSpacesCloudDriveAgentDriveFileFinderService();
        $quickLoader = new CannedQuickAnsweringMountSearchLoaderService(null, $finder);
        $callProvenance = new AgentToolCallProvenance();
        $agentDriveFindRequest = static::buildRequest();
        [$ownMount, $teamMount] = [static::buildMount('11', true), static::buildMount('12', false)];
        $groupSearch = new AgentDriveMountSearch();
        $groupSearch->mountKey = 'clouddrive-group';
        $quickLoader->seedUnansweredGroup($callProvenance, $groupSearch, [
            $finder->buildSearchPlan($callProvenance, $ownMount, $agentDriveFindRequest),
            $finder->buildSearchPlan($callProvenance, $teamMount, $agentDriveFindRequest),
        ]);

        self::assertNull($quickLoader->completeTimedOutMountSearch($callProvenance, $ownMount, $agentDriveFindRequest, $groupSearch));
        self::assertNull($quickLoader->completeTimedOutMountSearch($callProvenance, $teamMount, $agentDriveFindRequest, $groupSearch));
        self::assertCount(1, $quickLoader->sentQuickCalls, 'a failed quick search is not sent again for the next mount');
    }

    public function testTheMostCapableLoaderServesTheStore(): void
    {
        static::skipWithoutQuickAnswerPort();
        $storeNames = array_map(
            static fn (string $loaderClass): string => (new \ReflectionClass($loaderClass))->newInstanceWithoutConstructor()->getStoreName(),
            [CloudDriveAgentDriveMountSearchLoaderService::class, CloudDriveAgentDriveGroupedMountSearchLoaderService::class, CloudDriveAgentDriveQuickAnsweringMountSearchLoaderService::class]
        );
        self::assertSame(['', '', 'clouddrive'], $storeNames, 'one loader per store: the quick-answering one beside ddd-agents 2.26.1');
    }

    protected static function skipWithoutQuickAnswerPort(): void
    {
        if (!interface_exists(CloudDriveAgentDriveMountSearchLoaderService::AGENT_DRIVE_TIMED_OUT_MOUNT_SEARCH_COMPLETER_CLASS)) {
            self::markTestSkipped('ddd-agents without the quick answer port (before 2.26.1)');
        }
    }

    protected static function buildRequest(): AgentDriveFindRequest
    {
        $agentDriveFindRequest = new AgentDriveFindRequest();
        $agentDriveFindRequest->query = 'report';
        $agentDriveFindRequest->limit = 100;
        return $agentDriveFindRequest;
    }

    protected static function buildMount(string $spaceKey, bool $isOwnDrive): AgentDriveMount
    {
        $agentDriveMount = new AgentDriveMount();
        $agentDriveMount->storeName = 'clouddrive';
        $agentDriveMount->spaceKey = $spaceKey;
        $agentDriveMount->isOwnDrive = $isOwnDrive;
        $agentDriveMount->mountName = $isOwnDrive ? '' : 'team';
        $agentDriveMount->title = 'Space ' . $spaceKey;
        return $agentDriveMount;
    }
}
