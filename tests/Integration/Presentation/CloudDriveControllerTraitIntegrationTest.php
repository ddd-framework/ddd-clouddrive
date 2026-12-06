<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Integration\Presentation;

use DDD\Domain\CloudDrive\Entities\Contexts\DriveScopeGrant;
use DDD\Domain\CloudDrive\Exceptions\DriveLocationNotFoundException;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceForbiddenException;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceNotFoundException;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveChildrenGetRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveCrossSpaceSearchGetRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveFolderCreateRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveFoldersGetRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveLocationResolveRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveNodeEventsGetRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveNodeGetRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveNodeMetadataRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveNodeMoveRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveNodesBulkRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveNodesTransferRequestDto;
use DDD\Domain\CloudDrive\Services\DriveSpaceTransfersService;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveSearchGetRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveSpaceGetRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveSpacesListGetRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveTrashGetRequestDto;
use DDD\Domain\CloudDrive\Services\DriveSpacesService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Tests\CloudDrive\Integration\Presentation\Support\PresentationDriveTestCase;

/**
 * The 32 routes of CloudDriveControllerTrait forward to the service route of the same shape and add the host's steps:
 * spaces, nodes, folders, move, metadata, trash and restore, lists and search, resolve, history, bulk actions; the
 * service's rights answer (404 unreadable, 403 no MANAGE) comes back as it is.
 */
class CloudDriveControllerTraitIntegrationTest extends PresentationDriveTestCase
{
    public function testSpacesAreListedWithTheHostsLabelsAndOneSpaceAnswersItsItem(): void
    {
        [$driveSpaceId, $scopeKey] = $this->createSpace('Labels');
        $this->asOwner($scopeKey, function () use ($driveSpaceId): void {
            /** @var DriveSpacesService $driveSpacesService */
            $driveSpacesService = DDDService::instance()->getService(DriveSpacesService::class);
            $listResponseDto = $this->controller->listDriveSpaces(new DriveSpacesListGetRequestDto(), $driveSpacesService);
            $listedSpaceIds = array_map(static fn($driveSpaceListItem): int => $driveSpaceListItem->id, $listResponseDto->items->getElements());
            $this->assertContains($driveSpaceId, $listedSpaceIds);
            $requestDto = new DriveSpaceGetRequestDto();
            $requestDto->driveSpaceId = $driveSpaceId;
            $spaceResponseDto = $this->controller->getDriveSpace($requestDto, $driveSpacesService);
            $this->assertSame($driveSpaceId, (int)$spaceResponseDto->driveSpace->id);
            $this->assertStringStartsWith('Labels ', $spaceResponseDto->item->displayName);
            $this->assertSame('DEFAULT', $spaceResponseDto->item->displayGroup);
            $this->assertTrue($spaceResponseDto->item->canManage);
            $this->assertJson((string)$spaceResponseDto->getContent());
        });
    }

