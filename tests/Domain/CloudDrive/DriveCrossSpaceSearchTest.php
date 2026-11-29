<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive;

use DDD\DDDBundle;
use DDD\Domain\Base\Repo\DB\Doctrine\DoctrineQueryBuilder;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItem;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListQuery;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchRequest;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\DriveNodesService;
use DDD\Domain\CloudDrive\Services\DriveSearchService;
use DDD\Domain\CloudDrive\Services\DriveSpacesService;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Services\DDDService;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveCrossSpaceSearchGetRequestDto;
use DDD\Tests\CloudDrive\Domain\CloudDrive\Fakes\SearchTestDriveNodesService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\Fakes\SearchTestDriveSpacesService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * The search over every space of ours ({@see DriveSearchService::searchReadableSpaces()}, route `GET …/search`): only
 * the spaces the caller reads are searched, in one query, an external space never (even when it were among them), a
 * named space the caller does not read yields no hit, every hit carries its space, `inContent` is named as not
 * applied, and the kinds become one condition of the query.
 *
 * The world: spaces 1 "Library" and 2 "Sales" are readable, space 3 "Board" is not, space 101 is an external drive.
 */
class DriveCrossSpaceSearchTest extends TestCase
{
    protected SearchTestDriveSpacesService $driveSpacesService;

    protected SearchTestDriveNodesService $driveNodesService;

    /** @var object[] */
    protected array $containerInstancesBefore = [];

    protected function setUp(): void
    {
        $this->driveSpacesService = new SearchTestDriveSpacesService();
        $this->driveSpacesService->addSpace(1, 'Library', 'library');
        $this->driveSpacesService->addSpace(2, 'Sales', 'team');
        $this->driveSpacesService->addSpace(3, 'Board', 'team');
        $this->driveSpacesService->addSpace(101, 'Team drive · Reports', DriveSpace::EXTERNAL_SPACE_KIND);
        // 101 stands among the readable ones on purpose: the search leaves an external space out on its own
        $this->driveSpacesService->readableSpaceIds = [1, 2, 101];
        $this->driveNodesService = new SearchTestDriveNodesService();
        $this->driveNodesService->addNode(11, 1, 'Plan 2026.pdf');
        $this->driveNodesService->addNode(21, 2, 'Sales plan.xlsx');
        $this->driveNodesService->addNode(31, 3, 'Board plan.docx');
        $this->driveNodesService->addNode(1011, 101, 'External plan.txt');

        $container = (new ReflectionProperty(DDDBundle::class, 'defaultContainer'))->getValue();
        $testInstancesProperty = new ReflectionProperty($container, 'testInstances');
        $this->containerInstancesBefore = $testInstancesProperty->getValue($container);
        $instances = $this->containerInstancesBefore;
        foreach ([DriveSpacesService::class => $this->driveSpacesService, DriveNodesService::class => $this->driveNodesService, DriveSearchService::class => new DriveSearchService()] as $className => $instance) {
            $instances[$className] = $instance;
            $instances[DDDService::instance()->getContainerServiceClassNameForClass($className) ?? $className] = $instance;
        }
        $testInstancesProperty->setValue($container, $instances);
    }

    protected function tearDown(): void
    {
        $container = (new ReflectionProperty(DDDBundle::class, 'defaultContainer'))->getValue();
        (new ReflectionProperty($container, 'testInstances'))->setValue($container, $this->containerInstancesBefore);
    }

    public function testOnlyReadableSpacesOfOursAreSearchedInOneQuery(): void
    {
        $driveSearchResult = $this->searchService()->searchReadableSpaces($this->buildRequest('plan'));

        self::assertSame([[1, 2]], $this->driveNodesService->searchedSpaceIdLists, 'one query over the readable spaces, the external one left out');
        self::assertSame(['Plan 2026.pdf' => 1, 'Sales plan.xlsx' => 2], $this->spacesOfHits($driveSearchResult->items));
        self::assertFalse($driveSearchResult->isCut);
        self::assertSame(DriveSearchRequest::OWN_SPACE_FILTERS, $driveSearchResult->supportedSearchFilters);
    }

