<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive;

use DDD\Domain\Base\Repo\DB\Doctrine\DoctrineQueryBuilder;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListQuery;
use DDD\Domain\CloudDrive\Services\DriveNodesService;
use DDD\Infrastructure\Base\DateTime\Date;
use DDD\Infrastructure\Exceptions\BadRequestException;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

/**
 * The search filters of a space's node search ({@see DriveNodesService::applySearchFilters()}): change window, size
 * range (files only), below a folder with its subfolders, and a search without words.
 */
class DriveNodeSearchFiltersTest extends TestCase
{
    public function testTheChangeWindowCoversWholeDays(): void
    {
        $driveNodeListQuery = new DriveNodeListQuery();
        $driveNodeListQuery->modifiedFrom = Date::fromString('2026-11-01');
        $driveNodeListQuery->modifiedTo = Date::fromString('2026-11-30');
        $queryBuilder = $this->createQueryBuilder();
        DriveNodesService::applySearchFilters($queryBuilder, 'node', $driveNodeListQuery);

        self::assertSame('COALESCE(node.updated, node.created) >= :modifiedFrom AND COALESCE(node.updated, node.created) <= :modifiedTo', (string)$queryBuilder->getDQLPart('where'), 'a node never changed counts by its creation');
        self::assertSame('2026-11-01 00:00:00', $queryBuilder->getParameter('modifiedFrom')?->getValue());
        self::assertSame('2026-11-30 23:59:59', $queryBuilder->getParameter('modifiedTo')?->getValue());
    }

    public function testASizeRangeKeepsFilesOnly(): void
    {
        $driveNodeListQuery = new DriveNodeListQuery();
        $driveNodeListQuery->minSizeBytes = 1000;
        $driveNodeListQuery->maxSizeBytes = 5000;
        $queryBuilder = $this->createQueryBuilder();
        DriveNodesService::applySearchFilters($queryBuilder, 'node', $driveNodeListQuery);

        self::assertSame('node.nodeType = :sizeNodeType AND node.sizeBytes >= :minSizeBytes AND node.sizeBytes <= :maxSizeBytes', (string)$queryBuilder->getDQLPart('where'));
        self::assertSame(DriveNode::NODE_TYPE_FILE, $queryBuilder->getParameter('sizeNodeType')?->getValue(), 'folders and links have no size and drop out');
        self::assertSame(1000, $queryBuilder->getParameter('minSizeBytes')?->getValue());
    }

    public function testEveryNamedTagMustBeAmongTheNodesTags(): void
    {
        $driveNodeListQuery = new DriveNodeListQuery();
        $driveNodeListQuery->tags = ['Logo', '2026_a'];
        self::assertTrue($driveNodeListQuery->hasSearchFilters());
        $queryBuilder = $this->createQueryBuilder();
        DriveNodesService::applySearchFilters($queryBuilder, 'node', $driveNodeListQuery);

        self::assertSame('node.tags LIKE :tagPattern0 AND node.tags LIKE :tagPattern1', (string)$queryBuilder->getDQLPart('where'));
        self::assertSame('%,logo,%', $queryBuilder->getParameter('tagPattern0')?->getValue(), 'stored lower case between commas');
        self::assertSame('%,2026\_a,%', $queryBuilder->getParameter('tagPattern1')?->getValue(), 'a LIKE wildcard in a tag is escaped');
    }

    public function testANegativeSizeIsRefused(): void
    {
        $driveNodeListQuery = new DriveNodeListQuery();
        $driveNodeListQuery->maxSizeBytes = -1;
        $this->expectException(BadRequestException::class);
        DriveNodesService::applySearchFilters($this->createQueryBuilder(), 'node', $driveNodeListQuery);
    }

    public function testInFolderTakesEveryFolderBelowIt(): void
    {
        // 10 → 11 → 13, 10 → 12; 20 is elsewhere
        $subtreeIds = DriveNodesService::collectSubtreeIds(10, [10 => [11, 12], 11 => [13], 1 => [10, 20]]);
        self::assertSame([10, 11, 12, 13], $subtreeIds);

        $driveNodeListQuery = new DriveNodeListQuery();
        $driveNodeListQuery->belowFolderNodeId = 10;
        $queryBuilder = $this->createQueryBuilder();
        DriveNodesService::applySearchFilters($queryBuilder, 'node', $driveNodeListQuery, $subtreeIds);

        self::assertSame('node.parentNodeId IN (:belowFolderNodeIds)', (string)$queryBuilder->getDQLPart('where'));
        self::assertSame([10, 11, 12, 13], $queryBuilder->getParameter('belowFolderNodeIds')?->getValue());
    }

    public function testASearchWithoutWordsButWithAFilterIsNoPlainListing(): void
    {
        $driveNodeListQuery = new DriveNodeListQuery();
        self::assertTrue($driveNodeListQuery->isPlainFolderListing());
        self::assertTrue($driveNodeListQuery->isUnfiltered());

        $driveNodeListQuery->minSizeBytes = 1;
        self::assertNull($driveNodeListQuery->nameQuery);
        self::assertFalse($driveNodeListQuery->isPlainFolderListing(), 'a filter alone runs the filtered search');
        self::assertFalse($driveNodeListQuery->isUnfiltered());
    }

    public function testTheReportedFiltersAreTheOnesTheRouteTakes(): void
    {
        self::assertSame(['modifiedFrom', 'modifiedTo', 'createdFrom', 'createdTo', 'minSizeBytes', 'maxSizeBytes', 'inFolderId'], DriveNodeListQuery::SEARCH_FILTERS);
        self::assertNotContains('types', DriveNodeListQuery::SEARCH_FILTERS, 'file types go by family on this route');
    }

    protected function createQueryBuilder(): DoctrineQueryBuilder
    {
        return new DoctrineQueryBuilder($this->createMock(EntityManagerInterface::class));
    }
}
