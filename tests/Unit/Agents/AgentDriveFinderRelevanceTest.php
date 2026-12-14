<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents;

use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Drives\AgentDriveFile;
use DDD\Domain\AI\Entities\Drives\AgentDriveFindRequest;
use DDD\Domain\AI\Entities\Drives\AgentDriveFindResult;
use DDD\Domain\AI\Entities\Drives\AgentDriveMount;
use DDD\Domain\AI\Services\Drives\AgentDriveFindService;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItem;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItems;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListPage;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodes;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\AI\AgentDriveServiceCallsService;
use DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveFileFinderService;
use DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveStoreService;
use DDD\Infrastructure\Exceptions\NotFoundException;
use DDD\Infrastructure\Libs\Config;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * What `findFiles` keeps of a content search for the agent: content hits the rerank judged weak are left out and
 * counted (never a name hit, never a hit without a rerank score), a meaning hit reads `matched by meaning`, passage hits come before
 * name hits and hits found by their facts alone, whose description is cut and marked; a skipped meaning search is named.
 */
class AgentDriveFinderRelevanceTest extends TestCase
{
    public const string FIELD_QUERY = 'englische Lernkarten mit Körperteilen und Gefühlen';

    protected function tearDown(): void
    {
        Config::resetSettingOverridesForTest();
        parent::tearDown();
    }

    public function testHitsTheRerankLeftOutAreDroppedAndNothingFoundNamesTheirCount(): void
    {
        $hits = [];
        foreach (range(1, 5) as $nodeId) {
            $hits[] = static::buildHit($nodeId, 'notes-' . $nodeId . '.pdf', DriveNodeListItem::MATCHED_BY_WORDS, 'mit und', 0.0);
        }
        $finder = static::buildFinder($hits);

        $this->assertNothingFound(static fn (): AgentDriveFindResult => $finder->findFiles(new AgentToolCallProvenance(), static::buildMount(), static::buildRequest(static::FIELD_QUERY)), '5 weak hits left out');
    }

    public function testAPageOfWeakHitsOnlyKeepsTheWayToTheNextPage(): void
    {
        $hits = [];
        foreach (range(1, 3) as $nodeId) {
            $hits[] = static::buildHit($nodeId, 'notes-' . $nodeId . '.pdf', DriveNodeListItem::MATCHED_BY_WORDS, 'mit und', 0.0);
        }
        $agentDriveMount = static::buildMount();
        if (property_exists(AgentDriveFindResult::class, 'nothingFoundNote')) {
            // ddd-agents 2.25.2+: the place is searched with 0 hits, its continuation stays on the result
            $agentDriveFindResult = static::buildFinder($hits, false, '50')->findFiles(new AgentToolCallProvenance(), $agentDriveMount, static::buildRequest(static::FIELD_QUERY));
            self::assertSame(0, $agentDriveFindResult->agentDriveFiles->count());
            self::assertSame('3 weak hits left out', $agentDriveFindResult->nothingFoundNote);
            self::assertSame('50', $agentDriveFindResult->continuation, 'the way to the next page');
            return;
        }
        try {
            static::buildFinder($hits, false, '50')->findFiles(new AgentToolCallProvenance(), $agentDriveMount, static::buildRequest(static::FIELD_QUERY));
            self::fail('a page of weak hits only ends with nothing found');
        } catch (NotFoundException $notFoundException) {
            self::assertSame(1, preg_match('/^nothing found \(3 weak hits left out; more results: (\S+) \(pass it as continuation\)\)\.$/', $notFoundException->getMessage(), $matches), $notFoundException->getMessage());
            self::assertSame([$agentDriveMount->uniqueKey() => '50'], AgentDriveFindService::decodeContinuation($matches[1]), 'a findFiles continuation of this place');
        }

        $this->expectExceptionMessage('nothing found (3 weak hits left out).');
        static::buildFinder($hits)->findFiles(new AgentToolCallProvenance(), $agentDriveMount, static::buildRequest(static::FIELD_QUERY));
    }

    /**
     * A place without a hit worth showing: with ddd-agents 2.25.2+ a result with 0 hits and the note (named as
     * searched), with an older one the refusal "nothing found (…)"
     */
    protected function assertNothingFound(callable $runSearch, string $expectedNote): void
    {
        if (property_exists(AgentDriveFindResult::class, 'nothingFoundNote')) {
            $agentDriveFindResult = $runSearch();
            self::assertSame(0, $agentDriveFindResult->agentDriveFiles->count());
            self::assertSame($expectedNote, $agentDriveFindResult->nothingFoundNote);
            return;
        }
        $this->expectException(NotFoundException::class);
        $this->expectExceptionMessage('nothing found (' . $expectedNote . ').');
        $runSearch();
    }

