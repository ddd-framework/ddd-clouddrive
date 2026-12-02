<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Integration\Core;

use DDD\Domain\Base\Entities\StaticRegistry;
use DDD\Domain\CloudDrive\Entities\Changes\DriveChangeEvent;
use DDD\Domain\CloudDrive\Entities\Contexts\DriveCallContext;
use DDD\Domain\CloudDrive\Entities\Contexts\DriveScopeGrant;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListQuery;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchRequest;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceBadRequestException;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceForbiddenException;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceNotFoundException;
use DDD\Domain\CloudDrive\Services\DriveActorNamesService;
use DDD\Domain\CloudDrive\Services\DriveChangesService;
use DDD\Domain\CloudDrive\Services\DriveContentGrantsService;
use DDD\Domain\CloudDrive\Services\DriveContentTokensService;
use DDD\Domain\CloudDrive\Services\DriveCopyOriginsService;
use DDD\Domain\CloudDrive\Services\DriveNodesService;
use DDD\Domain\CloudDrive\Services\DriveSearchService;
use DDD\Domain\CloudDrive\Services\DriveServiceSettingsService;
use DDD\Domain\CloudDrive\Services\DriveSpacesService;
use DDD\Domain\CloudDrive\Services\DriveVersionsService;
use DDD\Infrastructure\Exceptions\ForbiddenException;
use DDD\Infrastructure\Exceptions\NotFoundException;
use DDD\Infrastructure\Services\DDDService;

/**
 * The spaces, nodes, search and changes clients against the real drive server: every route they call (B1–B4,
 * K1–K5, C1–C17, G1–G3, I4, L2) and the refusals of the service's rights (404 without a grant, 403 without the right,
 * the shared audience on a write-locked space, a user on a system route).
 */
class SpacesNodesChangesIntegrationTest extends DriveCoreIntegrationTestCase
{
    /** @var string[] Services a host overrides at the same path: the package's own are tested here */
    public const array PACKAGE_SERVICES = [
        DriveActorNamesService::class, DriveNodesService::class, DriveChangesService::class, DriveSpacesService::class,
        DriveSearchService::class, DriveCopyOriginsService::class,
    ];

    public const string READER_PRINCIPAL_KEY = 'account:9002';

    protected function setUp(): void
    {
        foreach (static::PACKAGE_SERVICES as $serviceClass) {
            StaticRegistry::$frameworkToAppClassNames[$serviceClass] = $serviceClass;
        }
        parent::setUp();
        static::getDriveServiceSettingsService()->reset();
        static::getDriveContentTokensService()->setSecret('client-test-content-token-secret');
    }

    protected function tearDown(): void
    {
        foreach (static::PACKAGE_SERVICES as $serviceClass) {
            unset(StaticRegistry::$frameworkToAppClassNames[$serviceClass]);
        }
        static::getDriveServiceSettingsService()->reset();
        static::getDriveContentTokensService()->setSecret(null);
        parent::tearDown();
    }

