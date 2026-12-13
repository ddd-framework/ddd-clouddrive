<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents;

use DDD\Domain\AI\Entities\Drives\AgentDriveFile;
use DDD\Domain\AI\Entities\Drives\AgentDriveTextRanges;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItem;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveTextRange;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveTextRanges;
use DDD\Domain\CloudDrive\Services\AI\AgentDriveServiceCallsService;
use DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveFileFinderService;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceResponse;
use DDD\Tests\CloudDrive\Unit\Agents\Fixtures\RankedAgentDriveFile;
use PHPUnit\Framework\TestCase;

/**
 * What the agent's file search widget reads from a drive hit: rank class and score, the matched part, page kind and
 * line, the marked ranges of name and passage, the below-the-cut mark; per answer the count of weaker hits and what
 * the search covered. An older ddd-agents without those fields gets none of them.
 */
class AgentDriveFinderSearchRankingTest extends TestCase
{
    public function testAHitCarriesWhyAndWhereItMatched(): void
    {
        $agentDriveFile = property_exists(AgentDriveFile::class, 'rankClass') ? new AgentDriveFile() : new RankedAgentDriveFile();
        $driveNodeListItem = new DriveNodeListItem();
        $driveNodeListItem->matchedBy = DriveNodeListItem::MATCHED_BY_WORDS;
        $driveNodeListItem->matchedPart = DriveNodeListItem::MATCHED_PART_PASSAGE;
        $driveNodeListItem->rankClass = DriveNodeListItem::RANK_CLASS_PHRASE;
        $driveNodeListItem->searchScore = 0.42;
        $driveNodeListItem->passage = 'the notice period of three months';
        $driveNodeListItem->page = 3;
        $driveNodeListItem->pageKind = DriveNodeListItem::PAGE_KIND_SLIDE;
        $driveNodeListItem->isBelowCut = true;
        $driveNodeListItem->nameHighlights = new DriveTextRanges();
        $nameRange = DriveTextRange::create(0, 5);
        $driveNodeListItem->nameHighlights->add($nameRange);
        $driveNodeListItem->passageHighlights = new DriveTextRanges();
        $passageRange = DriveTextRange::create(4, 6);
        $driveNodeListItem->passageHighlights->add($passageRange);

        CloudDriveAgentDriveFileFinderService::applyContentMatches($agentDriveFile, $driveNodeListItem);

        self::assertSame(DriveNodeListItem::RANK_CLASS_PHRASE, $agentDriveFile->rankClass);
        self::assertSame(0.42, $agentDriveFile->searchScore);
        self::assertSame(DriveNodeListItem::MATCHED_PART_PASSAGE, $agentDriveFile->matchedPart);
        self::assertSame(DriveNodeListItem::PAGE_KIND_SLIDE, $agentDriveFile->matchedPageKind);
        self::assertTrue($agentDriveFile->isBelowCut);
        if (class_exists(AgentDriveTextRanges::class)) {
            self::assertSame(1, $agentDriveFile->nameHighlights->count());
            self::assertSame(4, $agentDriveFile->passageHighlights->first()->start);
        } else {
            self::assertNull($agentDriveFile->nameHighlights, 'an older ddd-agents has no ranges');
        }
    }

    public function testAnUnknownRankClassIsNotPassedOn(): void
    {
        $agentDriveFile = property_exists(AgentDriveFile::class, 'rankClass') ? new AgentDriveFile() : new RankedAgentDriveFile();
        $driveNodeListItem = new DriveNodeListItem();
        $driveNodeListItem->matchedBy = DriveNodeListItem::MATCHED_BY_NAME;
        $driveNodeListItem->rankClass = 'SOMETHING_NEW';

        CloudDriveAgentDriveFileFinderService::applyContentMatches($agentDriveFile, $driveNodeListItem);

        self::assertNull($agentDriveFile->rankClass);
        self::assertNull($agentDriveFile->matchedPageKind, 'no page, no page kind');
    }

    public function testTheSearchPageCarriesTheCountBelowTheCutAndTheScope(): void
    {
        $answer = json_decode('{"items": [], "driveNodes": [], "belowCutCount": 7, "scope": {"kind": "FOLDER", "driveSpaceId": 3, "folderNodeId": 9, "includesSubfolders": true}}');

        $driveNodeListPage = AgentDriveServiceCallsService::readSearchPage(new DriveServiceResponse(200, [], $answer));

        self::assertSame(7, $driveNodeListPage->belowCutCount);
        self::assertSame('FOLDER', $driveNodeListPage->scopeKind);
    }

    public function testAnOlderServiceSendsNeitherCountNorScope(): void
    {
        $driveNodeListPage = AgentDriveServiceCallsService::readSearchPage(new DriveServiceResponse(200, [], json_decode('{"items": [], "driveNodes": []}')));

        self::assertSame(0, $driveNodeListPage->belowCutCount);
        self::assertNull($driveNodeListPage->scopeKind);
    }
}