    public function testTheKeptHitStaysAndThePlaceLineNamesTheLeftOutOnes(): void
    {
        $finder = static::buildFinder([
            static::buildHit(1, 'lease.pdf', DriveNodeListItem::MATCHED_BY_WORDS, 'the lease ends in May', 1.0),
            static::buildHit(2, 'menu.pdf', DriveNodeListItem::MATCHED_BY_WORDS, 'of the day', 0.0),
            static::buildHit(3, 'tickets.pdf', DriveNodeListItem::MATCHED_BY_MEANING, 'train', 0.0),
            static::buildHit(4, 'old.pdf', DriveNodeListItem::MATCHED_BY_WORDS, 'not judged by the rerank', null),
            static::buildHit(5, 'lease end.txt', DriveNodeListItem::MATCHED_BY_NAME, null, 0.0),
        ]);
        $agentDriveFindResult = $finder->findFiles(new AgentToolCallProvenance(), static::buildMount(), static::buildRequest('lease end'));

        self::assertSame(['lease.pdf', 'old.pdf', 'lease end.txt'], static::findNames($agentDriveFindResult), 'a hit beyond the rerank stays; a name hit judged 0.0 stays, ordered lower');
        self::assertStringEndsWith('· 2 weak hits left out', $agentDriveFindResult->placeLine);
    }

    public function testThresholdIsASetting(): void
    {
        Config::overrideSettingForTest(CloudDriveAgentDriveFileFinderService::SETTING_MIN_RERANK_SCORE, 0.0);
        $finder = static::buildFinder([
            static::buildHit(1, 'lease.pdf', DriveNodeListItem::MATCHED_BY_WORDS, 'the lease', 1.0),
            static::buildHit(2, 'menu.pdf', DriveNodeListItem::MATCHED_BY_WORDS, 'the lease', 0.0),
        ]);
        $agentDriveFindResult = $finder->findFiles(new AgentToolCallProvenance(), static::buildMount(), static::buildRequest('lease'));
        self::assertSame(['lease.pdf', 'menu.pdf'], static::findNames($agentDriveFindResult));
    }

    public function testWithoutARerankScoreTheServicesVerdictStands(): void
    {
        $finder = static::buildFinder([
            static::buildHit(1, 'Bauplan.pdf', DriveNodeListItem::MATCHED_BY_WORDS, 'Das Haus am See, Grundriss', null),
            static::buildHit(2, 'Kunden.xlsx', DriveNodeListItem::MATCHED_BY_WORDS, 'Rechnung an Frau Müller', null),
            static::buildHit(3, 'scan-0042.pdf', DriveNodeListItem::MATCHED_BY_WORDS, null, null),
            static::buildHit(4, 'Speisekarte.pdf', DriveNodeListItem::MATCHED_BY_WORDS, 'Pizza mit Käse und Tomaten', null),
        ]);
        $agentDriveFindResult = $finder->findFiles(new AgentToolCallProvenance(), static::buildMount(), static::buildRequest('Häuser Muller Verträge'));

        self::assertSame(
            ['Bauplan.pdf', 'Kunden.xlsx', 'Speisekarte.pdf', 'scan-0042.pdf'],
            static::findNames($agentDriveFindResult),
            'stemmed ("Häuser" → "Haus"), accent-folded ("Muller" → "Müller") and path-only hits stay without a rerank score'
        );
        self::assertStringNotContainsString('weak hit', $agentDriveFindResult->placeLine);
    }

    public function testOnlyContentAndDescriptionHitsBelowTheScoreAreWeak(): void
    {
        $nameHit = new DriveNodeListItem();
        $nameHit->matchedBy = DriveNodeListItem::MATCHED_BY_NAME;
        $nameHit->rerankScore = 0.0;
        self::assertFalse(CloudDriveAgentDriveFileFinderService::isWeakContentHit($nameHit, 0.5));
        foreach ([DriveNodeListItem::MATCHED_BY_WORDS, DriveNodeListItem::MATCHED_BY_MEANING] as $matchedBy) {
            $contentHit = new DriveNodeListItem();
            $contentHit->matchedBy = $matchedBy;
            self::assertFalse(CloudDriveAgentDriveFileFinderService::isWeakContentHit($contentHit, 0.5), 'no score, no drop');
            $contentHit->rerankScore = 0.0;
            self::assertTrue(CloudDriveAgentDriveFileFinderService::isWeakContentHit($contentHit, 0.5));
        }
    }