    public function testFolderRoutesListsSearchResolveHistoryAndSingleNodeActions(): void
    {
        [$driveSpaceId, $scopeKey, $rootNodeId] = $this->createSpace();
        $this->asOwner($scopeKey, function () use ($driveSpaceId, $rootNodeId): void {
            $folderCreateRequestDto = new DriveFolderCreateRequestDto();
            $folderCreateRequestDto->driveSpaceId = $driveSpaceId;
            $folderCreateRequestDto->name = 'Reports';
            $folderResponseDto = $this->controller->createDriveFolder($folderCreateRequestDto);
            $folderNodeId = (int)$folderResponseDto->driveNode->id;
            $this->assertSame('Reports', $folderResponseDto->path);
            $this->assertSame('Account 7', $folderResponseDto->item->createdByName);
            $folderCreateRequestDto->name = 'Archive';
            $archiveNodeId = (int)$this->controller->createDriveFolder($folderCreateRequestDto)->driveNode->id;

            $childrenRequestDto = new DriveChildrenGetRequestDto();
            $childrenRequestDto->driveSpaceId = $driveSpaceId;
            $childrenResponseDto = $this->controller->listDriveChildren($childrenRequestDto);
            $childNames = array_map(static fn($driveNodeListItem): string => $driveNodeListItem->name, $childrenResponseDto->items->getElements());
            $this->assertSame(['Archive', 'Reports'], $childNames);
            $this->assertSame(2, $childrenResponseDto->driveNodes->count());

            $nodeRequestDto = new DriveNodeGetRequestDto();
            $nodeRequestDto->driveNodeId = $folderNodeId;
            $nodeResponseDto = $this->controller->getDriveNode($nodeRequestDto);
            $this->assertSame($rootNodeId, (int)$nodeResponseDto->ancestors->first()->id);

            $foldersRequestDto = new DriveFoldersGetRequestDto();
            $foldersRequestDto->driveSpaceId = $driveSpaceId;
            $this->assertCount(3, $this->controller->listDriveFolders($foldersRequestDto)->items->getElements());

            $moveRequestDto = new DriveNodeMoveRequestDto();
            $moveRequestDto->driveNodeId = $folderNodeId;
            $moveRequestDto->targetFolderNodeId = $archiveNodeId;
            $moveRequestDto->name = 'Reports 2026';
            $this->assertSame('Archive/Reports 2026', $this->controller->moveDriveNode($moveRequestDto)->path);

            $metadataRequestDto = new DriveNodeMetadataRequestDto();
            $metadataRequestDto->driveNodeId = $folderNodeId;
            $metadataRequestDto->tags = ['finance'];
            $metadataRequestDto->description = 'Yearly reports';
            $this->assertSame('Yearly reports', $this->controller->updateDriveNodeMetadata($metadataRequestDto)->driveNode->description);

            $searchRequestDto = new DriveSearchGetRequestDto();
            $searchRequestDto->driveSpaceId = $driveSpaceId;
            $searchRequestDto->query = 'Reports';
            $this->assertSame([$folderNodeId], array_map(static fn($driveNodeListItem): int => $driveNodeListItem->id, $this->controller->searchDriveNodes($searchRequestDto)->items->getElements()));
            $crossSearchRequestDto = new DriveCrossSpaceSearchGetRequestDto();
            $crossSearchRequestDto->query = 'Reports 2026';
            $crossSearchRequestDto->spaceIds = (string)$driveSpaceId;
            $this->assertSame([$folderNodeId], array_map(static fn($driveNodeListItem): int => $driveNodeListItem->id, $this->controller->searchDriveNodesAcrossSpaces($crossSearchRequestDto)->items->getElements()));

            $resolveRequestDto = new DriveLocationResolveRequestDto();
            $resolveRequestDto->driveSpaceId = $driveSpaceId;
            $resolveRequestDto->path = 'Archive/Reports 2026';
            $resolveResponseDto = $this->controller->resolveDriveLocation($resolveRequestDto);
            $this->assertSame($folderNodeId, $resolveResponseDto->item->id);
            $this->assertSame($driveSpaceId, $resolveResponseDto->driveSpaceId);
            $resolveRequestDto->path = 'Archive/Missing/deeper';
            try {
                $this->controller->resolveDriveLocation($resolveRequestDto);
                $this->fail('A missing path must answer 404 with the missing segment.');
            } catch (DriveLocationNotFoundException $driveLocationNotFoundException) {
                $this->assertSame('Missing', $driveLocationNotFoundException->missingSegment);
            }

            $trashRequestDto = new DriveNodeGetRequestDto();
            $trashRequestDto->driveNodeId = $folderNodeId;
            $this->assertNotNull($this->controller->trashDriveNode($trashRequestDto)->driveNode->trashedAt);
            $trashListRequestDto = new DriveTrashGetRequestDto();
            $trashListRequestDto->driveSpaceId = $driveSpaceId;
            $trashedItem = $this->controller->listDriveTrash($trashListRequestDto)->items->first();
            $this->assertSame($folderNodeId, $trashedItem->id);
            $this->assertSame('Account 7', $trashedItem->trashedByName);
            $this->assertNull($this->controller->restoreDriveNode($trashRequestDto)->driveNode->trashedAt);

            $eventsRequestDto = new DriveNodeEventsGetRequestDto();
            $eventsRequestDto->driveNodeId = $folderNodeId;
            $historyItems = $this->controller->listDriveNodeEvents($eventsRequestDto)->items->getElements();
            $this->assertNotEmpty($historyItems);
            $this->assertSame('Account 7', $historyItems[0]->actorName);
            $this->assertSame('account:7', $historyItems[0]->actorPrincipalKey);
        });
    }

