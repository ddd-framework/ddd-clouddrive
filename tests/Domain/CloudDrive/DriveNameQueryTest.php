<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveNameQuery;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodes;
use DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveFileFinderService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * The stem-tolerant name match of findFiles in a space of ours: a long word finds a name word of the same stem or the
 * head of a compound, the counter-examples (other words of the same five letters, short words) find nothing, every word
 * must match, and exact hits come before stem hits.
 */
class DriveNameQueryTest extends TestCase
{
    public function testAWordFindsANameOfTheSameStemOrCompoundHead(): void
    {
        self::assertGreaterThan(0, DriveNameQuery::fromQuery('Fahrtdaten')->scoreName('fahrten-gross.csv'), 'fahrt|daten ~ fahrt|en');
        self::assertGreaterThan(0, DriveNameQuery::fromQuery('Rechnungen')->scoreName('Rechnung 03.pdf'), 'an inflection ending');
        self::assertGreaterThan(0, DriveNameQuery::fromQuery('Gehaltsliste')->scoreName('Gehalt 2026.xlsx'), 'the head of the compound is the whole name word');
        self::assertGreaterThan(0, DriveNameQuery::fromQuery('Kündigungen')->scoreName('KÜNDIGUNG.docx'), 'folded like the stored names (case, umlaut)');
    }

    public function testTheCounterExamplesFindNothing(): void
    {
        self::assertSame(0, DriveNameQuery::fromQuery('Vertrag')->scoreName('Vertrieb'), 'vertr|ag and vertr|ieb: no ending, no compound part');
        self::assertSame(0, DriveNameQuery::fromQuery('Personal')->scoreName('Personen.csv'), 'person|al is no ending');
        self::assertSame(0, DriveNameQuery::fromQuery('Rechnungen')->scoreName('Rechte.pdf'), 'four common letters are not enough');
        self::assertSame(0, DriveNameQuery::fromQuery('Fahrtdaten')->scoreName('Testdaten'), 'a common END is no stem');
        self::assertSame(0, DriveNameQuery::fromQuery('Plan')->scoreName('Plaene.pdf'), 'a short word only matches as it is');
        self::assertFalse(DriveNameQuery::fromQuery('Plan Q1')->hasStemWord(), 'no word long enough: no stem stage, no second query');
        self::assertSame(0, DriveNameQuery::fromQuery('Fahrtdaten 2025')->scoreName('fahrten-gross.csv'), 'every word must match');
    }

    public function testExactWordsWeighMoreAndThePrefilterIsTheLongestWordsStart(): void
    {
        $driveNameQuery = DriveNameQuery::fromQuery('Fahrtdaten gross');
        self::assertSame(DriveNameQuery::SCORE_EXACT_WORD + DriveNameQuery::SCORE_STEM_WORD, $driveNameQuery->scoreName('fahrten-gross.csv'));
        self::assertSame($driveNameQuery->getBestScore(), $driveNameQuery->scoreName('Fahrtdaten gross.csv'));
        self::assertSame('fahrt', $driveNameQuery->findStemPrefilter());
    }

    public function testExactHitsComeFirstThenTheStemHitsUpToTheLimit(): void
    {
        $exactNodes = new DriveNodes();
        $exactNode = $this->buildNode(1, 'Fahrtdaten 2026.csv');
        $exactNodes->add($exactNode);
        $candidateNodes = new DriveNodes();
        foreach ([[1, 'Fahrtdaten 2026.csv'], [2, 'Fahrtkosten.xlsx'], [3, 'fahrten-gross.csv'], [4, 'Fahrtwind.txt'], [5, 'Fahrten.csv']] as [$nodeId, $name]) {
            $candidateNode = $this->buildNode($nodeId, $name);
            $candidateNodes->add($candidateNode);
        }

        $hitNodes = CloudDriveAgentDriveFileFinderService::mergeStemHits($exactNodes, $candidateNodes, DriveNameQuery::fromQuery('Fahrtdaten'), 3);

        $hitNames = [];
        foreach ($hitNodes->getElements() as $hitNode) {
            $hitNames[] = $hitNode->name;
        }
        // Fahrtwind: fahrt|wind and fahrt|daten are both compound parts, so it is a stem hit like Fahrtkosten
        self::assertSame(['Fahrtdaten 2026.csv', 'Fahrtkosten.xlsx', 'fahrten-gross.csv'], $hitNames, 'the exact hit once and first, then stem hits in the search order, cut at the limit');
    }

    protected function buildNode(int $nodeId, string $name): DriveNode
    {
        $driveNode = (new ReflectionClass(DriveNode::class))->newInstanceWithoutConstructor();
        $driveNode->id = $nodeId;
        $driveNode->name = $name;
        return $driveNode;
    }
}