    public function testAMeaningHitReadsMatchedByMeaningAndTheValueIsNormalized(): void
    {
        $finder = static::buildFinder([
            static::buildHit(1, 'Gefühle.pdf', ' meaning ', 'Wie fühlst du dich heute?', 1.0, 2),
            static::buildHit(2, 'Lernkarten.pdf', 'WORDS', 'Lernkarten Körperteile', 1.0),
        ]);
        $agentDriveFiles = array_values($finder->findFiles(new AgentToolCallProvenance(), static::buildMount(), static::buildRequest(static::FIELD_QUERY))->agentDriveFiles->getElements());

        self::assertSame(AgentDriveFile::MATCHED_BY_MEANING, $agentDriveFiles[0]->matchedBy);
        self::assertSame('matched by meaning, p. 2: "Wie fühlst du dich heute?"', $agentDriveFiles[0]->buildMatchLine());
        self::assertSame('words found: "Lernkarten Körperteile"', $agentDriveFiles[1]->buildMatchLine());
    }

    public function testPassageHitsComeFirstAndFactsOnlyHitsLastWithAShortMarkedDescription(): void
    {
        $longPrompt = 'A watercolor picture of a child pointing at its nose, generated with the prompt: ' . str_repeat('soft pastel colours, ', 30);
        $finder = static::buildFinder([
            static::buildHit(1, 'picture.png', DriveNodeListItem::MATCHED_BY_MEANING, null, 1.0, null, $longPrompt),
            static::buildHit(2, 'body-parts.txt', DriveNodeListItem::MATCHED_BY_NAME, null, 1.0),
            static::buildHit(3, 'cards.pdf', DriveNodeListItem::MATCHED_BY_WORDS, 'nose, ears, eyes', 1.0),
        ]);
        $agentDriveFiles = array_values($finder->findFiles(new AgentToolCallProvenance(), static::buildMount(), static::buildRequest('body parts nose'))->agentDriveFiles->getElements());

        self::assertSame(['cards.pdf', 'body-parts.txt', 'picture.png'], array_map(static fn(AgentDriveFile $agentDriveFile): string => $agentDriveFile->name, $agentDriveFiles));
        $factsDescription = (string)$agentDriveFiles[2]->description;
        self::assertStringStartsWith(CloudDriveAgentDriveFileFinderService::FACTS_MATCH_TEXT . ': "A watercolor picture', $factsDescription);
        self::assertLessThan(mb_strlen($longPrompt), mb_strlen($factsDescription));
        self::assertLessThanOrEqual(CloudDriveAgentDriveFileFinderService::MAX_FOUND_DESCRIPTION_CHARACTERS + 40, mb_strlen($factsDescription));
        self::assertNull($agentDriveFiles[1]->description, 'a name hit gets no match text');
    }

    public function testASkippedMeaningSearchIsNamedWithHitsAndWithout(): void
    {
        $finder = static::buildFinder([static::buildHit(1, 'lease.pdf', DriveNodeListItem::MATCHED_BY_WORDS, 'the lease', null)], true);
        $agentDriveFindResult = $finder->findFiles(new AgentToolCallProvenance(), static::buildMount(), static::buildRequest('lease'));
        self::assertStringContainsString(CloudDriveAgentDriveFileFinderService::MEANING_SKIPPED_NOTE, $agentDriveFindResult->placeLine);

        $emptyFinder = static::buildFinder([], true);
        $this->assertNothingFound(static fn (): AgentDriveFindResult => $emptyFinder->findFiles(new AgentToolCallProvenance(), static::buildMount(), static::buildRequest('lease')), CloudDriveAgentDriveFileFinderService::MEANING_SKIPPED_NOTE);
    }

    /**
     * @return array{nodeId: int, name: string, matchedBy: string, passage: ?string, rerankScore: ?float, page: ?int, description: ?string}
     */
    protected static function buildHit(int $nodeId, string $name, string $matchedBy, ?string $passage, ?float $rerankScore, ?int $page = null, ?string $description = null): array
    {
        return ['nodeId' => $nodeId, 'name' => $name, 'matchedBy' => $matchedBy, 'passage' => $passage, 'rerankScore' => $rerankScore, 'page' => $page, 'description' => $description];
    }