    public function testANamedSpaceWithoutReadRightYieldsNoHit(): void
    {
        $driveSearchResult = $this->searchService()->searchReadableSpaces($this->buildRequest('plan'), [2, 3, 101]);

        self::assertSame([[2]], $this->driveNodesService->searchedSpaceIdLists, 'the unreadable space 3 and the external space 101 are never asked');
        self::assertSame(['Sales plan.xlsx' => 2], $this->spacesOfHits($driveSearchResult->items));

        $this->driveNodesService->searchedSpaceIdLists = [];
        $onlyUnreadable = $this->searchService()->searchReadableSpaces($this->buildRequest('plan'), [3]);
        self::assertSame(0, $onlyUnreadable->items->count());
        self::assertSame([], $this->driveNodesService->searchedSpaceIdLists, 'nothing to search: no query at all');
    }

    public function testInContentIsNamedAsNotAppliedAndTheFiltersReachTheQuery(): void
    {
        $driveSearchRequest = $this->buildRequest('plan');
        $driveSearchRequest->inContent = true;
        $driveSearchRequest->kinds = [DriveSearchRequest::KIND_PDF, DriveSearchRequest::KIND_FOLDER];
        $driveSearchRequest->minSizeBytes = 100;
        $driveSearchRequest->limit = 1;

        $driveSearchResult = $this->searchService()->searchReadableSpaces($driveSearchRequest);

        self::assertSame([DriveSearchRequest::FILTER_IN_CONTENT], $driveSearchResult->unsupportedFilters, 'our spaces have no content search');
        $driveNodeListQuery = $this->driveNodesService->listQueries[0];
        self::assertSame([DriveSearchRequest::KIND_PDF, DriveSearchRequest::KIND_FOLDER], $driveNodeListQuery->kinds);
        self::assertSame(100, $driveNodeListQuery->minSizeBytes);
        self::assertTrue($driveNodeListQuery->isRecursive);
        self::assertSame(1, $driveNodeListQuery->limit);
        self::assertSame('1', $driveSearchResult->nextContinuation, 'a full page goes on behind it');
    }

    public function testOnlyProviderKindsFindNothingInOurSpaces(): void
    {
        $driveSearchRequest = $this->buildRequest('plan');
        $driveSearchRequest->kinds = [DriveSearchRequest::KIND_GOOGLE_DOC];

        self::assertSame(0, $this->searchService()->searchReadableSpaces($driveSearchRequest)->items->count());
        self::assertSame([], $this->driveNodesService->searchedSpaceIdLists);
    }

    public function testASearchNeedsWordsOrAFilter(): void
    {
        $this->expectException(BadRequestException::class);
        $this->searchService()->searchReadableSpaces($this->buildRequest('  '));
    }

    public function testTheRequestDtoReadsTheOneShape(): void
    {
        $requestDto = new DriveCrossSpaceSearchGetRequestDto();
        $requestDto->query = 'plan';
        $requestDto->kinds = 'pdf, image';
        $requestDto->changedSince = '2026-11-01';
        $requestDto->spaceIds = '2, 3,2';
        $driveSearchRequest = $requestDto->buildSearchRequest();

        self::assertSame([DriveSearchRequest::KIND_PDF, DriveSearchRequest::KIND_IMAGE], $driveSearchRequest->kinds);
        self::assertSame('2026-11-01', $driveSearchRequest->changedSince?->format('Y-m-d'));
        self::assertSame([2, 3], $requestDto->getSpaceIds());

        $requestDto->kinds = 'SHARED_DRIVE';
        $this->expectException(BadRequestException::class);
        $requestDto->buildSearchRequest();
    }