    public function testBulkMoveTrashRestorePurgeAndEmptyTrash(): void
    {
        [$driveSpaceId, $scopeKey] = $this->createSpace();
        $this->asOwner($scopeKey, function () use ($driveSpaceId): void {
            $folderNodeIds = [];
            foreach (['Target', 'One', 'Two', 'Three'] as $folderName) {
                $folderCreateRequestDto = new DriveFolderCreateRequestDto();
                $folderCreateRequestDto->driveSpaceId = $driveSpaceId;
                $folderCreateRequestDto->name = $folderName;
                $folderNodeIds[$folderName] = (int)$this->controller->createDriveFolder($folderCreateRequestDto)->driveNode->id;
            }
            $bulkRequestDto = new DriveNodesBulkRequestDto();
            $bulkRequestDto->driveSpaceId = $driveSpaceId;
            $bulkRequestDto->driveNodeIds = [$folderNodeIds['One'], $folderNodeIds['Two']];
            $bulkRequestDto->targetFolderNodeId = $folderNodeIds['Target'];
            $this->assertSame(2, $this->controller->moveDriveNodes($bulkRequestDto)->result->processedCount);
            $bulkRequestDto->targetFolderNodeId = null;
            $bulkRequestDto->driveNodeIds = [$folderNodeIds['One'], $folderNodeIds['Three']];
            $this->assertSame(2, $this->controller->trashDriveNodes($bulkRequestDto)->result->processedCount);
            $bulkRequestDto->driveNodeIds = [$folderNodeIds['One']];
            $this->assertSame(1, $this->controller->restoreDriveNodes($bulkRequestDto)->result->processedCount);
            $bulkRequestDto->driveNodeIds = [$folderNodeIds['Three']];
            $this->assertSame(1, $this->controller->purgeDriveNodes($bulkRequestDto)->result->processedCount);
            $this->assertSame(0, $this->controller->emptyDriveTrash($this->buildSpaceRequest($driveSpaceId))->result->processedCount);
        });
    }

    public function testTheServicesRightsAnswerComesBackUnreadableIs404AndManageWithoutTheRightIs403(): void
    {
        [$driveSpaceId, $scopeKey] = $this->createSpace();
        $this->asUser('account:8', ['scope:other'], [DriveScopeGrant::RIGHT_READ], function () use ($driveSpaceId): void {
            $childrenRequestDto = new DriveChildrenGetRequestDto();
            $childrenRequestDto->driveSpaceId = $driveSpaceId;
            try {
                $this->controller->listDriveChildren($childrenRequestDto);
                $this->fail('An unreadable space must answer 404.');
            } catch (DriveServiceNotFoundException $driveServiceNotFoundException) {
                $this->assertSame(404, $driveServiceNotFoundException->serviceStatus);
            }
        });
        $this->asUser('account:8', [$scopeKey], [DriveScopeGrant::RIGHT_READ, DriveScopeGrant::RIGHT_WRITE], function () use ($driveSpaceId): void {
            try {
                $this->controller->emptyDriveTrash($this->buildSpaceRequest($driveSpaceId));
                $this->fail('Emptying the trash without MANAGE must answer 403.');
            } catch (DriveServiceForbiddenException $driveServiceForbiddenException) {
                $this->assertSame(403, $driveServiceForbiddenException->serviceStatus);
            }
        });
    }

    public function testATransferIsPreviewedAndMovesTheFoldersIntoTheTargetSpace(): void
    {
        [$sourceDriveSpaceId, $sourceScopeKey] = $this->createSpace('Source');
        [$targetDriveSpaceId, $targetScopeKey] = $this->createSpace('Target');
        $this->asUser('account:7', [$sourceScopeKey, $targetScopeKey], self::ALL_RIGHTS, function () use ($sourceDriveSpaceId, $targetDriveSpaceId): void {
            $folderCreateRequestDto = new DriveFolderCreateRequestDto();
            $folderCreateRequestDto->driveSpaceId = $sourceDriveSpaceId;
            $folderCreateRequestDto->name = 'Moving';
            $folderNodeId = (int)$this->controller->createDriveFolder($folderCreateRequestDto)->driveNode->id;
            $transferRequestDto = new DriveNodesTransferRequestDto();
            $transferRequestDto->driveSpaceId = $sourceDriveSpaceId;
            $transferRequestDto->driveNodeIds = [$folderNodeId];
            $transferRequestDto->targetDriveSpaceId = $targetDriveSpaceId;
            /** @var DriveSpaceTransfersService $driveSpaceTransfersService */
            $driveSpaceTransfersService = DDDService::instance()->getService(DriveSpaceTransfersService::class);
            $driveSpacesService = DDDService::instance()->getService(DriveSpacesService::class);
            $preview = $this->controller->previewDriveNodesTransfer($transferRequestDto, $driveSpacesService, $driveSpaceTransfersService)->preview;
            $this->assertSame(1, $preview->folderCount);
            $this->assertTrue($preview->isTransferable);
            $result = $this->controller->transferDriveNodes($transferRequestDto, $driveSpacesService, $driveSpaceTransfersService)->result;
            $this->assertNotNull($result->transferredNodes->findTargetDriveNodeId($folderNodeId));
        });
    }

    protected function buildSpaceRequest(int $driveSpaceId): DriveSpaceGetRequestDto
    {
        $requestDto = new DriveSpaceGetRequestDto();
        $requestDto->driveSpaceId = $driveSpaceId;
        return $requestDto;
    }
}