    /** @param array<int, array<string, mixed>> $hits */
    protected static function buildFinder(array $hits, bool $isMeaningSkipped = false, ?string $nextContinuation = null): CloudDriveAgentDriveFileFinderService
    {
        $driveServiceCallsService = new class ($hits, $isMeaningSkipped, $nextContinuation) extends AgentDriveServiceCallsService {
            /** @param array<int, array<string, mixed>> $hits */
            public function __construct(public array $hits, public bool $isMeaningSkipped, public ?string $nextContinuation)
            {
            }

            public function searchSpace(int $driveSpaceId, array $searchParameters): DriveNodeListPage
            {
                $driveNodeListPage = new DriveNodeListPage();
                $driveNodeListPage->driveNodes = new DriveNodes();
                $driveNodeListPage->items = new DriveNodeListItems();
                $driveNodeListPage->isContentSearchAvailable = true;
                $driveNodeListPage->isMeaningSkipped = $this->isMeaningSkipped;
                $driveNodeListPage->nextContinuation = $this->nextContinuation;
                foreach ($this->hits as $hit) {
                    $driveNode = (new ReflectionClass(DriveNode::class))->newInstanceWithoutConstructor();
                    $driveNode->id = $hit['nodeId'];
                    $driveNode->name = $hit['name'];
                    $driveNode->nodeType = DriveNode::NODE_TYPE_FILE;
                    $driveNode->description = $hit['description'];
                    $driveNodeListPage->driveNodes->add($driveNode);
                    $driveNodeListItem = new DriveNodeListItem();
                    $driveNodeListItem->id = $hit['nodeId'];
                    $driveNodeListItem->name = $hit['name'];
                    $driveNodeListItem->matchedBy = $hit['matchedBy'];
                    $driveNodeListItem->passage = $hit['passage'];
                    $driveNodeListItem->page = $hit['page'];
                    $driveNodeListItem->rerankScore = $hit['rerankScore'];
                    $driveNodeListPage->items->add($driveNodeListItem);
                }
                return $driveNodeListPage;
            }
        };
        return new class ($driveServiceCallsService) extends CloudDriveAgentDriveFileFinderService {
            public function __construct(public AgentDriveServiceCallsService $recordingCallsService)
            {
            }

            protected function requireSpace(int $driveSpaceId): DriveSpace
            {
                $driveSpace = new DriveSpace();
                $driveSpace->id = $driveSpaceId;
                return $driveSpace;
            }

            protected function rerankContentHits(string $query, DriveNodeListPage $driveNodeListPage): void
            {
                // the scores of the fixture stand for the rerank's verdict
            }

            protected function getAgentDriveServiceCallsService(): AgentDriveServiceCallsService
            {
                return $this->recordingCallsService;
            }

            protected function getCloudDriveAgentDriveStoreService(): CloudDriveAgentDriveStoreService
            {
                return new class extends CloudDriveAgentDriveStoreService {
                    public function buildAgentDriveFile(AgentDriveMount $agentDriveMount, DriveNode $driveNode, ?string $folderPath = null): AgentDriveFile
                    {
                        $agentDriveFile = new AgentDriveFile();
                        $agentDriveFile->name = (string)$driveNode->name;
                        $agentDriveFile->path = (string)$driveNode->name;
                        $agentDriveFile->reference = 'drive/' . $driveNode->id;
                        $agentDriveFile->description = $driveNode->description;
                        return $agentDriveFile;
                    }

                    public function markOwnMaterialOfCall(AgentToolCallProvenance $callProvenance, \DDD\Domain\AI\Entities\Drives\AgentDriveFiles $agentDriveFiles): void
                    {
                    }
                };
            }
        };
    }

    /** @return string[] */
    protected static function findNames(AgentDriveFindResult $agentDriveFindResult): array
    {
        return array_map(static fn(AgentDriveFile $agentDriveFile): string => $agentDriveFile->name, array_values($agentDriveFindResult->agentDriveFiles->getElements()));
    }

    protected static function buildMount(): AgentDriveMount
    {
        $agentDriveMount = new AgentDriveMount();
        $agentDriveMount->spaceKey = '8193';
        $agentDriveMount->isOwnDrive = true;
        $agentDriveMount->title = 'Team';
        return $agentDriveMount;
    }

    protected static function buildRequest(string $query): AgentDriveFindRequest
    {
        $agentDriveFindRequest = new AgentDriveFindRequest();
        $agentDriveFindRequest->query = $query;
        $agentDriveFindRequest->limit = 50;
        return $agentDriveFindRequest;
    }
}
