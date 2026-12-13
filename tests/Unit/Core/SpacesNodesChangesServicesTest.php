<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Core;

use DDD\Domain\Base\Entities\StaticRegistry;
use DDD\Domain\CloudDrive\Entities\Archives\DriveArchive;
use DDD\Domain\CloudDrive\Entities\Changes\DriveChangeEvent;
use DDD\Domain\CloudDrive\Entities\Contexts\DriveCallContext;
use DDD\Domain\CloudDrive\Entities\Contexts\DriveScopeGrant;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItem;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListQuery;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchRequest;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveUploader;
use DDD\Domain\CloudDrive\Entities\Settings\DriveServiceSettings;
use DDD\Domain\CloudDrive\Entities\Settings\DriveSpaceKindSettings;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveWorkingCopy;
use DDD\Domain\CloudDrive\Services\DriveActorNamesService;
use DDD\Domain\CloudDrive\Services\DriveArchivesService;
use DDD\Domain\CloudDrive\Services\DriveCallContextsService;
use DDD\Domain\CloudDrive\Services\DriveChangesService;
use DDD\Domain\CloudDrive\Services\DriveNodesService;
use DDD\Domain\CloudDrive\Services\DriveSearchService;
use DDD\Domain\CloudDrive\Services\DriveServiceSettingsService;
use DDD\Domain\CloudDrive\Services\DriveSpacesService;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\ForbiddenException;
use DDD\Infrastructure\Exceptions\NotFoundException;
use DDD\Infrastructure\Services\DDDService;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The spaces, nodes, search, changes and names clients without a server: the routes and bodies they send, how they
 * read the answers (rights of B2, labels and order of B1, pages of C1, history of C14) and the logic that stays in the
 * client (names per audience, mount names, paths, admin links, host event types).
 */