    public function testSpaceKeyRoutesAndSpaceReads(): void
    {
        $driveSpacesService = static::getDriveSpacesService();
        $spaceKey = static::uniqueKey('spaces');
        $driveSpace = new DriveSpace();
        $driveSpace->spaceKey = $spaceKey;
        $driveSpace->audience = DriveSpace::AUDIENCE_INTERNAL;
        $driveSpace->title = 'Spaces test';
        $driveSpace->scopeKeys = ['scope:' . $spaceKey];

        // K1 twice: the same space; K2 finds it; an unknown key is null
        $createdSpace = $driveSpacesService->findOrCreateSpaceByKey($driveSpace);
        $this->assertSame((int)$createdSpace->id, (int)$driveSpacesService->findOrCreateSpaceByKey($driveSpace)->id);
        $this->assertSame((int)$createdSpace->id, (int)$driveSpacesService->findSpaceByKey($spaceKey)->id);
        $this->assertNull($driveSpacesService->findSpaceByKey(static::uniqueKey('missing')));
        $this->assertNotNull($createdSpace->rootNodeId ?? null);

        // K4 limits and title, K3 scope keys
        $limitedSpace = $driveSpacesService->updateSpaceLimits($createdSpace, 5000000, 1000000, null, 'Renamed');
        $this->assertSame('Renamed', $limitedSpace->title);
        $this->assertSame(5000000, (int)$limitedSpace->quotaBytes);
        $rescopedSpace = $driveSpacesService->replaceScopeKeys($createdSpace, ['scope:' . $spaceKey, 'scope:' . $spaceKey . ':second']);
        $this->assertContains('scope:' . $spaceKey . ':second', $rescopedSpace->scopeKeys);

        // B2 with rights, B1 list with the host labels, B4 by id, B3 settings as a manager
        $managerScopeKeys = ['scope:' . $spaceKey . ':second'];
        $this->asUser(self::WRITER_PRINCIPAL_KEY, $managerScopeKeys, [DriveScopeGrant::RIGHT_MANAGE], function () use ($driveSpacesService, $createdSpace): void {
            $this->assertSame((int)$createdSpace->id, (int)$driveSpacesService->requireSpaceWithRight((int)$createdSpace->id, DriveScopeGrant::RIGHT_MANAGE)->id);
            $listedIds = [];
            foreach ($driveSpacesService->listReadableSpaces()->getElements() as $driveSpaceListItem) {
                $listedIds[] = $driveSpaceListItem->id;
                $this->assertNotSame('', $driveSpaceListItem->displayName);
            }
            $this->assertContains((int)$createdSpace->id, $listedIds);
            $this->assertSame(1, $driveSpacesService->findSpacesByIds([(int)$createdSpace->id, 999999999])->count());
            $this->assertSame([(int)$createdSpace->id], $driveSpacesService->findSpaceIdsWithRight([(int)$createdSpace->id], DriveScopeGrant::RIGHT_WRITE));
            $driveSpaceListItems = $driveSpacesService->buildSpaceListItems($driveSpacesService->findSpacesByIds([(int)$createdSpace->id]));
            $this->assertTrue($driveSpaceListItems->first()->canManage);
            $settledSpace = $driveSpacesService->updateSpaceSettings($createdSpace, true, null, null);
            $this->assertTrue((bool)$settledSpace->isAudienceWriteLocked);
            $this->assertSame((int)$createdSpace->id, (int)$driveSpacesService->findReadableSpaceByMountName('space-' . $createdSpace->id)?->id);
        });

        // K5: a SYSTEM query of the kind finds it; L2 answers the kinds
        $kindSpaceIds = [];
        foreach ($this->asSystem(fn() => $driveSpacesService->findSpacesByKind(DriveSpace::DEFAULT_SPACE_KIND))->getElements() as $kindSpace) {
            $kindSpaceIds[] = (int)$kindSpace->id;
        }
        $this->assertContains((int)$createdSpace->id, $kindSpaceIds);
        $this->assertNotNull(static::getDriveServiceSettingsService()->findSpaceKindSettings(DriveSpace::DEFAULT_SPACE_KIND));
    }

    public function testRightsRefusals(): void
    {
        $driveSpace = $this->createSpace('rights');
        $driveSpacesService = static::getDriveSpacesService();
        $driveNodesService = static::getDriveNodesService();

        // no grant: 404, the client answers "not found" and null
        $this->asUser(self::READER_PRINCIPAL_KEY, ['scope:other'], [DriveScopeGrant::RIGHT_WRITE], function () use ($driveSpacesService, $driveSpace): void {
            $this->assertNull($driveSpacesService->findSpaceWithRight((int)$driveSpace->id, DriveScopeGrant::RIGHT_READ));
            $this->expectException(NotFoundException::class);
            $driveSpacesService->requireSpaceWithRight((int)$driveSpace->id);
        });
    }

