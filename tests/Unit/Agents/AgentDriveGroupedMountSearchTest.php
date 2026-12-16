<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents;

use DDD\Domain\CloudDrive\Services\AI\MountSearches\CloudDriveAgentDriveMountSearchLoaderService;
use DDD\Domain\CloudDrive\Services\AI\MountSearches\Grouped\CloudDriveAgentDriveGroupedMountSearchLoaderService;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceResponse;
use PHPUnit\Framework\TestCase;

/**
 * `findFiles` over many spaces of ours: the first page goes out as ONE search across the spaces (`GET /search` with
 * `spaceIds`), and its answer is split into one page per space, so every place keeps its own hits. The continued page
 * of such a group is one request too (`isGroupableContinuation()`, ddd-agents 2.28.0): AgentDriveContinuedGroupSearchTest.
 */
class AgentDriveGroupedMountSearchTest extends TestCase
{
    protected function setUp(): void
    {
        if (!interface_exists('DDD\\Domain\\AI\\Services\\Drives\\AgentDriveMountSearchLoader')
            || !interface_exists('DDD\\Domain\\AI\\Services\\Drives\\AgentDriveGroupedMountSearchLoader')) {
            self::markTestSkipped('ddd-agents without the grouped mount search port (before 2.25.2)');
        }
    }

    public function testTheCrossSpaceCallCarriesTheSpacesAndTheSpaceSearchsParameters(): void
    {
        $driveServiceCall = CloudDriveAgentDriveGroupedMountSearchLoaderService::buildCrossSpaceSearchCall([11, 12, 13], [
            'query' => 'Stornobedingung',
            'limit' => 20,
            'inContent' => true,
            'includeSystem' => false,
            'continuation' => null,
            'kinds' => null,
        ]);

        self::assertSame('GET', $driveServiceCall->method);
        self::assertSame('/search', $driveServiceCall->path);
        self::assertSame('11,12,13', $driveServiceCall->query['spaceIds']);
        self::assertSame('Stornobedingung', $driveServiceCall->query['query']);
        self::assertSame(20, $driveServiceCall->query['limit']);
        self::assertTrue($driveServiceCall->query['inContent']);
        self::assertArrayNotHasKey('continuation', $driveServiceCall->query, 'a space\'s own continuation is not one of the joint search: a continued group sets the joint one on the call afterwards (AgentDriveContinuedGroupSearchTest)');
    }

    public function testTheAnswerIsSplitIntoOnePagePerSpace(): void
    {
        $answer = json_decode('{"items": {"elements": ['
            . '{"id": 1, "driveSpaceId": 12, "name": "agb.pdf", "kind": "FILE"},'
            . '{"id": 2, "driveSpaceId": 11, "name": "storno.pdf", "kind": "FILE"},'
            . '{"id": 3, "driveSpaceId": 12, "name": "preise.pdf", "kind": "FILE"}'
            . ']}, "nextContinuation": "3", "isContentSearchAvailable": true, "belowCutCount": 2}');

        $pagesBySpaceId = CloudDriveAgentDriveGroupedMountSearchLoaderService::splitCrossSpaceAnswerIntoPages(new DriveServiceResponse(200, [], $answer), [11, 12, 13]);

        self::assertSame([11, 12, 13], array_keys($pagesBySpaceId), 'every space of the group has its page, also one without a hit');
        self::assertSame(1, $pagesBySpaceId[11]->items->count());
        self::assertSame(2, $pagesBySpaceId[12]->items->count());
        self::assertSame(0, $pagesBySpaceId[13]->items->count());
        self::assertSame(2, $pagesBySpaceId[12]->driveNodes->count(), 'the nodes are built from the items');
        self::assertSame('2', $pagesBySpaceId[12]->nextContinuation, 'more exist: each space goes on behind its hits (a grouped call replaces it with the joint continuation, splitCrossSpaceAnswerIntoContinuedPages())');
        self::assertSame('0', $pagesBySpaceId[13]->nextContinuation);
        self::assertTrue($pagesBySpaceId[13]->isContentSearchAvailable);
        self::assertSame(2, $pagesBySpaceId[11]->belowCutCount, 'the count below the cut is named once');
        self::assertSame(0, $pagesBySpaceId[12]->belowCutCount);
    }

    public function testAnAnswerThatDidNotSearchEverySpaceIsNotUsed(): void
    {
        $answer = json_decode('{"items": {"elements": []}, "isCut": true}');

        self::assertNull(CloudDriveAgentDriveGroupedMountSearchLoaderService::splitCrossSpaceAnswerIntoPages(new DriveServiceResponse(200, [], $answer), [11, 12]));
    }

    public function testOnlyTheGroupedLoaderServesTheStore(): void
    {
        $groupedLoaderReflection = new \ReflectionClass(CloudDriveAgentDriveGroupedMountSearchLoaderService::class);
        $plainLoaderReflection = new \ReflectionClass(CloudDriveAgentDriveMountSearchLoaderService::class);

        // beside ddd-agents 2.26.1 the quick-answering subclass serves the store (AgentDriveSlowServiceSearchTest)
        self::assertSame(interface_exists(CloudDriveAgentDriveMountSearchLoaderService::AGENT_DRIVE_TIMED_OUT_MOUNT_SEARCH_COMPLETER_CLASS) ? '' : 'clouddrive', $groupedLoaderReflection->newInstanceWithoutConstructor()->getStoreName());
        self::assertSame('', $plainLoaderReflection->newInstanceWithoutConstructor()->getStoreName(), 'beside the grouped port the plain loader steps back: one loader per store');
    }
}
