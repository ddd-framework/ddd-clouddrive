<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\External;

use DDD\Domain\AI\Entities\Connections\AgentConnection;
use DDD\Domain\AI\Entities\Drives\AgentDriveFindRequest;
use DDD\Domain\AI\Libs\Connections\AgentConnectionDriveSearchFilters;
use DDD\Domain\AI\Services\Connections\AgentConnectionAdaptersService;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalItemsPage;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchRequest;
use DDD\Infrastructure\Base\DateTime\Date;
use DDD\Infrastructure\Services\DDDService;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveExternalSearchGetRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveSearchGetRequestDto;
use DDD\Tests\CloudDrive\Domain\CloudDrive\Fakes\CountingFakeAgentConnectionAdapter;

/**
 * One request shape for a person's search ({@see DriveSearchRequest}) on an external place, on the FAKE drive
 * ({@see \DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveAdminService::searchPlace()}): kinds become the
 * provider's types (FILE leaves folders out), a filter the provider cannot apply is named instead of refusing the
 * search, `inContent` false keeps the hits whose name holds the words, and the older field names of both search
 * routes still fill the request.
 */
class ExternalDrivePlaceSearchTest extends ExternalDriveAdminTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        CountingFakeAgentConnectionAdapter::resetCounting();
        /** @var AgentConnectionAdaptersService $agentConnectionAdaptersService */
        $agentConnectionAdaptersService = DDDService::instance()->getService(AgentConnectionAdaptersService::class);
        $agentConnectionAdaptersService->registerAdapter(AgentConnection::PROVIDER_FAKE, new CountingFakeAgentConnectionAdapter());
    }

    protected function tearDown(): void
    {
        CountingFakeAgentConnectionAdapter::resetCounting();
        parent::tearDown();
    }

    public function testKindsBecomeTheProvidersTypes(): void
    {
        $documentsOnly = $this->buildRequest('');
        $documentsOnly->kinds = [DriveSearchRequest::KIND_DOCUMENT];
        self::assertSame(['Budget.docx'], $this->namesOfHits($this->searchReports($documentsOnly)));

        // "2026" is a folder: a search for it finds it, FILE leaves it out
        self::assertSame(['2026'], $this->namesOfHits($this->searchReports($this->buildRequest('2026'))));
        $filesOnly = $this->buildRequest('2026');
        $filesOnly->kinds = [DriveSearchRequest::KIND_FILE];
        $fileHits = $this->searchReports($filesOnly);
        self::assertSame([], $this->namesOfHits($fileHits), 'FILE leaves the folders out');
        self::assertSame([], $fileHits->unsupportedFilters);
    }

    public function testAFilterTheProviderCannotApplyIsNamedNotRefused(): void
    {
        CountingFakeAgentConnectionAdapter::$supportedItemSearchFilters = [AgentConnectionDriveSearchFilters::FILTER_TYPES];
        $driveSearchRequest = $this->buildRequest('');
        $driveSearchRequest->kinds = [DriveSearchRequest::KIND_DOCUMENT];
        $driveSearchRequest->minSizeBytes = 10;
        $driveSearchRequest->changedSince = Date::fromString('2020-01-01');

        $driveExternalItemsPage = $this->searchReports($driveSearchRequest);

        self::assertSame(['Budget.docx'], $this->namesOfHits($driveExternalItemsPage), 'the kinds are applied');
        self::assertSame([DriveSearchRequest::FILTER_CHANGED_SINCE, DriveSearchRequest::FILTER_MIN_SIZE_BYTES], $driveExternalItemsPage->unsupportedFilters);
    }

    public function testInContentFalseKeepsTheHitsWhoseNameHoldsTheWords(): void
    {
        // `Plan.txt` holds "plan v3": the provider's search finds it by its content
        self::assertSame(['Plan.txt'], $this->namesOfHits($this->searchReports($this->buildRequest('v3'))));

        $withContent = $this->buildRequest('v3');
        $withContent->inContent = true;
        $contentHits = $this->searchReports($withContent);
        self::assertSame(['Plan.txt'], $this->namesOfHits($contentHits));
        self::assertSame([], $contentHits->unsupportedFilters, 'the provider searches the content');

        $nameOnly = $this->buildRequest('v3');
        $nameOnly->inContent = false;
        self::assertSame([], $this->namesOfHits($this->searchReports($nameOnly)));
        $nameOnly->query = 'plan';
        self::assertSame(['Plan.txt'], $this->namesOfHits($this->searchReports($nameOnly)));
    }

    public function testThePlaceFiltersOfTheRouteStayApplied(): void
    {
        $this->listRoot(self::SPACE_REPORTS, self::OWNER_ACCOUNT_ID);
        $driveSearchRequest = $this->buildRequest('');
        $driveSearchRequest->kinds = [DriveSearchRequest::KIND_TEXT];

        $driveExternalItemsPage = $this->externalDriveAdminService->searchPlace($this->space(self::SPACE_REPORTS), self::OWNER_ACCOUNT_ID, $driveSearchRequest, new AgentConnectionDriveSearchFilters(inFolderId: 'sub-a'));

        self::assertSame(['Plan.txt'], $this->namesOfHits($driveExternalItemsPage));
    }

    public function testTheKindsAreTheOnesOfFindFiles(): void
    {
        self::assertSame(AgentDriveFindRequest::KINDS, DriveSearchRequest::KINDS);
    }

    public function testTheOlderFieldNamesOfBothSearchRoutesStillFillTheRequest(): void
    {
        $externalRequestDto = new DriveExternalSearchGetRequestDto();
        $externalRequestDto->query = 'plan';
        $externalRequestDto->types = 'pdf,SHARED_DRIVE';
        $externalRequestDto->modifiedFrom = '2026-01-01';
        $externalRequestDto->modifiedTo = '2026-02-01';
        $externalSearchRequest = $externalRequestDto->buildSearchRequest();
        self::assertSame([DriveSearchRequest::KIND_PDF], $externalSearchRequest->kinds);
        self::assertSame('2026-01-01', $externalSearchRequest->changedSince?->format('Y-m-d'));
        self::assertSame('2026-02-01', $externalSearchRequest->changedUntil?->format('Y-m-d'));
        self::assertSame(['SHARED_DRIVE'], $externalRequestDto->getProviderOnlyTypeNames(), 'a provider type that is no kind stays a place filter');

        $externalRequestDto->kinds = 'FOLDER';
        $externalRequestDto->changedSince = '2026-03-01';
        $newNamesWin = $externalRequestDto->buildSearchRequest();
        self::assertSame([DriveSearchRequest::KIND_FOLDER], $newNamesWin->kinds);
        self::assertSame('2026-03-01', $newNamesWin->changedSince?->format('Y-m-d'));

        $ownRequestDto = new DriveSearchGetRequestDto();
        $ownRequestDto->query = 'plan';
        $ownRequestDto->cursor = '50';
        $ownRequestDto->modifiedTo = '2026-04-30';
        $ownRequestDto->inContent = true;
        $ownSearchRequest = $ownRequestDto->buildSearchRequest();
        self::assertSame('50', $ownSearchRequest->continuation, '`cursor` stands in for `continuation`');
        self::assertSame('2026-04-30', $ownSearchRequest->changedUntil?->format('Y-m-d'));
        self::assertTrue($ownSearchRequest->inContent);
    }

    protected function searchReports(DriveSearchRequest $driveSearchRequest): DriveExternalItemsPage
    {
        return $this->externalDriveAdminService->searchPlace($this->space(self::SPACE_REPORTS), self::MEMBER_ACCOUNT_ID, $driveSearchRequest);
    }

    protected function buildRequest(string $query): DriveSearchRequest
    {
        $driveSearchRequest = new DriveSearchRequest();
        $driveSearchRequest->query = $query;
        return $driveSearchRequest;
    }

    /** @return string[] sorted */
    protected function namesOfHits(DriveExternalItemsPage $driveExternalItemsPage): array
    {
        $names = $this->namesOf($driveExternalItemsPage->items);
        sort($names);
        return $names;
    }
}
