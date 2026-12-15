<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Core;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItem;
use PHPUnit\Framework\TestCase;

/**
 * A content hit whose passage the drive service left out (read too late, past the read cap, past the page's passage
 * hits) was found in its text: it is no facts-only hit, so it keeps its rank and is not named a description match.
 */
class DriveNodeListItemFactsOnlyHitTest extends TestCase
{
    public function testAHitWithoutPassageAndWithoutReasonIsAFactsOnlyHit(): void
    {
        $driveNodeListItem = new DriveNodeListItem();
        $driveNodeListItem->matchedBy = DriveNodeListItem::MATCHED_BY_WORDS;
        $this->assertTrue($driveNodeListItem->isFactsOnlyHit());
    }

    public function testAHitWhosePassageWasLeftOutIsNoFactsOnlyHit(): void
    {
        foreach ([DriveNodeListItem::PASSAGE_OMITTED_REASON_BUDGET, DriveNodeListItem::PASSAGE_OMITTED_REASON_READ_CAP, DriveNodeListItem::PASSAGE_OMITTED_REASON_PAGE_LIMIT] as $passageOmittedReason) {
            $driveNodeListItem = new DriveNodeListItem();
            $driveNodeListItem->matchedBy = DriveNodeListItem::MATCHED_BY_MEANING;
            $driveNodeListItem->passageOmittedReason = $passageOmittedReason;
            $this->assertFalse($driveNodeListItem->isFactsOnlyHit(), $passageOmittedReason);
        }
    }

    public function testAHitWithAPassageIsNoFactsOnlyHit(): void
    {
        $driveNodeListItem = new DriveNodeListItem();
        $driveNodeListItem->matchedBy = DriveNodeListItem::MATCHED_BY_WORDS;
        $driveNodeListItem->passage = 'a passage of the text';
        $this->assertFalse($driveNodeListItem->isFactsOnlyHit());
    }
}