    public function testReadersAreRefusedWritesAndUsersTheSystemRoutes(): void
    {
        $driveSpace = $this->createSpace('rights');
        $driveSpacesService = static::getDriveSpacesService();
        $driveNodesService = static::getDriveNodesService();
        $rootNode = $this->asSystem(fn() => $driveNodesService->findRootNode($driveSpace));

        $this->asUser(self::READER_PRINCIPAL_KEY, [static::buildScopeKey($driveSpace)], [DriveScopeGrant::RIGHT_READ], function () use ($driveSpacesService, $driveNodesService, $driveSpace, $rootNode): void {
            $this->assertNotNull($driveSpacesService->findSpaceWithRight((int)$driveSpace->id, DriveScopeGrant::RIGHT_READ));
            $this->assertNull($driveSpacesService->findSpaceWithRight((int)$driveSpace->id, DriveScopeGrant::RIGHT_WRITE));
            try {
                $driveSpacesService->requireSpaceWithRight((int)$driveSpace->id, DriveScopeGrant::RIGHT_WRITE);
                $this->fail('A reader holds no WRITE.');
            } catch (ForbiddenException) {
                $this->addToAssertionCount(1);
            }
            try {
                $driveNodesService->createFolder($driveSpace, $rootNode, 'refused');
                $this->fail('A reader cannot create a folder.');
            } catch (DriveServiceForbiddenException) {
                $this->addToAssertionCount(1);
            }
            try {
                $driveSpacesService->updateSpaceSettings($driveSpace, true, null, null);
                $this->fail('A reader cannot change the settings (MANAGE).');
            } catch (DriveServiceForbiddenException) {
                $this->addToAssertionCount(1);
            }
            try {
                static::getDriveServiceClient()->requestJson('GET', '/system/spaces/keys/' . rawurlencode((string)$driveSpace->spaceKey));
                $this->fail('A user call on a system route is refused.');
            } catch (DriveServiceForbiddenException) {
                $this->addToAssertionCount(1);
            }
        });

        // the shared audience cannot write in a space locked for it
        $this->asSystem(fn() => $driveSpacesService->updateSpaceLimits($driveSpace, null, null, true, null));
        $this->asUser(self::WRITER_PRINCIPAL_KEY, [static::buildScopeKey($driveSpace)], [DriveScopeGrant::RIGHT_WRITE], function () use ($driveNodesService, $driveSpace, $rootNode): void {
            $this->expectException(DriveServiceForbiddenException::class);
            $driveNodesService->createFolder($driveSpace, $rootNode, 'locked');
        }, DriveCallContext::AUDIENCE_SHARED);
    }