class SpacesNodesChangesServicesTest extends DriveClientServicesTestCase
{
    /** @var string[] The services a host overrides at the same path: the package's own are tested here */
    public const array PACKAGE_SERVICES = [
        DriveActorNamesService::class, DriveNodesService::class, DriveChangesService::class, DriveSpacesService::class, DriveSearchService::class,
    ];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (static::PACKAGE_SERVICES as $serviceClass) {
            StaticRegistry::$frameworkToAppClassNames[$serviceClass] = $serviceClass;
        }
        $driveServiceSettings = new DriveServiceSettings();
        foreach ([['library', 'Libraries'], ['default', 'Spaces']] as [$kind, $label]) {
            $driveSpaceKindSettings = new DriveSpaceKindSettings();
            $driveSpaceKindSettings->kind = $kind;
            $driveSpaceKindSettings->label = $label;
            $driveSpaceKindSettings->quotaBytes = $kind === 'library' ? 1000 : 500;
            $driveServiceSettings->spaceKinds->add($driveSpaceKindSettings);
        }
        static::getDriveServiceSettingsService()->setSettings($driveServiceSettings);
    }

    protected function tearDown(): void
    {
        static::getDriveServiceSettingsService()->reset();
        static::getDriveCallContextsService()->reset();
        foreach (static::PACKAGE_SERVICES as $serviceClass) {
            unset(StaticRegistry::$frameworkToAppClassNames[$serviceClass]);
        }
        parent::tearDown();
    }

    public function testFindOrCreateByKeySendsK1AsSystemWithTheSpaceFields(): void
    {
        $this->queueJson('{"driveSpace":{"id":12,"spaceKey":"world:7:files","spaceKind":"library","audience":"SHARED","title":"Files"}}');
        $driveSpace = new DriveSpace();
        $driveSpace->spaceKey = 'world:7:files';
        $driveSpace->spaceKind = 'library';
        $driveSpace->audience = DriveSpace::AUDIENCE_SHARED;
        $driveSpace->title = 'Files';
        $driveSpace->scopeKeys = ['world:7', 'world:7'];

        $storedSpace = static::getDriveSpacesService()->findOrCreateSpaceByKey($driveSpace);

        $this->assertSame(12, $storedSpace->id);
        $this->assertSame('PUT', $this->requests[0]['method']);
        $this->assertSame('/api/drive/system/spaces/keys/world%3A7%3Afiles', $this->findRequestPath(0));
        $requestBody = $this->findRequestBody(0);
        $this->assertSame('library', $requestBody['spaceKind']);
        $this->assertSame('SHARED', $requestBody['audience']);
        $this->assertSame(['world:7', 'world:7'], $requestBody['scopeKeys']);
        $this->assertArrayHasKey('x-drive-operation-key', $this->requests[0]['headers']);
    }

    public function testCreateSpaceWithoutKeyMakesOneAndRefusesAMissingAudience(): void
    {
        $this->queueJson('{"driveSpace":{"id":3,"spaceKey":"space:x","audience":"INTERNAL"}}');
        $driveSpace = new DriveSpace();
        $driveSpace->audience = DriveSpace::AUDIENCE_INTERNAL;
        static::getDriveSpacesService()->createSpace($driveSpace);
        $this->assertMatchesRegularExpression('#^/api/drive/system/spaces/keys/space%3A[0-9a-f]{24}$#', $this->findRequestPath(0));

        $this->expectException(BadRequestException::class);
        $invalidSpace = new DriveSpace();
        $invalidSpace->audience = 'NOBODY';
        static::getDriveSpacesService()->createSpace($invalidSpace);
    }

    public function testFindByKeyAnswersNullOnNotFound(): void
    {
        $this->responseQueue[] = new MockResponse('{"reasonCode":"SPACE_NOT_FOUND","message":"no space"}', ['http_code' => 404, 'response_headers' => ['Content-Type' => 'application/json']]);
        $this->assertNull(static::getDriveSpacesService()->findSpaceByScratchKey('case-1'));
        $this->assertSame('/api/drive/system/spaces/keys/evalScratch%3Acase-1', $this->findRequestPath(0));
    }

    public function testRequireSpaceWithRightReadsTheItemsRights(): void
    {
        $driveSpacesService = static::getDriveSpacesService();
        $this->queueJson('{"driveSpace":{"id":5,"audience":"INTERNAL"},"item":{"id":5,"canWrite":true,"canManage":false}}');
        $this->assertSame(5, $this->asUser(fn() => $driveSpacesService->requireSpaceWithRight(5, DriveScopeGrant::RIGHT_WRITE))->id);
        $this->assertSame('/api/drive/spaces/5', $this->findRequestPath(0));

        // the same caller's second read of the space is answered by the client's read memo (no queued answer needed)
        try {
            $this->asUser(fn() => $driveSpacesService->requireSpaceWithRight(5, DriveScopeGrant::RIGHT_MANAGE));
            $this->fail('MANAGE without canManage must be refused.');
        } catch (ForbiddenException) {
            $this->addToAssertionCount(1);
        }

        $this->assertCount(1, $this->requests, 'the MANAGE check reused the kept answer');
        // the memo keeps the space a few seconds: a space gone since is seen once it is emptied (a write, a new job)
        static::getDriveServiceClient()->forgetReadMemo();
        $this->responseQueue[] = new MockResponse('{"reasonCode":"SPACE_NOT_FOUND"}', ['http_code' => 404]);
        $this->expectException(NotFoundException::class);
        $this->asUser(fn() => $driveSpacesService->requireSpaceWithRight(5));
    }

    public function testSpaceListGetsTheHostLabelsAndTheKindOrder(): void
    {
        $this->queueJson('{"driveSpaces":{"elements":['
            . '{"id":1,"spaceKind":"default","audience":"INTERNAL","title":"zeta"},'
            . '{"id":2,"spaceKind":"library","audience":"INTERNAL","title":"Beta"},'
            . '{"id":3,"spaceKind":"library","audience":"INTERNAL","title":"alpha"}]},'
            . '"items":{"elements":[{"id":1,"displayName":"x","canWrite":true},{"id":2,"displayName":"x"},{"id":3,"displayName":"x"}]}}');

        $driveSpaceListItems = static::getDriveSpacesService()->listReadableSpaces();

        $this->assertSame('/api/drive/spaces/list', $this->findRequestPath(0));
        $orderedIds = [];
        foreach ($driveSpaceListItems->getElements() as $driveSpaceListItem) {
            $orderedIds[] = $driveSpaceListItem->id;
        }
        $this->assertSame([3, 2, 1], $orderedIds);
        $firstItem = $driveSpaceListItems->first();
        $this->assertSame('alpha', $firstItem->displayName);
        $this->assertSame('Libraries', $firstItem->groupLabel);
        $this->assertSame('LIBRARY', $firstItem->displayGroup);
    }

    public function testSpaceQueryUsesK5InASystemCallAndB4Otherwise(): void
    {
        $this->queueJson('{"driveSpaces":{"elements":[]},"items":{"elements":[]}}', '{"driveSpaces":{"elements":[]},"items":{"elements":[]}}');
        $driveSpacesService = static::getDriveSpacesService();
        $this->asSystem(fn() => $driveSpacesService->findSpacesByKind('library'));
        $this->asUser(fn() => $driveSpacesService->findSpacesByIds([4, '4', 0, 9]));
        $this->assertSame('/api/drive/system/spaces/query', $this->findRequestPath(0));
        $this->assertSame(['spaceKind' => 'library', 'withUsage' => false], $this->findRequestBody(0));
        $this->assertSame('/api/drive/spaces/query', $this->findRequestPath(1));
        $this->assertSame([4, 9], $this->findRequestBody(1)['driveSpaceIds']);
    }

    public function testMountNameOfASpaceIdIsCheckedAgainstTheSpace(): void
    {
        $this->queueJson('{"driveSpace":{"id":44,"audience":"INTERNAL","spaceKind":"default"},"item":{"id":44}}');
        $driveSpace = static::getDriveSpacesService()->findReadableSpaceByMountName('space-44');
        $this->assertNotNull($driveSpace);
        $this->assertSame('space-44', $driveSpace->buildMountName());
        $this->assertSame('/api/drive/spaces/44', $this->findRequestPath(0));
    }

    public function testSpaceKindSettingFallsBackToDefault(): void
    {
        $driveSpace = new DriveSpace();
        $driveSpace->spaceKind = 'unknownKind';
        $this->assertSame(500, $driveSpace->getSpaceKindSetting('quotaBytes'));
        $driveSpace->spaceKind = 'library';
        $this->assertSame(1000, $driveSpace->getSpaceKindSetting('quotaBytes'));
        $this->assertSame('fallback', $driveSpace->getSpaceKindSetting('keptVersions', 'fallback'));
    }

    public function testChildrenPageFillsNamesAndSharedSeesNoPrincipalKeys(): void
    {
        $this->queueJson('{"driveNodes":{"elements":[{"id":21,"driveSpaceId":5,"parentNodeId":20,"nodeType":"FOLDER","name":"docs"}]},'
            . '"items":{"elements":[{"id":21,"driveSpaceId":5,"nodeType":"FOLDER","name":"docs","createdByPrincipalKey":"account:9"}]},'
            . '"nextCursor":"n:x","approximateTotalCount":7}');
        $driveSpace = new DriveSpace();
        $driveSpace->id = 5;
        $driveNodeListQuery = new DriveNodeListQuery();
        $driveNodeListQuery->folderNodeId = 20;
        $driveNodeListQuery->limit = 10;

        $driveNodeListPage = $this->asUser(fn() => static::getDriveNodesService()->findNodeListPage($driveSpace, $driveNodeListQuery), DriveCallContext::AUDIENCE_SHARED);

        $this->assertStringStartsWith('/api/drive/spaces/5/children?', $this->findRequestPath(0));
        parse_str((string)parse_url($this->requests[0]['url'], PHP_URL_QUERY), $query);
        $this->assertSame('20', $query['folderNodeId']);
        $this->assertSame('10', $query['limit']);
        $this->assertSame('n:x', $driveNodeListPage->nextCursor);
        $this->assertSame(7, $driveNodeListPage->approximateTotalCount);
        $this->assertSame(1, $driveNodeListPage->driveNodes->count());
        $this->assertNull($driveNodeListPage->items->first()->createdByPrincipalKey);
    }

    public function testFiltersOfASearchGoToC3(): void
    {
        $this->queueJson('{"driveNodes":{"elements":[]},"items":{"elements":[]}}');
        $driveSpace = new DriveSpace();
        $driveSpace->id = 6;
        $driveNodeListQuery = new DriveNodeListQuery();
        $driveNodeListQuery->minSizeBytes = 100;
        $driveNodeListQuery->nameQuery = 'plan';
        static::getDriveNodesService()->findNodesByListQuery($driveSpace, $driveNodeListQuery);
        $this->assertStringStartsWith('/api/drive/spaces/6/search?', $this->findRequestPath(0));
        parse_str((string)parse_url($this->requests[0]['url'], PHP_URL_QUERY), $query);
        $this->assertSame('plan', $query['query']);
        $this->assertSame('100', $query['minSizeBytes']);
    }

    public function testSystemNodesAreAskedForExplicitlyAndFindChildrenHidesThemByDefault(): void
    {
        $emptyPage = '{"driveNodes":{"elements":[]},"items":{"elements":[]}}';
        $this->queueJson($emptyPage, $emptyPage, $emptyPage, $emptyPage, $emptyPage);
        $driveNodesService = static::getDriveNodesService();
        $folderNode = DriveNode::newInstance();
        $folderNode->id = 20;
        $folderNode->driveSpaceId = 5;
        $driveSpace = new DriveSpace();
        $driveSpace->id = 5;

        $driveNodesService->findChildren($folderNode);
        $driveNodesService->findChildren($folderNode, null, 100, true);
        $driveNodesService->searchNodesByName([5], 'plan');
        $driveNodeListQuery = new DriveNodeListQuery();
        $driveNodeListQuery->nameQuery = 'plan';
        $driveNodeListQuery->minSizeBytes = 1;
        $driveNodesService->findNodesByListQuery($driveSpace, $driveNodeListQuery);
        $driveNodeListQuery->includeSystem = true;
        $driveNodesService->findNodesByListQuery($driveSpace, $driveNodeListQuery);

        $sentIncludeSystem = [];
        foreach ($this->requests as $request) {
            parse_str((string)parse_url($request['url'], PHP_URL_QUERY), $query);
            $sentIncludeSystem[] = (string)strtok((string)parse_url($request['url'], PHP_URL_PATH), '?') . ' ' . ($query['includeSystem'] ?? 'not sent');
        }
        $this->assertSame([
            '/api/drive/spaces/5/children false',
            '/api/drive/spaces/5/children true',
            '/api/drive/spaces/5/search false',
            '/api/drive/spaces/5/search false',
            '/api/drive/spaces/5/search true',
        ], $sentIncludeSystem, 'findChildren() hides system nodes unless asked; every search names its choice (a service from 0.5.0 shows them to a manager when not given)');
    }

    public function testListCallsAndTheArchiveSendIncludeSystemFalseExplicitly(): void
    {
        $emptyAnswer = '{"driveNodes":{"elements":[]},"items":{"elements":[]},"isTruncated":false}';
        $this->queueJson($emptyAnswer, $emptyAnswer, $emptyAnswer, $emptyAnswer, $emptyAnswer, $emptyAnswer, '{"driveArchiveId":3,"fileName":"a.zip"}');
        $driveNodesService = static::getDriveNodesService();
        $driveSpace = new DriveSpace();
        $driveSpace->id = 5;

        $driveNodeListQuery = new DriveNodeListQuery();
        $driveNodeListQuery->folderNodeId = 20;
        $driveNodesService->findNodesByListQuery($driveSpace, $driveNodeListQuery);
        $driveNodeListQuery->includeSystem = true;
        $driveNodesService->findNodesByListQuery($driveSpace, $driveNodeListQuery);
        $this->asUser(fn() => $driveNodesService->findUploaderPage(5));
        $driveNodesService->findFolderItemsOfSpace($driveSpace);
        $driveNodesService->isFolderTreeTruncated($driveSpace);
        $driveNodesService->findFoldersOfSpace($driveSpace, 10, true);
        $driveArchivesService = new class () extends DriveArchivesService {
            public function mintDownloadUrl(DriveArchive $driveArchive, int $driveSpaceId, bool $isExternal): string
            {
                return 'https://host.test/archive';
            }
        };
        $driveArchivesService->prepareNodeArchive(5, [20]);

        $sentIncludeSystem = [];
        foreach (array_slice($this->requests, 0, 6) as $request) {
            parse_str((string)parse_url($request['url'], PHP_URL_QUERY), $query);
            $sentIncludeSystem[] = (string)parse_url($request['url'], PHP_URL_PATH) . ' ' . ($query['includeSystem'] ?? 'not sent');
        }
        $this->assertSame([
            '/api/drive/spaces/5/children false',
            '/api/drive/spaces/5/children true',
            '/api/drive/spaces/5/uploaders false',
            '/api/drive/spaces/5/folders false',
            '/api/drive/spaces/5/folders false',
            '/api/drive/spaces/5/folders true',
        ], $sentIncludeSystem, 'a service from 0.5.0 shows system nodes to a manager when the parameter is missing');
        $this->assertFalse($this->findRequestBody(6)['includeSystem'] ?? null, 'the archive body names false too');
    }

    public function testCrossSpaceSearchAlwaysSendsIncludeSystem(): void
    {
        $emptyAnswer = '{"items":{"elements":[]}}';
        $this->queueJson($emptyAnswer, $emptyAnswer);
        $driveSearchRequest = new DriveSearchRequest();
        $driveSearchRequest->query = 'plan';
        static::getDriveSearchService()->searchReadableSpaces($driveSearchRequest);
        $driveSearchRequest->includeSystem = true;
        static::getDriveSearchService()->searchReadableSpaces($driveSearchRequest);

        parse_str((string)parse_url($this->requests[0]['url'], PHP_URL_QUERY), $firstQuery);
        parse_str((string)parse_url($this->requests[1]['url'], PHP_URL_QUERY), $secondQuery);
        $this->assertSame('false', $firstQuery['includeSystem'] ?? null, 'not set: hidden, sent explicitly (the service would show them to a manager)');
        $this->assertSame('true', $secondQuery['includeSystem']);
    }

    public function testNodeWritesCallTheirRoutes(): void
    {
        $nodeAnswer = '{"driveNode":{"id":30,"driveSpaceId":5,"parentNodeId":20,"nodeType":"FOLDER","name":"new"},"path":"new"}';
        $this->queueJson($nodeAnswer, $nodeAnswer, $nodeAnswer, $nodeAnswer, $nodeAnswer, $nodeAnswer, '{"name":"a (2).txt"}', '{"result":{"processedCount":2}}');
        $driveNodesService = static::getDriveNodesService();
        $driveSpace = new DriveSpace();
        $driveSpace->id = 5;
        $folderNode = new DriveNode();
        $folderNode->id = 20;
        $folderNode->driveSpaceId = 5;
        $folderNode->nodeType = DriveNode::NODE_TYPE_FOLDER;

        $driveNodesService->createFolder($driveSpace, $folderNode, 'new');
        $driveNodesService->findOrCreateFolderPath($driveSpace, '/a//b/');
        $driveNodesService->moveNode($folderNode, null, 'renamed');
        $driveNodesService->updateMetadata($folderNode, ['Tag'], null);
        $driveNodesService->trashNode($folderNode);
        $driveNodesService->restoreNode($folderNode);
        $this->assertSame('a (2).txt', $driveNodesService->findFreeName($folderNode, 'a.txt'));
        $this->assertSame(2, $driveNodesService->trashNodes($driveSpace, [3, '4', 3])->processedCount);

        $paths = [];
        for ($requestIndex = 0; $requestIndex < 8; $requestIndex++) {
            $paths[] = $this->requests[$requestIndex]['method'] . ' ' . strtok($this->findRequestPath($requestIndex), '?');
        }
        $this->assertSame([
            'POST /api/drive/spaces/5/folders', 'POST /api/drive/spaces/5/folderPaths', 'POST /api/drive/nodes/20/move',
            'POST /api/drive/nodes/20/metadata', 'POST /api/drive/nodes/20/trash', 'POST /api/drive/nodes/20/restore',
            'GET /api/drive/nodes/20/freeName', 'POST /api/drive/spaces/5/nodes/trash',
        ], $paths);
        $this->assertSame(['path' => 'a/b'], $this->findRequestBody(1));
        $this->assertSame(['targetFolderNodeId' => null, 'name' => 'renamed'], $this->findRequestBody(2));
        $this->assertSame(['driveNodeIds' => [3, 4]], $this->findRequestBody(7));
    }

    public function testInvalidNamesAndBulkIdsAreRefusedBeforeACall(): void
    {
        $driveSpace = new DriveSpace();
        $driveSpace->id = 5;
        $folderNode = new DriveNode();
        $folderNode->id = 20;
        try {
            static::getDriveNodesService()->createFolder($driveSpace, $folderNode, 'a/b');
            $this->fail('A name with a slash must be refused.');
        } catch (BadRequestException) {
            $this->addToAssertionCount(1);
        }
        try {
            DriveNodesService::normalizeBulkNodeIds(['x']);
            $this->fail('A non-numeric id must be refused.');
        } catch (BadRequestException) {
            $this->addToAssertionCount(1);
        }
        $this->expectException(BadRequestException::class);
        DriveNodesService::splitPath('a/../b');
    }

    public function testAdminLinkAndCursorHelpers(): void
    {
        $this->assertSame('/admin/drive?space=5&path=%2Fa%2Fb.txt&file=9&folder=4', DriveNodesService::fillAdminLinkTemplate('/admin/drive?space={spaceId}&path={path}&file={nodeId}&folder={folderNodeId}', 5, 9, 4, 'a/b.txt'));
        $this->assertSame(40, DriveNodesService::parseOffsetCursor(DriveNodesService::buildOffsetCursor(40)));
        $this->assertNull(DriveNodesService::parseOffsetCursor('n:x'));
        $this->assertSame(['a', 'b'], DriveNodesService::splitPath('\\a/./b/'));
    }

    public function testHistoryAndHostEventsAndSequenceAndOwnChanges(): void
    {
        $this->queueJson(
            '{"items":{"elements":[{"id":1,"eventType":"CREATED","actorPrincipalKey":"system:ingest"}]}}',
            '{"item":{"id":2,"eventType":"LINKED","actorPrincipalKey":"account:3"}}',
            '{"spaceSeq":17}',
            '{"driveChangeEvents":{"elements":[{"id":5,"eventType":"CREATED","driveNodeId":8}]}}'
        );
        $driveChangesService = static::getDriveChangesService();
        $driveNode = new DriveNode();
        $driveNode->id = 8;
        $driveWorkingCopy = new DriveWorkingCopy();
        $driveWorkingCopy->id = 4;

        $history = $driveChangesService->buildNodeHistory($driveNode, 500, ['created'], DriveChangeEvent::EVENT_GROUP_CHANGES);
        $hostEvent = $driveChangesService->recordHostEvent($driveNode, ' linked ', 'campaign 1');
        $spaceSeq = $driveChangesService->findNewestChangeId(5);
        $ownChanges = $driveChangesService->findChangesOfWorkingCopy($driveWorkingCopy, ['CREATED'], 10);

        parse_str((string)parse_url($this->requests[0]['url'], PHP_URL_QUERY), $historyQuery);
        $this->assertSame('/api/drive/nodes/8/events', strtok($this->findRequestPath(0), '?'));
        $this->assertSame(['limit' => '200', 'eventTypes' => 'created', 'eventGroup' => 'changes'], $historyQuery);
        $this->assertSame(1, $history->count());
        $this->assertNull($history->first()->actorName);
        $this->assertSame(['eventType' => 'LINKED', 'detail' => 'campaign 1'], $this->findRequestBody(1));
        $this->assertSame('LINKED', $hostEvent->eventType);
        $this->assertSame('/api/drive/spaces/5/changeSequence', $this->findRequestPath(2));
        $this->assertSame(17, $spaceSeq);
        $this->assertStringStartsWith('/api/drive/workingCopies/4/ownChanges?', $this->findRequestPath(3));
        $this->assertSame(1, $ownChanges->count());
    }

    public function testAHostEventTypeOfWrongShapeIsRefused(): void
    {
        $driveNode = new DriveNode();
        $driveNode->id = 8;
        $this->expectException(BadRequestException::class);
        static::getDriveChangesService()->recordHostEvent($driveNode, 'not-valid!');
    }

    public function testCrossSpaceSearchSendsTheFiltersAndReadsTheAnswer(): void
    {
        $this->queueJson('{"items":{"elements":[{"id":3,"driveSpaceId":2,"name":"Plan.pdf"}]},"nextContinuation":"50","supportedSearchFilters":["kinds"],"unsupportedFilters":["inContent"],"isCut":true}');
        $driveSearchRequest = new DriveSearchRequest();
        $driveSearchRequest->query = 'plan';
        $driveSearchRequest->kinds = [DriveSearchRequest::KIND_PDF];
        $driveSearchRequest->inContent = true;

        $driveSearchResult = static::getDriveSearchService()->searchReadableSpaces($driveSearchRequest, [2, 2, 0]);

        parse_str((string)parse_url($this->requests[0]['url'], PHP_URL_QUERY), $query);
        $this->assertSame('/api/drive/search', strtok($this->findRequestPath(0), '?'));
        $this->assertSame('PDF', $query['kinds']);
        $this->assertSame('2', $query['spaceIds']);
        $this->assertSame('50', $driveSearchResult->nextContinuation);
        $this->assertTrue($driveSearchResult->isCut);
        $this->assertSame(['inContent'], $driveSearchResult->unsupportedFilters);
        $this->assertSame(1, $driveSearchResult->items->count());

        $this->expectException(BadRequestException::class);
        static::getDriveSearchService()->searchReadableSpaces(new DriveSearchRequest());
    }

    public function testActorNamesFollowTheAudience(): void
    {
        $driveActorNamesService = new class () extends DriveActorNamesService {
            public function findAccountDisplayNames(array $accountIds): array
            {
                return array_intersect_key([9 => 'Ana', 10 => 'Ben'], array_flip($accountIds));
            }
        };
        $driveNodeListItem = new DriveNodeListItem();
        $driveNodeListItem->createdByPrincipalKey = 'account:9';
        $driveNodeListItem->trashedByPrincipalKey = 'system:purge';
        $driveActorNamesService->fillNames([$driveNodeListItem], DriveCallContext::AUDIENCE_INTERNAL);
        $this->assertSame('Ana', $driveNodeListItem->createdByName);
        $this->assertNull($driveNodeListItem->trashedByName);
        $this->assertSame('account:9', $driveNodeListItem->createdByPrincipalKey);

        $driveActorNamesService->fillNames([$driveNodeListItem], DriveCallContext::AUDIENCE_SHARED);
        $this->assertSame('Ana', $driveNodeListItem->createdByName);
        $this->assertNull($driveNodeListItem->createdByPrincipalKey);
        $this->assertSame(['account:10' => 'Ben'], $driveActorNamesService->findActorDisplayNames(['account:10', 'system:x', 'account:11'], DriveCallContext::AUDIENCE_INTERNAL));
    }

    public function testDeletedAccountsGetTheFallbackLabelAfterNamedUploadersNeverTheirKey(): void
    {
        $driveActorNamesService = new class () extends DriveActorNamesService {
            public function findAccountDisplayNames(array $accountIds): array
            {
                return array_intersect_key([9 => 'Zoe', 10 => 'Ana'], array_flip($accountIds));
            }
        };
        $driveNodesService = new class ($driveActorNamesService) extends DriveNodesService {
            public function __construct(protected DriveActorNamesService $testDriveActorNamesService)
            {
            }

            public function getDriveActorNamesService(): DriveActorNamesService
            {
                return $this->testDriveActorNamesService;
            }
        };
        $uploadersAnswer = '{"items":{"elements":['
            . '{"principalKey":"system:import","nodeCount":1,"fileCount":1},'
            . '{"principalKey":"account:44","nodeCount":2,"fileCount":2},'
            . '{"principalKey":"account:9","nodeCount":3,"fileCount":3},'
            . '{"principalKey":"account:10","nodeCount":4,"fileCount":4}]},"isTruncated":false}';
        $this->queueJson($uploadersAnswer, $uploadersAnswer, $uploadersAnswer);

        $driveUploaders = $this->asUser(fn() => $driveNodesService->findUploaderPage(5, null, false, true))->uploaders;
        $this->assertSame(['Ana', 'Zoe', DriveNodesService::LABEL_DELETED_UPLOADER, null], array_map(static fn(DriveUploader $driveUploader): ?string => $driveUploader->name, $driveUploaders->getElements()));
        $this->assertSame('account:44', $driveUploaders->getElements()[2]->principalKey);
        $this->assertTrue($driveUploaders->getElements()[2]->isDeletedAccount);
        $this->assertFalse($driveUploaders->getElements()[3]->isDeletedAccount);
        $this->assertSame(['account:10', 'account:9', 'account:44', 'system:import'], $this->asUser(fn() => $driveNodesService->findUploaderOrder(5)));

        // the SHARED audience: every uploader stays (names only), the deleted one under its label
        $sharedDriveUploaders = $this->asUser(fn() => $driveNodesService->findUploaderPage(5, null, false, true), DriveCallContext::AUDIENCE_SHARED)->uploaders;
        $this->assertSame(4, $sharedDriveUploaders->count());
        $this->assertNull($sharedDriveUploaders->getElements()[2]->principalKey);
        $this->assertSame(DriveNodesService::LABEL_DELETED_UPLOADER, $sharedDriveUploaders->getElements()[2]->name);
    }

    public function testHostOverridesTheDeletedUploaderLabel(): void
    {
        $driveActorNamesService = new class () extends DriveActorNamesService {
            public function findAccountDisplayNames(array $accountIds): array
            {
                return array_intersect_key([9 => 'Ana'], array_flip($accountIds));
            }
        };
        $driveNodesService = new class ($driveActorNamesService) extends DriveNodesService {
            public function __construct(protected DriveActorNamesService $testDriveActorNamesService)
            {
            }

            public function getDriveActorNamesService(): DriveActorNamesService
            {
                return $this->testDriveActorNamesService;
            }

            protected function buildDeletedUploaderLabel(DriveUploader $driveUploader): string
            {
                return $driveUploader->principalKey === 'account:44' ? 'Gelöschtes Konto' : '';
            }
        };
        $this->queueJson('{"items":{"elements":[{"principalKey":"account:44","nodeCount":1,"fileCount":1},'
            . '{"principalKey":"account:45","nodeCount":1,"fileCount":1},{"principalKey":"account:9","nodeCount":1,"fileCount":1}]}}');

        $driveUploaders = $this->asUser(fn() => $driveNodesService->findUploaders(5));

        // an empty label of the hook falls back to the package's
        $this->assertSame(['Ana', DriveNodesService::LABEL_DELETED_UPLOADER, 'Gelöschtes Konto'], array_map(static fn(DriveUploader $driveUploader): ?string => $driveUploader->name, $driveUploaders->getElements()));
    }

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    protected function asUser(callable $callback, string $audience = DriveCallContext::AUDIENCE_INTERNAL): mixed
    {
        $driveCallContext = new DriveCallContext();
        $driveCallContext->principalKey = 'account:9';
        $driveCallContext->audience = $audience;
        return static::getDriveCallContextsService()->runWithContext($driveCallContext, $callback);
    }

    public static function getDriveCallContextsService(): DriveCallContextsService
    {
        /** @var DriveCallContextsService $driveCallContextsService */
        $driveCallContextsService = DDDService::instance()->getService(DriveCallContextsService::class);
        return $driveCallContextsService;
    }

    public static function getDriveServiceSettingsService(): DriveServiceSettingsService
    {
        /** @var DriveServiceSettingsService $driveServiceSettingsService */
        $driveServiceSettingsService = DDDService::instance()->getService(DriveServiceSettingsService::class);
        return $driveServiceSettingsService;
    }

    public static function getDriveSpacesService(): DriveSpacesService
    {
        /** @var DriveSpacesService $driveSpacesService */
        $driveSpacesService = DDDService::instance()->getService(DriveSpacesService::class);
        return $driveSpacesService;
    }

    public static function getDriveNodesService(): DriveNodesService
    {
        /** @var DriveNodesService $driveNodesService */
        $driveNodesService = DDDService::instance()->getService(DriveNodesService::class);
        return $driveNodesService;
    }

    public static function getDriveChangesService(): DriveChangesService
    {
        /** @var DriveChangesService $driveChangesService */
        $driveChangesService = DDDService::instance()->getService(DriveChangesService::class);
        return $driveChangesService;
    }

    public static function getDriveSearchService(): DriveSearchService
    {
        /** @var DriveSearchService $driveSearchService */
        $driveSearchService = DDDService::instance()->getService(DriveSearchService::class);
        return $driveSearchService;
    }
}
