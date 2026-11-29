<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive;

use DDD\Domain\Base\Repo\DB\Doctrine\DoctrineQueryBuilder;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Services\DriveNodesService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

/**
 * The name search of the drive ({@see DriveNodesService::searchNodesByName()}): every word of the query has to be in
 * the name, in any order, and files come before folders.
 */
class DriveNodeNameSearchTest extends TestCase
{
    public function testEveryWordOfTheQueryIsMatchedOnItsOwn(): void
    {
        $queryBuilder = $this->createQueryBuilder();
        DriveNodesService::applyNameSearch($queryBuilder, 'node', DriveNode::foldName('  Bericht   Q3 '));

        self::assertSame('node.nameFolded LIKE :foldedQueryWord0 AND node.nameFolded LIKE :foldedQueryWord1', (string)$queryBuilder->getDQLPart('where'), '"q3 bericht" finds "Bericht Q3.pdf" and "Q3 – Bericht final.docx"');
        self::assertSame('%bericht%', $queryBuilder->getParameter('foldedQueryWord0')?->getValue());
        self::assertSame('%q3%', $queryBuilder->getParameter('foldedQueryWord1')?->getValue());
    }

    public function testTheWordsAreFoldedLikeTheStoredNamesAndTakenLiterally(): void
    {
        $queryBuilder = $this->createQueryBuilder();
        DriveNodesService::applyNameSearch($queryBuilder, 'node', DriveNode::foldName('Übersicht 100%_fertig übersicht'));

        self::assertCount(2, $queryBuilder->getParameters(), 'a word given twice is one condition');
        self::assertSame('%' . DriveNode::foldName('Übersicht') . '%', $queryBuilder->getParameter('foldedQueryWord0')?->getValue());
        self::assertSame('%100\%\_fertig%', $queryBuilder->getParameter('foldedQueryWord1')?->getValue(), 'the wildcards of LIKE are no wildcards of the search');
    }

    public function testFilesComeBeforeFoldersThenTheName(): void
    {
        $queryBuilder = $this->createQueryBuilder();
        DriveNodesService::applyNameSearch($queryBuilder, 'node', 'plan');

        $orderByParts = array_map('strval', $queryBuilder->getDQLPart('orderBy'));
        // the node types sort by their names: FILE, FOLDER, LINK
        self::assertSame(['node.nodeType ASC', 'node.nameSlot ASC'], $orderByParts);
        self::assertLessThan(0, strcmp(DriveNode::NODE_TYPE_FILE, DriveNode::NODE_TYPE_FOLDER));
        self::assertLessThan(0, strcmp(DriveNode::NODE_TYPE_FOLDER, DriveNode::NODE_TYPE_LINK));
    }

    public function testAVeryLongQueryIsCutToItsFirstWords(): void
    {
        $queryBuilder = $this->createQueryBuilder();
        DriveNodesService::applyNameSearch($queryBuilder, 'node', 'a b c d e f g h i j k');

        self::assertCount(DriveNodesService::MAX_NAME_SEARCH_WORDS, $queryBuilder->getParameters());
        self::assertNull($queryBuilder->getParameter('foldedQueryWord' . DriveNodesService::MAX_NAME_SEARCH_WORDS));
    }

    protected function createQueryBuilder(): DoctrineQueryBuilder
    {
        return new DoctrineQueryBuilder($this->createMock(EntityManagerInterface::class));
    }
}