    public function testFolderRoutesOfOneSpace(): void
    {
        $driveSpace = $this->createSpace('nodes');
        $driveNodesService = static::getDriveNodesService();
        $driveChangesService = static::getDriveChangesService();
        $this->asWriterOf($driveSpace, function () use ($driveSpace, $driveNodesService, $driveChangesService): void {
            $rootNode = $driveNodesService->findRootNode($driveSpace);
            $this->assertNotNull($rootNode);
            $this->assertTrue($rootNode->isRoot());
            $sequenceBefore = $driveChangesService->findNewestChangeId((int)$driveSpace->id);

            // C8, C9, C17
            $reportsNode = $driveNodesService->createFolder($driveSpace, $rootNode, 'reports');
            $nestedNode = $driveNodesService->findOrCreateFolderPath($driveSpace, 'reports/2026/q1');
            $this->assertSame('q1', $nestedNode->name);
            $this->assertSame('reports (2)', $driveNodesService->findFreeName($rootNode, 'reports'));
            try {
                $driveNodesService->createFolder($driveSpace, $rootNode, 'reports');
                $this->fail('A taken name is refused.');
            } catch (DriveServiceBadRequestException|\DDD\Domain\CloudDrive\Exceptions\DriveServiceConflictException) {
                $this->addToAssertionCount(1);
            }

            // C7, C6, location resolution with a node reference and a mount path
            $this->assertSame('reports/2026/q1', $driveNodesService->buildPath($nestedNode));
            $ancestorNames = [];
            foreach ($driveNodesService->findAncestors($nestedNode)->getElements() as $ancestorNode) {
                $ancestorNames[] = (string)$ancestorNode->name;
            }
            $this->assertSame(['reports', '2026'], array_slice($ancestorNames, -2));
            $this->assertSame((int)$nestedNode->id, (int)$driveNodesService->findNodeByPath($driveSpace, '/reports/2026/q1/')?->id);
            $this->assertNull($driveNodesService->findNodeByPath($driveSpace, 'reports/missing'));
            $this->assertSame((int)$reportsNode->id, (int)$driveNodesService->findChildByName($rootNode, 'reports')?->id);
            $resolution = $driveNodesService->resolveLocation($driveSpace, 'drive/' . $nestedNode->id);
            $this->assertSame('reports/2026/q1', $resolution->path);
            $mountResolution = $driveNodesService->resolveLocation($driveSpace, '/workspace/drivespaces/space-' . $driveSpace->id . '/reports/2026');
            $this->assertSame('reports/2026', $mountResolution->path);
            $this->assertNotNull($mountResolution->item);

            // C1 children and list pages, C2 folders
            $childNames = [];
            foreach ($driveNodesService->findChildren($rootNode)->getElements() as $childNode) {
                $childNames[] = (string)$childNode->name;
            }
            $this->assertContains('reports', $childNames);
            $driveNodeListQuery = new DriveNodeListQuery();
            $driveNodeListQuery->isRecursive = true;
            $driveNodeListQuery->nameQuery = 'q1';
            $listPage = $driveNodesService->findNodeListPage($driveSpace, $driveNodeListQuery);
            $this->assertSame(1, $listPage->items->count());
            $this->assertSame('q1', $listPage->items->first()->name);
            $folderNames = [];
            foreach ($driveNodesService->findFoldersOfSpace($driveSpace)->getElements() as $folderNode) {
                $folderNames[] = (string)$folderNode->name;
            }
            $this->assertContains('2026', $folderNames);
            $listItems = $driveNodesService->buildListItems($driveNodesService->findChildren($rootNode), $driveSpace);
            $this->assertGreaterThanOrEqual(1, $listItems->count());

            // C3 name search, C4 search over the readable spaces
            $this->assertSame((int)$nestedNode->id, (int)$driveNodesService->searchNodesByName([(int)$driveSpace->id], 'q1')->first()?->id);
            $driveSearchRequest = new DriveSearchRequest();
            $driveSearchRequest->query = 'q1';
            $driveSearchRequest->kinds = [DriveSearchRequest::KIND_FOLDER];
            $driveSearchResult = static::getDriveSearchService()->searchReadableSpaces($driveSearchRequest, [(int)$driveSpace->id]);
            $this->assertSame((int)$nestedNode->id, $driveSearchResult->items->first()?->id);

            // C10 rename and move, C11 metadata
            $movedNode = $driveNodesService->moveNode($nestedNode, $reportsNode, 'first-quarter');
            $this->assertSame('first-quarter', $movedNode->name);
            $this->assertSame((int)$reportsNode->id, (int)$movedNode->parentNodeId);
            $taggedNode = $driveNodesService->updateMetadata($movedNode, ['Finance'], 'The first quarter');
            $this->assertSame('The first quarter', $taggedNode->description);
            $this->assertContains('finance', $taggedNode->getTagList());

            // C12 trash, C5 trash list, C13 restore
            $trashedNode = $driveNodesService->trashNode($taggedNode);
            $this->assertTrue($trashedNode->isTrashed());
            $trashPage = $driveNodesService->findTrashPage($driveSpace);
            $this->assertSame((int)$taggedNode->id, $trashPage->items->first()?->id);
            $this->assertSame('account:9001', $trashPage->items->first()?->trashedByPrincipalKey);
            $this->assertFalse($driveNodesService->restoreNode($trashedNode)->isTrashed());

            // C14 the history, I4 moved on (C15: testAHostEventShowsInTheHistory)
            $historyTypes = [];
            foreach ($driveChangesService->buildNodeHistory($taggedNode, 50)->getElements() as $historyItem) {
                $historyTypes[] = $historyItem->eventType;
            }
            $this->assertContains(DriveChangeEvent::EVENT_TRASHED, $historyTypes);
            $this->assertGreaterThan($sequenceBefore, $driveChangesService->findNewestChangeId((int)$driveSpace->id));
            try {
                $driveChangesService->recordHostEvent($taggedNode, 'TRASHED');
                $this->fail('A drive event type is no host event.');
            } catch (DriveServiceBadRequestException) {
                $this->addToAssertionCount(1);
            }

            // G1–G3 in bulk
            $archiveNode = $driveNodesService->createFolder($driveSpace, $rootNode, 'archive');
            $this->assertSame(1, $driveNodesService->moveNodes($driveSpace, [(int)$taggedNode->id], $archiveNode)->processedCount);
            $this->assertSame(1, $driveNodesService->trashNodes($driveSpace, [(int)$archiveNode->id])->processedCount);
            $this->assertSame(1, $driveNodesService->restoreNodes($driveSpace, [(int)$archiveNode->id])->processedCount);
            $this->assertSame('archive/first-quarter', $driveNodesService->buildPath($taggedNode));
        });
    }