    public function testTheKindsBecomeOneConditionOfTheQuery(): void
    {
        $queryBuilder = new DoctrineQueryBuilder($this->createMock(EntityManagerInterface::class));
        DriveNodesService::applyKindsFilter($queryBuilder, 'node', [DriveSearchRequest::KIND_FOLDER, DriveSearchRequest::KIND_PDF]);

        $whereClause = (string)$queryBuilder->getDQLPart('where');
        self::assertStringStartsWith('(node.nodeType = :kindNodeType0 OR (node.nodeType = :kind1NodeType AND (', $whereClause);
        self::assertSame(DriveNode::NODE_TYPE_FOLDER, $queryBuilder->getParameter('kindNodeType0')?->getValue());
        self::assertContains('application/pdf', (array)$queryBuilder->getParameter('kind1ContentTypes')?->getValue());

        $providerKindsOnly = new DoctrineQueryBuilder($this->createMock(EntityManagerInterface::class));
        DriveNodesService::applyKindsFilter($providerKindsOnly, 'node', [DriveSearchRequest::KIND_GOOGLE_SHEET]);
        self::assertSame('node.id IS NULL', (string)$providerKindsOnly->getDQLPart('where'));

        $driveNodeListQuery = new DriveNodeListQuery();
        $driveNodeListQuery->kinds = [DriveSearchRequest::KIND_FILE];
        self::assertTrue($driveNodeListQuery->hasSearchFilters());
        self::assertFalse($driveNodeListQuery->isPlainFolderListing(), 'kinds make a list a search');
    }

    public function testAPartnerSearchesAndGetsNoExternalPlaceNotEvenItsName(): void
    {
        $previousAudience = $this->driveSpacesService->enableAudience(DriveSpace::AUDIENCE_SHARED);
        try {
            $driveSearchResult = $this->searchService()->searchReadableSpaces($this->buildRequest('plan'), [1, 2, 101]);
        } finally {
            $this->driveSpacesService->restoreAudience($previousAudience);
        }

        self::assertSame([[1, 2]], $this->driveNodesService->searchedSpaceIdLists, 'the external space is never asked, also when named');
        self::assertSame(['Plan 2026.pdf' => 1, 'Sales plan.xlsx' => 2], $this->spacesOfHits($driveSearchResult->items));
        $answer = json_encode($driveSearchResult->toObject());
        self::assertStringNotContainsString('External plan', (string)$answer);
        self::assertStringNotContainsString('Team drive', (string)$answer);
        self::assertStringNotContainsString('101', (string)$answer);
    }

    public function testTheAnswerKeepsNoHitOfAnExternalSpaceEvenWhenTheSelectionLetOneThrough(): void
    {
        // a selection that wrongly keeps the external space 101 and a query that answers its node: the guard drops it
        $leakingSearchService = new class() extends DriveSearchService {
            protected function selectSearchedSpaces(\DDD\Domain\CloudDrive\Entities\Spaces\DriveSpaces $readableSpaces, array $onlySpaceIds): \DDD\Domain\CloudDrive\Entities\Spaces\DriveSpaces
            {
                return $readableSpaces;
            }
        };
        $previousAudience = $this->driveSpacesService->enableAudience(DriveSpace::AUDIENCE_SHARED);
        try {
            $driveSearchResult = $leakingSearchService->searchReadableSpaces($this->buildRequest('plan'));
        } finally {
            $this->driveSpacesService->restoreAudience($previousAudience);
        }

        self::assertSame([[1, 2, 101]], $this->driveNodesService->searchedSpaceIdLists, 'the leaking selection asked the external space');
        self::assertSame(['Plan 2026.pdf' => 1, 'Sales plan.xlsx' => 2], $this->spacesOfHits($driveSearchResult->items), 'its hit never reaches the answer');
    }

    protected function searchService(): DriveSearchService
    {
        /** @var DriveSearchService $driveSearchService */
        $driveSearchService = DDDService::instance()->getService(DriveSearchService::class);
        return $driveSearchService;
    }

    protected function buildRequest(string $query): DriveSearchRequest
    {
        $driveSearchRequest = new DriveSearchRequest();
        $driveSearchRequest->query = $query;
        return $driveSearchRequest;
    }

    /** @return array<string, int> the space of every hit, by name */
    protected function spacesOfHits(\DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItems $driveNodeListItems): array
    {
        $spacesByName = [];
        foreach ($driveNodeListItems->getElements() as $driveNodeListItem) {
            /** @var DriveNodeListItem $driveNodeListItem */
            $spacesByName[$driveNodeListItem->name] = $driveNodeListItem->driveSpaceId;
        }
        return $spacesByName;
    }
}