    public function testAHostEventShowsInTheHistory(): void
    {
        $driveSpace = $this->createSpace('hostEvents');
        $driveNodesService = static::getDriveNodesService();
        $driveChangesService = static::getDriveChangesService();
        $this->asWriterOf($driveSpace, function () use ($driveSpace, $driveNodesService, $driveChangesService): void {
            $folderNode = $driveNodesService->findOrCreateFolderPath($driveSpace, 'linked');
            $hostEvent = $driveChangesService->recordHostEvent($folderNode, 'LINKED', 'campaign 7');
            if ($hostEvent === null) {
                // the service answers no item when its activity table is missing (DriveActivityEventsService::isActivityTableAvailable())
                $this->markTestIncomplete('The drive server of the test has no activity table: C15 records nothing.');
            }
            $this->assertSame('LINKED', $hostEvent->eventType);
            $this->assertSame('account:9001', $hostEvent->actorPrincipalKey);
            $historyTypes = [];
            foreach ($driveChangesService->buildNodeHistory($folderNode, 50)->getElements() as $historyItem) {
                $historyTypes[] = $historyItem->eventType;
            }
            $this->assertContains('LINKED', $historyTypes);
        });
    }

    public function testAFileCardAndItsListItemAndCopyOrigin(): void
    {
        $driveSpace = $this->createSpace('cards');
        $driveNodesService = static::getDriveNodesService();
        $this->asWriterOf($driveSpace, function () use ($driveSpace, $driveNodesService): void {
            $driveFileWriteResult = static::getDriveVersionsService()->writeFileContent($driveSpace, 'notes/plan.txt', static::uniqueContent('plan'), 'text/plain');
            $fileNode = $driveFileWriteResult->driveNode;
            $this->assertNotNull($fileNode);

            $driveNodeDetails = $driveNodesService->findNodeDetails((int)$fileNode->id);
            $this->assertSame('notes/plan.txt', $driveNodeDetails->path);
            $this->assertSame('account:9001', $driveNodeDetails->item?->createdByPrincipalKey);
            $this->assertNull(static::getDriveCopyOriginsService()->findCopyOriginOfNode($driveNodeDetails->driveNode, 9001));

            $listItems = $driveNodesService->buildListItems($driveNodesService->findChildren($driveNodesService->findNodeByPath($driveSpace, 'notes')), $driveSpace);
            $this->assertSame('plan.txt', $listItems->first()?->name);

            // C16
            $driveFileCards = static::getDriveContentGrantsService()->findFileCards(['drive/' . $fileNode->id, 'drive/999999999']);
            $this->assertSame(1, $driveFileCards->count());
        });
    }

    public function testAnUnreadableNodeIsNullAndAMissingPathIsNotFound(): void
    {
        $driveSpace = $this->createSpace('missing');
        $driveNodesService = static::getDriveNodesService();
        $this->asWriterOf($driveSpace, function () use ($driveSpace, $driveNodesService): void {
            $this->assertNull($driveNodesService->findNodeDetails(999999999));
            $this->assertNull($driveNodesService->find(999999999));
            try {
                $driveNodesService->resolveLocation($driveSpace, 'missing/deeper');
                $this->fail('A missing path is not found.');
            } catch (\DDD\Domain\CloudDrive\Exceptions\DriveLocationNotFoundException|DriveServiceNotFoundException) {
                $this->addToAssertionCount(1);
            }
        });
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

    public static function getDriveCopyOriginsService(): DriveCopyOriginsService
    {
        /** @var DriveCopyOriginsService $driveCopyOriginsService */
        $driveCopyOriginsService = DDDService::instance()->getService(DriveCopyOriginsService::class);
        return $driveCopyOriginsService;
    }

    public static function getDriveVersionsService(): DriveVersionsService
    {
        /** @var DriveVersionsService $driveVersionsService */
        $driveVersionsService = DDDService::instance()->getService(DriveVersionsService::class);
        return $driveVersionsService;
    }

    public static function getDriveContentGrantsService(): DriveContentGrantsService
    {
        /** @var DriveContentGrantsService $driveContentGrantsService */
        $driveContentGrantsService = DDDService::instance()->getService(DriveContentGrantsService::class);
        return $driveContentGrantsService;
    }

    public static function getDriveServiceSettingsService(): DriveServiceSettingsService
    {
        /** @var DriveServiceSettingsService $driveServiceSettingsService */
        $driveServiceSettingsService = DDDService::instance()->getService(DriveServiceSettingsService::class);
        return $driveServiceSettingsService;
    }

    public static function getDriveContentTokensService(): DriveContentTokensService
    {
        /** @var DriveContentTokensService $driveContentTokensService */
        $driveContentTokensService = DDDService::instance()->getService(DriveContentTokensService::class);
        return $driveContentTokensService;
    }
}
