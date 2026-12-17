<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Admin\CloudDrive;

use DDD\Domain\CloudDrive\Services\DriveArchivesService;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveArchiveCreateRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveArchiveResponseDto;
use DDD\Domain\CloudDrive\Entities\Contexts\DriveScopeGrant;
use DDD\Domain\CloudDrive\Entities\Remote\DriveServiceRequestParts;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveLocationReference;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListPage;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListQuery;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodes;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpaceListItem;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpaceListItems;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileVersion;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileWriteResult;
use DDD\Domain\CloudDrive\Exceptions\DriveLocationNotFoundException;
use DDD\Domain\CloudDrive\Services\AI\DriveAgentConversationNotesService;
use DDD\Domain\CloudDrive\Services\Content\DriveHostUrlsService;
use DDD\Domain\CloudDrive\Services\Content\DriveUploadBytesService;
use DDD\Domain\CloudDrive\Services\DriveActorNamesService;
use DDD\Domain\CloudDrive\Services\DriveCallContextsService;
use DDD\Domain\CloudDrive\Services\DriveNodesService;
use DDD\Domain\CloudDrive\Services\DriveSearchService;
use DDD\Domain\CloudDrive\Services\DriveSpacesService;
use DDD\Domain\CloudDrive\Services\DriveSpaceTransfersService;
use DDD\Domain\CloudDrive\Services\DriveUploadNameChecksService;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceClient;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceResponse;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\Exception;
use DDD\Infrastructure\Exceptions\ForbiddenException;
use DDD\Infrastructure\Exceptions\InternalErrorException;
use DDD\Infrastructure\Exceptions\NotFoundException;
use DDD\Infrastructure\Services\DDDService;
use DDD\Domain\CloudDrive\Entities\Content\DriveFileCards;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveAdminService;
use DDD\Infrastructure\Services\AuthService;
use DDD\Modules\CloudDrive\CloudDriveModule;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchQueryTranslation;
use DDD\Domain\CloudDrive\Services\Search\DriveSearchQueryTranslationService;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveChangeEventsGetResponseDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveChildrenGetRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveFamilyCountsGetResponseDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveContentGetRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveContentGrantResponseDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveCrossSpaceSearchGetRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveCrossSpaceSearchGetResponseDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveFileCardsRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveFileCardsResponseDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveFileVersionsGetResponseDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveFolderCreateRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveFoldersGetRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveFoldersGetResponseDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveLocationResolveRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveLocationResolveResponseDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveNodeEventsGetRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveNodeGetRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveNodeGetResponseDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveNodeMetadataRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveNodeMoveRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveNodesBulkRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveNodesBulkResponseDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveNodesCopyRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveNodesCopyResponseDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveNodesGetResponseDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveNodesTransferRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveRenditionGetRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveRenditionResponseDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveSearchGetRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveSpaceGetRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveSpaceOfferOpenRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveSpacesListGetRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveSpaceGetResponseDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveSpaceTitlePostRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveSpacesGetResponseDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveSpaceTransferPreviewResponseDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveSpaceTransferResponseDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveTrashGetRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveTrashOverviewGetRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveTrashOverviewGetResponseDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveTrashedVersionsGetResponseDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveVersionsBulkRequestDto;
use DDD\Domain\CloudDrive\Entities\Trash\DriveTrashArea;
use DDD\Domain\CloudDrive\Entities\Trash\DriveTrashAreas;
use DDD\Domain\CloudDrive\Entities\Trash\DriveTrashEntries;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItems;
use DDD\Domain\CloudDrive\Services\DriveServiceSettingsService;
use DDD\Domain\CloudDrive\Services\DriveTrashOverviewService;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveUploadBytesResponseDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveUploadCompleteRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveUploadContentPutRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveUploadNameCheckRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveUploadNameChecksResponseDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveUploadPartPutRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveUploadPartsRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveUploadReservationResponseDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveUploadReserveRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveUploadersGetRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveUploadersGetResponseDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveVersionRestoreRequestDto;
use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\Dtos\RestResponseDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;
use DDD\Presentation\Base\OpenApi\Attributes\Summary;
use DDD\Presentation\Base\Router\Routes\Get;
use DDD\Presentation\Base\Router\Routes\Post;
use DDD\Presentation\Base\Router\Routes\Put;
use ReflectionObject;
use ReflectionProperty;
use stdClass;
use Symfony\Component\HttpFoundation\Request;

/**
 * The drive screen's backend: spaces, folders, files, uploads (reserve, parts, complete), content URLs, PDF renditions
 * of Office files, file cards, move, tags, trash and restore, name search, filtered lists, the folder tree, the trash
 * list, versions and their restore, resolving a pasted location (path bar, deep link), a node's history, bulk move /
 * trash / restore, purge and emptying the trash, the move to another space. A host mounts it with one controller that
 * sets the path prefix, the tag and the access (`#[Route('/common/cloudDrive')] class AdminCloudDriveController extends
 * AdminController { use CloudDriveControllerTrait; }`). The access hook {@see throwForbiddenUnlessCloudDriveAccessAllowed()}
 * runs first in every action. A second controller with its own path, access hook and {@see getDriveAudience()} returning
 * SHARED mounts the same actions for the shared audience (partners): reads, writes where the space is not write-locked
 * for them, no manage actions.
 *
 * Since 0.10 the drive is a service: every route keeps its path and DTOs and forwards to the
 * service route of the same shape under the caller's call context (the service checks the rights), then adds what only
 * the host knows: names beside principal keys ({@see DriveActorNamesService}), its own URLs (content, thumbnails, deep
 * links, {@see DriveHostUrlsService}), the labels and order of spaces, a mount name resolved to a space, the agent note
 * after an upload, the links of the application on a move to another space. Upload bytes pass the host: the browser PUTs
 * to routes 8 and 9 as before and the host streams the body on ({@see DriveUploadBytesService}); no reservation answer
 * carries the service's byte routes or its upload token.
 */
trait CloudDriveControllerTrait
{
    /** @var string[] Search parameters the host reads itself and never sends to the drive service */
    public const array HOST_ONLY_SEARCH_PARAMETER_NAMES = ['translateQuery'];

    /** An application whose rule is an account predicate, not a role, throws ForbiddenException here */
    protected function throwForbiddenUnlessCloudDriveAccessAllowed(): void
    {
    }

    /**
     * The audience the callers of this controller act as: INTERNAL (staff, the default) or SHARED (a partner mount:
     * reads, writes only where the space is not write-locked for its audience, never manages — purge, empty trash and
     * the other staff-only actions answer 403).
     */
    protected function getDriveAudience(): string
    {
        return DriveSpace::AUDIENCE_INTERNAL;
    }

    /**
     * Runs first in every action: the access hook, then the controller's audience for every drive call of the request
     * (the `audience` of the call context).
     *
     * @throws ForbiddenException
     * @throws BadRequestException
     */
    protected function prepareCloudDriveAction(): void
    {
        $this->throwForbiddenUnlessCloudDriveAccessAllowed();
        /** @var DriveCallContextsService $driveCallContextsService */
        $driveCallContextsService = DDDService::instance()->getService(DriveCallContextsService::class);
        $driveCallContextsService->setCurrentAudience($this->getDriveAudience());
    }

    /**
     * The drive spaces the caller may read, in the host's labels and order.
     *
     * @throws Exception
     */
    #[Get('/spaces/list')]
    #[Summary('DriveSpaces List')]
    public function listDriveSpaces(DriveSpacesListGetRequestDto $requestDto, DriveSpacesService $driveSpacesService): DriveSpacesGetResponseDto
    {
        $this->prepareCloudDriveAction();
        /** @var DriveSpacesGetResponseDto $responseDto */
        $responseDto = $this->forwardToDriveService('GET', '/spaces/list', null, DriveSpacesGetResponseDto::class);
        $includesHiddenSpaces = ($requestDto->includeHiddenSpaces ?? false) && $driveSpacesService->mayListHiddenSpaces();
        if (!$includesHiddenSpaces) {
            $this->removeHiddenDriveSpaces($responseDto, $driveSpacesService);
        }
        $this->applyDriveSpaceLabels($responseDto->items, $responseDto->driveSpaces->getElements(), $driveSpacesService);
        $responseDto->offeredSpaces = $driveSpacesService->buildOfferedSpaceListItems($responseDto->items ?? new DriveSpaceListItems(), $responseDto->driveSpaces->getElements());
        return $responseDto;
    }

    /** Leaves out of a list answer the spaces the host hides in lists ({@see DriveSpacesService::isSpaceHiddenInList()}) */
    protected function removeHiddenDriveSpaces(DriveSpacesGetResponseDto $responseDto, DriveSpacesService $driveSpacesService): void
    {
        $hiddenSpaceIds = [];
        foreach ($responseDto->driveSpaces->getElements() as $driveSpace) {
            if ($driveSpacesService->isSpaceHiddenInList($driveSpace)) {
                $hiddenSpaceIds[(int)$driveSpace->id] = true;
                $responseDto->driveSpaces->remove($driveSpace);
            }
        }
        if ($hiddenSpaceIds === [] || $responseDto->items === null) {
            return;
        }
        foreach ($responseDto->items->getElements() as $driveSpaceListItem) {
            if (isset($hiddenSpaceIds[$driveSpaceListItem->id])) {
                $responseDto->items->remove($driveSpaceListItem);
            }
        }
    }

    /**
     * One drive space with its counters.
     *
     * @throws Exception
     */
    #[Get('/spaces/{driveSpaceId}')]
    #[Summary('DriveSpace Details')]
    public function getDriveSpace(DriveSpaceGetRequestDto $requestDto, DriveSpacesService $driveSpacesService): DriveSpaceGetResponseDto
    {
        $this->prepareCloudDriveAction();
        /** @var DriveSpaceGetResponseDto $responseDto */
        $responseDto = $this->forwardToDriveService('GET', '/spaces/' . $requestDto->driveSpaceId, $requestDto, DriveSpaceGetResponseDto::class);
        if ($responseDto->item !== null) {
            $driveSpaceListItems = new DriveSpaceListItems();
            $driveSpaceListItems->add($responseDto->item);
            $this->applyDriveSpaceLabels($driveSpaceListItems, [$responseDto->driveSpace], $driveSpacesService);
        }
        return $responseDto;
    }

    /**
     * Renames a drive space whose name no record sets (a library, a free space; MANAGE right on the space). The name of
     * an anchored space (the host's anchors, an eval run, a connected drive:
     * DriveSpaceAnchorsService::getSpaceKindsWithSystemTitle()) follows its record: 400. Answers the space as
     * `GET …/spaces/{driveSpaceId}` with its new label.
     *
     * @throws BadRequestException a space whose name follows its record, an empty or too long name
     * @throws ForbiddenException the caller does not manage the space
     * @throws NotFoundException the caller cannot read the space
     * @throws Exception
     */
    #[Post('/spaces/{driveSpaceId}/title')]
    #[Summary('DriveSpace Rename')]
    public function renameDriveSpace(DriveSpaceTitlePostRequestDto $requestDto, DriveSpacesService $driveSpacesService): DriveSpaceGetResponseDto
    {
        $this->prepareCloudDriveAction();
        $driveSpacesService->renameSpace($requestDto->driveSpaceId, $requestDto->title);
        $driveSpaceGetRequestDto = new DriveSpaceGetRequestDto();
        $driveSpaceGetRequestDto->driveSpaceId = $requestDto->driveSpaceId;
        return $this->getDriveSpace($driveSpaceGetRequestDto, $driveSpacesService);
    }

    /**
     * Opens a space the caller is offered before it exists (`offeredSpaces` of the space list, e.g. its own space): the
     * host creates it the first time (DriveSpaceAnchorsService::createOfferedSpace(), idempotent: a second or a
     * concurrent call answers the same space), then it is answered as `GET …/spaces/{driveSpaceId}`. Nothing else
     * creates an offered space: listing the spaces never does.
     *
     * @throws NotFoundException the caller is offered no space under this key
     * @throws Exception
     */
    #[Post('/spaceOffers/{offerKey}/open')]
    #[Summary('DriveSpace Open Offered')]
    public function openOfferedDriveSpace(DriveSpaceOfferOpenRequestDto $requestDto, DriveSpacesService $driveSpacesService): DriveSpaceGetResponseDto
    {
        $this->prepareCloudDriveAction();
        $driveSpace = $driveSpacesService->openOfferedSpace($requestDto->offerKey);
        $driveSpaceGetRequestDto = new DriveSpaceGetRequestDto();
        $driveSpaceGetRequestDto->driveSpaceId = (int)$driveSpace->id;
        return $this->getDriveSpace($driveSpaceGetRequestDto, $driveSpacesService);
    }

    /**
     * One page of a folder (the root when no folder is given); with filters, another order or `recursive` one page
     * of the matching nodes of the folder or the whole space.
     *
     * @throws Exception
     */
    #[Get('/spaces/{driveSpaceId}/children')]
    #[Summary('DriveNodes List')]
    public function listDriveChildren(DriveChildrenGetRequestDto $requestDto): DriveNodesGetResponseDto
    {
        $this->prepareCloudDriveAction();
        /** @var DriveNodesGetResponseDto $responseDto */
        // system nodes only when asked for (not given: hidden); always sent, so the service's own rule (shown to a
        // manager when the parameter is absent) never applies
        $extraQuery = ['includeSystem' => $requestDto->includeSystem ?? false] + $this->buildUploaderOrderQuery($requestDto->driveSpaceId, $requestDto->orderBy);
        $responseDto = $this->forwardToDriveService('GET', '/spaces/' . $requestDto->driveSpaceId . '/children', $requestDto, DriveNodesGetResponseDto::class, false, [], $extraQuery);
        $this->applyHostStepsToListItems($responseDto->items);
        return $responseDto;
    }

    /**
     * Files and folders of a space as one ZIP download: folders with everything below them, files without released
     * content (not yet checked, blocked) left out and listed in `_not-included.txt` inside the ZIP, name collisions as
     * `name (2).ext`. The service streams the ZIP from the store; `archive.downloadUrl` is the host's URL (like a
     * file's content URL, valid until `archive.expiresAt`). Above the service's limits: 400 `ARCHIVE_LIMIT_EXCEEDED`;
     * nothing downloadable: 400 `ARCHIVE_EMPTY`.
     *
     * @throws Exception
     */
    #[Post('/spaces/{driveSpaceId}/archives')]
    #[Summary('DriveArchive Create')]
    public function createDriveArchive(DriveArchiveCreateRequestDto $requestDto): DriveArchiveResponseDto
    {
        $this->prepareCloudDriveAction();
        /** @var DriveArchivesService $driveArchivesService */
        $driveArchivesService = DDDService::instance()->getService(DriveArchivesService::class);
        $responseDto = new DriveArchiveResponseDto();
        $responseDto->archive = $driveArchivesService->prepareNodeArchive($requestDto->driveSpaceId, $requestDto->driveNodeIds, $requestDto->fileName, (bool)$requestDto->includeSystem);
        return $responseDto;
    }

    /**
     * Who created the live files and folders of a space, of a folder's children or (with `recursive`) of a folder and
     * everything below it, by name: the choice list of the uploader filter (`uploadedBy` takes the `principalKey`).
     * The SHARED audience gets the names only.
     *
     * @throws Exception
     */
    #[Get('/spaces/{driveSpaceId}/uploaders')]
    #[Summary('DriveUploaders List')]
    public function listDriveUploaders(DriveUploadersGetRequestDto $requestDto): DriveUploadersGetResponseDto
    {
        $this->prepareCloudDriveAction();
        $driveUploadersPage = $this->getDriveNodesService()->findUploaderPage(
            $requestDto->driveSpaceId,
            $requestDto->folderNodeId,
            (bool)$requestDto->recursive,
            (bool)$requestDto->includeSystem
        );
        $responseDto = new DriveUploadersGetResponseDto();
        $responseDto->items = $driveUploadersPage->uploaders;
        $responseDto->isTruncated = $driveUploadersPage->isTruncated;
        return $responseDto;
    }

    /**
     * How many files of each family the list of `children`'s parameters holds under every other filter (`family`,
     * `families`, order and paging are ignored), plus its files and folders: the numbers next to a type filter. Takes
     * exactly the parameters of `children` (folder, `recursive`, `query`, dates, `uploadedBy` …).
     *
     * @throws Exception
     */
    #[Get('/spaces/{driveSpaceId}/familyCounts')]
    #[Summary('DriveFamilyCounts Get')]
    public function getDriveFamilyCounts(DriveChildrenGetRequestDto $requestDto): DriveFamilyCountsGetResponseDto
    {
        $this->prepareCloudDriveAction();
        /** @var DriveFamilyCountsGetResponseDto $responseDto */
        $responseDto = $this->forwardToDriveService(
            'GET',
            '/spaces/' . $requestDto->driveSpaceId . '/familyCounts',
            $requestDto,
            DriveFamilyCountsGetResponseDto::class,
            false,
            ['family', 'families', 'orderBy', 'orderDirection', 'uploaderOrder', 'cursor', 'limit'],
            // the counts of the list `children` shows: system nodes only when asked for, always sent
            ['includeSystem' => $requestDto->includeSystem ?? false]
        );
        return $responseDto;
    }

    /**
     * `orderBy=uploader` sorts by the host's names, which the service does not know: the creators of the space in the
     * order of their names go along as `uploaderOrder` (whatever the browser sent there is replaced)
     *
     * @return array<string, string|null>
     */
    protected function buildUploaderOrderQuery(int $driveSpaceId, ?string $orderBy): array
    {
        if ($orderBy === null || strtolower(trim($orderBy)) !== DriveNodeListQuery::ORDER_BY_UPLOADER) {
            return [];
        }
        return ['uploaderOrder' => implode(',', $this->getDriveNodesService()->findUploaderOrder($driveSpaceId))];
    }

    /**
     * One file or folder with its path and versions.
     *
     * @throws Exception
     */
    #[Get('/nodes/{driveNodeId}')]
    #[Summary('DriveNode Details')]
    public function getDriveNode(DriveNodeGetRequestDto $requestDto): DriveNodeGetResponseDto
    {
        $this->prepareCloudDriveAction();
        return $this->forwardDriveNodeRequest('GET', '/nodes/' . $requestDto->driveNodeId, $requestDto);
    }

    /**
     * A new folder.
     *
     * @throws Exception
     */
    #[Post('/spaces/{driveSpaceId}/folders')]
    #[Summary('DriveFolder Creation')]
    public function createDriveFolder(DriveFolderCreateRequestDto $requestDto): DriveNodeGetResponseDto
    {
        $this->prepareCloudDriveAction();
        return $this->forwardDriveNodeRequest('POST', '/spaces/' . $requestDto->driveSpaceId . '/folders', $requestDto, true);
    }

    /**
     * Reserves an upload (quota, type rules): the bytes go to the backend, in one request up to
     * `transfer.singlePartMaxBytes` (`PUT …/uploads/{driveBlobId}/content`), above in parts of `partSizeBytes`
     * (`PUT …/uploads/{driveBlobId}/parts/{partNumber}`); then complete the upload.
     *
     * @throws Exception
     */
    #[Post('/spaces/{driveSpaceId}/uploads')]
    #[Summary('DriveUpload Reservation')]
    public function reserveDriveUpload(DriveUploadReserveRequestDto $requestDto): DriveUploadReservationResponseDto
    {
        $this->prepareCloudDriveAction();
        /** @var DriveUploadReservationResponseDto $responseDto */
        $responseDto = $this->forwardToDriveService('POST', '/spaces/' . $requestDto->driveSpaceId . '/uploads', $requestDto, DriveUploadReservationResponseDto::class, true);
        DriveUploadBytesService::stripHostOnlyFields($responseDto->reservation);
        return $responseDto;
    }

    /**
     * Checks the names of a batch of uploads into one folder before any byte is sent (1 to 100 names): for each name
     * whether a live file or folder of exactly that name is there, the name "keep both" gives the upload (`Notes
     * (2).md`, the service's free name) and whether the upload may become the existing file's next version
     * (`canAddVersion`, with `existingLatestVersionId` as the base of the completion's compare and swap). Reads only.
     *
     * @throws Exception
     */
    #[Post('/spaces/{driveSpaceId}/uploads/nameCheck')]
    #[Summary('DriveUpload Name Check')]
    public function checkDriveUploadNames(DriveUploadNameCheckRequestDto $requestDto): DriveUploadNameChecksResponseDto
    {
        $this->prepareCloudDriveAction();
        /** @var DriveUploadNameChecksService $driveUploadNameChecksService */
        $driveUploadNameChecksService = DDDService::instance()->getService(DriveUploadNameChecksService::class);
        $responseDto = new DriveUploadNameChecksResponseDto();
        $responseDto->items = $driveUploadNameChecksService->checkNames($requestDto->driveSpaceId, $requestDto->folderNodeId, $requestDto->names);
        return $responseDto;
    }

    /**
     * The state of a running upload, to resume it: the parts the store holds already (`uploadedPartNumbers`).
     *
     * @throws Exception
     */
    #[Post('/uploads/{driveBlobId}/parts')]
    #[Summary('DriveUpload Parts')]
    public function createDriveUploadParts(DriveUploadPartsRequestDto $requestDto): DriveUploadReservationResponseDto
    {
        $this->prepareCloudDriveAction();
        /** @var DriveUploadReservationResponseDto $responseDto */
        $responseDto = $this->forwardToDriveService('POST', '/uploads/' . $requestDto->driveBlobId . '/parts', $requestDto, DriveUploadReservationResponseDto::class);
        DriveUploadBytesService::stripHostOnlyFields($responseDto->reservation);
        return $responseDto;
    }

    /**
     * The whole content of a single-part upload, streamed from the request body through the backend into the drive
     * (never held in memory). Send `Content-Type: application/octet-stream` and `Content-Length`; a second PUT
     * replaces the first.
     *
     * @throws Exception
     */
    #[Put('/uploads/{driveBlobId}/content')]
    #[Summary('DriveUpload Content')]
    public function putDriveUploadContent(DriveUploadContentPutRequestDto $requestDto, Request $request): DriveUploadBytesResponseDto
    {
        $this->prepareCloudDriveAction();
        $driveUploadBytesService = $this->getDriveUploadBytesService();
        DriveUploadBytesService::requireContentLength($request);
        $driveUploadTarget = $driveUploadBytesService->findUploadTarget($requestDto->driveBlobId);
        return $this->buildDriveUploadBytesResponse($driveUploadBytesService->sendRequestBody($request, $driveUploadTarget->bytePath, $driveUploadTarget->uploadToken));
    }

    /**
     * One part of a multipart upload, streamed from the request body through the backend into the drive's part (one
     * part per request, never held in memory). Send `Content-Type: application/octet-stream`, `Content-Length` and
     * optionally `Content-MD5`; after a stall send the same part again, then complete the upload.
     *
     * @throws Exception
     */
    #[Put('/uploads/{driveBlobId}/parts/{partNumber}', requirements: ['partNumber' => '\d+'])]
    #[Summary('DriveUpload Part')]
    public function putDriveUploadPart(DriveUploadPartPutRequestDto $requestDto, Request $request): DriveUploadBytesResponseDto
    {
        $this->prepareCloudDriveAction();
        $driveUploadBytesService = $this->getDriveUploadBytesService();
        DriveUploadBytesService::requireContentLength($request);
        $driveUploadTarget = $driveUploadBytesService->findUploadTarget($requestDto->driveBlobId, $requestDto->partNumber);
        return $this->buildDriveUploadBytesResponse($driveUploadBytesService->sendRequestBody($request, $driveUploadTarget->bytePath, $driveUploadTarget->uploadToken));
    }

    /**
     * Completes an upload into a file of a folder (`folderNodeId`, or `folderPath` created when missing): a new file,
     * or a new version on top of `expectedLatestVersionId`. The call never waits for the malware scan (a client's
     * `scanWaitSeconds` is not passed on): the answer shows the file pending until its scan released it, the screen
     * reads its state again; a refusal reaches the owner afterwards through the feed. A newer version meanwhile is a
     * conflict.
     *
     * @throws Exception
     */
    #[Post('/uploads/{driveBlobId}/complete')]
    #[Summary('DriveUpload Completion')]
    public function completeDriveUpload(DriveUploadCompleteRequestDto $requestDto): DriveNodeGetResponseDto
    {
        $this->prepareCloudDriveAction();
        // a browser's upload is a person's: the origin a client names is replaced (AGENT, COPY, IMPORT and MIGRATED
        // come only from server-side writers)
        $fileWrite = $requestDto->fileWrite ?? [];
        $fileWrite['origin'] = $this->findOriginOfPersonUpload(isset($fileWrite['origin']) && is_string($fileWrite['origin']) ? $fileWrite['origin'] : null);
        $requestDto->fileWrite = $fileWrite;
        // the scan is asynchronous on every path into the drive: a browser's upload never waits for it inside the call
        $responseDto = $this->forwardDriveNodeRequest('POST', '/uploads/' . $requestDto->driveBlobId . '/complete', $requestDto, true, ['agentConversationId', 'scanWaitSeconds']);
        // the file is open beside an agent conversation: its next turn learns that a person wrote a version
        if ($requestDto->agentConversationId !== null && !$responseDto->isConflict && DriveAgentConversationNotesService::isAvailable()) {
            /** @var DriveAgentConversationNotesService $driveAgentConversationNotesService */
            $driveAgentConversationNotesService = DDDService::instance()->getService(DriveAgentConversationNotesService::class);
            $driveAgentConversationNotesService->noteVersionWrittenByPerson($requestDto->agentConversationId, $this->buildDriveFileWriteResultOfResponse($responseDto));
        }
        return $responseDto;
    }

    /**
     * The origin of a version a person uploads through this route: always UPLOAD. The origin the client named
     * (`fileWrite.origin`) is ignored, so a browser cannot label its own upload AGENT, COPY, IMPORT or MIGRATED; a host
     * whose browser route must keep another value overrides this method.
     */
    protected function findOriginOfPersonUpload(?string $requestedOrigin): string
    {
        return DriveNode::ORIGIN_UPLOAD;
    }

    /**
     * A short-lived URL of the backend (the host's signed token, no `Authorization` header needed: `<img>`, `<video>`,
     * a link) for a file's released content: DOWNLOAD (the original as an attachment, recorded as DOWNLOADED),
     * INLINE (a preview of JPEG, PNG, GIF, WebP — an SVG only as its sanitised copy — else an attachment; recorded as
     * VIEWED), THUMBNAIL (a list's picture, never recorded) or RENDITION (the stored PDF rendition of an Office file,
     * recorded as VIEWED; not found while there is none — {@see getDriveNodeRendition()} makes one). Every fetch of the
     * URL checks the rights again.
     *
     * @throws Exception
     */
    #[Get('/nodes/{driveNodeId}/content')]
    #[Summary('DriveNode Content')]
    public function getDriveNodeContent(DriveContentGetRequestDto $requestDto): DriveContentGrantResponseDto
    {
        $this->prepareCloudDriveAction();
        /** @var DriveContentGrantResponseDto $responseDto */
        $responseDto = $this->forwardToDriveService('GET', '/nodes/' . $requestDto->driveNodeId . '/content', $requestDto, DriveContentGrantResponseDto::class);
        $this->getDriveHostUrlsService()->applyToGrant($responseDto->grant);
        return $responseDto;
    }

    /**
     * The PDF rendition of an Office file (docx, xlsx, pptx, odt, ods, odp), under the checks of every content read:
     * READY with a short-lived inline URL of the PDF, PENDING while a worker converts it (the first call starts the
     * conversion; ask again every few seconds) or FAILED with a reason in plain words. For any other file it answers 400.
     *
     * @throws Exception
     */
    #[Get('/nodes/{driveNodeId}/rendition')]
    #[Summary('DriveNode Rendition')]
    public function getDriveNodeRendition(DriveRenditionGetRequestDto $requestDto): DriveRenditionResponseDto
    {
        $this->prepareCloudDriveAction();
        /** @var DriveRenditionResponseDto $responseDto */
        $responseDto = $this->forwardToDriveService('GET', '/nodes/' . $requestDto->driveNodeId . '/rendition', $requestDto, DriveRenditionResponseDto::class);
        $this->getDriveHostUrlsService()->applyToGrant($responseDto->grant);
        return $responseDto;
    }

    /**
     * File cards for references: `drive/<id>` of our drive (facts and short-lived open, download and thumbnail URLs,
     * from the drive service) and `external/<id>` of a connected drive (facts, place, the provider's open link; read
     * fresh at the provider under the viewer's reach — with `agentSpaceId` the release to that agent space). The ones
     * the viewer may not read are left out; the cards come in the order asked. The `DriveFiles` widget's renderer
     * reads its cards here.
     *
     * @throws Exception
     */
    #[Post('/cards')]
    #[Summary('DriveFile Cards')]
    public function findDriveFileCards(DriveFileCardsRequestDto $requestDto): DriveFileCardsResponseDto
    {
        $this->prepareCloudDriveAction();
        $references = [];
        foreach ($requestDto->references as $reference) {
            if (is_string($reference) && trim($reference) !== '') {
                $references[] = trim($reference);
            }
        }
        $externalReferences = array_values(preg_grep(DriveFileCards::EXTERNAL_REFERENCE_PATTERN, $references) ?: []);
        $serviceReferences = array_values(array_diff($references, $externalReferences));
        $driveFileCards = null;
        if ($serviceReferences !== []) {
            // the drive service answers the references of our drive; a connected drive's items are the host's own
            $requestDto->references = $serviceReferences;
            /** @var DriveFileCardsResponseDto $driveServiceResponseDto */
            $driveServiceResponseDto = $this->forwardToDriveService('POST', '/cards', $requestDto, DriveFileCardsResponseDto::class, false, ['agentSpaceId']);
            $this->getDriveHostUrlsService()->applyToFileCards($driveServiceResponseDto->cards);
            $driveFileCards = $driveServiceResponseDto->cards;
        }
        $responseDto = new DriveFileCardsResponseDto();
        $responseDto->cards = DriveFileCards::fromCardSetsInOrderOfReferences(
            $references,
            $driveFileCards,
            $this->findExternalDriveFileCards($externalReferences, $requestDto->agentSpaceId)
        );
        return $responseDto;
    }

    /**
     * The cards of connected-drive references (`external/<id>`) for the signed-in account
     * ({@see ExternalDriveAdminService::findFileCards()}); empty without ddd-agents' connections or a signed-in account.
     *
     * @param string[] $externalReferences
     */
    protected function findExternalDriveFileCards(array $externalReferences, ?int $agentSpaceId): DriveFileCards
    {
        $authAccount = AuthService::instance()->getAccount();
        if ($externalReferences === [] || !class_exists(CloudDriveModule::AGENT_CONNECTIONS_CLASS) || $authAccount === null || !isset($authAccount->id)) {
            return new DriveFileCards();
        }
        /** @var ExternalDriveAdminService $externalDriveAdminService */
        $externalDriveAdminService = DDDService::instance()->getService(ExternalDriveAdminService::class);
        return $externalDriveAdminService->findFileCards($externalReferences, (int)$authAccount->id, $agentSpaceId);
    }

    /**
     * Moves and/or renames a file or folder inside its space.
     *
     * @throws Exception
     */
    #[Post('/nodes/{driveNodeId}/move')]
    #[Summary('DriveNode Move')]
    public function moveDriveNode(DriveNodeMoveRequestDto $requestDto): DriveNodeGetResponseDto
    {
        $this->prepareCloudDriveAction();
        return $this->forwardDriveNodeRequest('POST', '/nodes/' . $requestDto->driveNodeId . '/move', $requestDto, true);
    }

    /**
     * Replaces tags and/or the description.
     *
     * @throws Exception
     */
    #[Post('/nodes/{driveNodeId}/metadata')]
    #[Summary('DriveNode Metadata Update')]
    public function updateDriveNodeMetadata(DriveNodeMetadataRequestDto $requestDto): DriveNodeGetResponseDto
    {
        $this->prepareCloudDriveAction();
        return $this->forwardDriveNodeRequest('POST', '/nodes/' . $requestDto->driveNodeId . '/metadata', $requestDto, true);
    }

    /**
     * Moves a file or folder to the trash (restorable during the space's trash retention).
     *
     * @throws Exception
     */
    #[Post('/nodes/{driveNodeId}/trash')]
    #[Summary('DriveNode Trash')]
    public function trashDriveNode(DriveNodeGetRequestDto $requestDto): DriveNodeGetResponseDto
    {
        $this->prepareCloudDriveAction();
        return $this->forwardDriveNodeRequest('POST', '/nodes/' . $requestDto->driveNodeId . '/trash', $requestDto, true);
    }

    /**
     * Restores a trashed file or folder.
     *
     * @throws Exception
     */
    #[Post('/nodes/{driveNodeId}/restore')]
    #[Summary('DriveNode Restore')]
    public function restoreDriveNode(DriveNodeGetRequestDto $requestDto): DriveNodeGetResponseDto
    {
        $this->prepareCloudDriveAction();
        return $this->forwardDriveNodeRequest('POST', '/nodes/' . $requestDto->driveNodeId . '/restore', $requestDto, true);
    }

    /**
     * Files and folders of a space whose name contains the query; with filters or an order, one page of them. With
     * `inContent=true` on a service with the content index the content is searched too (`isContentSearchAvailable`;
     * hits with `passage`, `page`, `matchedBy`, `rankClass`, highlights; weak hits below the quality cut counted in
     * `belowCutCount`), in the service's rank order (reranked only with `search.rerankScreenContentHits`).
     *
     * @throws Exception
     */
    #[Get('/spaces/{driveSpaceId}/search')]
    #[Summary('DriveNodes Search')]
    public function searchDriveNodes(DriveSearchGetRequestDto $requestDto): DriveNodesGetResponseDto
    {
        $this->prepareCloudDriveAction();
        $requestDto->requireWordsOrFilter();
        /** @var DriveNodesGetResponseDto $responseDto */
        // system nodes only when asked for (not given: hidden, as the client's searches); always sent, so the service's
        // own rule (shown to a manager) never applies
        $startedAt = hrtime(true);
        $stageMilliseconds = [];
        $extraQuery = ['includeSystem' => $requestDto->includeSystem ?? false] + $this->buildUploaderOrderQuery($requestDto->driveSpaceId, $requestDto->orderBy);
        $driveSearchQueryTranslation = $this->applyQueryTranslationToSearchRequestDto($requestDto);
        $stageMilliseconds['translate'] = static::findSearchStageMilliseconds($startedAt);
        $responseDto = $this->forwardToDriveService('GET', '/spaces/' . $requestDto->driveSpaceId . '/search', $requestDto, DriveNodesGetResponseDto::class, false, static::HOST_ONLY_SEARCH_PARAMETER_NAMES, $extraQuery);
        $stageMilliseconds['service'] = static::findSearchStageMilliseconds($startedAt) - array_sum($stageMilliseconds);
        $this->applyQueryTranslationToSearchResponseDto($requestDto, $responseDto, $driveSearchQueryTranslation);
        if ($responseDto->items !== null) {
            // content hits (inContent on a service with the content index) in the service's rank order (the screen's
            // rerank only when switched on), the nodes alike
            $driveSearchService = $this->getDriveSearchService();
            $responseDto->items = $driveSearchService->rankScreenContentHits($requestDto->query, $requestDto->inContent, $responseDto->isContentSearchAvailable, $responseDto->items);
            if (isset($responseDto->driveNodes)) {
                $driveSearchService->orderNodesLikeItems($responseDto->driveNodes, $responseDto->items);
            }
        }
        $stageMilliseconds['rank'] = static::findSearchStageMilliseconds($startedAt) - array_sum($stageMilliseconds);
        $this->applyHostStepsToListItems($responseDto->items);
        $stageMilliseconds['hostSteps'] = static::findSearchStageMilliseconds($startedAt) - array_sum($stageMilliseconds);
        $this->logSlowSearch('/spaces/' . $requestDto->driveSpaceId . '/search', $stageMilliseconds);
        $responseDto->searchTimings = static::buildSearchTimings($stageMilliseconds, $responseDto->searchTimings);
        return $responseDto;
    }

    /**
     * A search over every space of ours the caller reads (or only those of `spaceIds` it reads; an id it does not
     * read yields no hit), one query, files first, each hit with its `driveSpaceId`. External drives are never part
     * of it: each is searched through its own route. `inContent=true` searches the content on a service with the
     * content index (`isContentSearchAvailable`; hits with `passage`, `page`, `matchedBy`, `rankClass`, highlights, in the
     * service's rank order; reranked only with `search.rerankScreenContentHits`); a service without it answers
     * `inContent` in `unsupportedFilters`.
     *
     * @throws Exception
     */
    #[Get('/search')]
    #[Summary('DriveNodes Search Across Spaces')]
    public function searchDriveNodesAcrossSpaces(DriveCrossSpaceSearchGetRequestDto $requestDto): DriveCrossSpaceSearchGetResponseDto
    {
        $this->prepareCloudDriveAction();
        /** @var DriveCrossSpaceSearchGetResponseDto $responseDto */
        // system nodes only when asked for (not given: hidden); always sent, so the service's own rule (shown to a
        // manager when the parameter is absent) never applies
        $startedAt = hrtime(true);
        $stageMilliseconds = [];
        $extraQuery = ['includeSystem' => $requestDto->includeSystem ?? false];
        $driveSearchQueryTranslation = $this->applyQueryTranslationToSearchRequestDto($requestDto);
        $stageMilliseconds['translate'] = static::findSearchStageMilliseconds($startedAt);
        $responseDto = $this->forwardToDriveService('GET', '/search', $requestDto, DriveCrossSpaceSearchGetResponseDto::class, false, static::HOST_ONLY_SEARCH_PARAMETER_NAMES, $extraQuery);
        $stageMilliseconds['service'] = static::findSearchStageMilliseconds($startedAt) - array_sum($stageMilliseconds);
        $this->applyQueryTranslationToSearchResponseDto($requestDto, $responseDto, $driveSearchQueryTranslation);
        // content hits (inContent on a service with the content index) in the service's rank order (the screen's rerank
        // only when switched on)
        $responseDto->items = $this->getDriveSearchService()->rankScreenContentHits($requestDto->query, $requestDto->inContent, $responseDto->isContentSearchAvailable, $responseDto->items);
        $stageMilliseconds['rank'] = static::findSearchStageMilliseconds($startedAt) - array_sum($stageMilliseconds);
        $this->applyHostStepsToListItems($responseDto->items);
        $stageMilliseconds['hostSteps'] = static::findSearchStageMilliseconds($startedAt) - array_sum($stageMilliseconds);
        $this->logSlowSearch('/search', $stageMilliseconds);
        $responseDto->searchTimings = static::buildSearchTimings($stageMilliseconds, $responseDto->searchTimings);
        return $responseDto;
    }

    /**
     * One page of a space's trash: what was trashed on its own (a folder holds what it took along), most recently
     * trashed first, with who trashed it and when the maintenance deletes it for good.
     *
     * @throws Exception
     */
    #[Get('/spaces/{driveSpaceId}/trash')]
    #[Summary('DriveNodes Trash List')]
    public function listDriveTrash(DriveTrashGetRequestDto $requestDto): DriveNodesGetResponseDto
    {
        $this->prepareCloudDriveAction();
        /** @var DriveNodesGetResponseDto $responseDto */
        $responseDto = $this->forwardToDriveService('GET', '/spaces/' . $requestDto->driveSpaceId . '/trash', $requestDto, DriveNodesGetResponseDto::class);
        $this->applyHostStepsToListItems($responseDto->items);
        return $responseDto;
    }

    /**
     * Every live folder of a space, flat (the root included): a folder tree in one call.
     *
     * @throws Exception
     */
    #[Get('/spaces/{driveSpaceId}/folders')]
    #[Summary('DriveFolders List')]
    public function listDriveFolders(DriveFoldersGetRequestDto $requestDto): DriveFoldersGetResponseDto
    {
        $this->prepareCloudDriveAction();
        // system folders only when asked for (not given: hidden); always sent, like the searches and the children
        /** @var DriveFoldersGetResponseDto $responseDto */
        $responseDto = $this->forwardToDriveService('GET', '/spaces/' . $requestDto->driveSpaceId . '/folders', $requestDto, DriveFoldersGetResponseDto::class, false, [], ['includeSystem' => $requestDto->includeSystem ?? false]);
        $this->applyHostStepsToListItems($responseDto->items);
        return $responseDto;
    }

    /**
     * Where a pasted location points (a path bar, a deep link, a path the agent wrote): a path in this space,
     * `drive/<id>`, `drivespaces/<mount>/…` or `/workspace/drive/…`. A mount path or a reference may answer another
     * space the caller can read. Not found: 404 with `missingSegment`, `path` and the deepest existing folder
     * (`deepestFolder`).
     *
     * @throws Exception
     */
    #[Get('/spaces/{driveSpaceId}/resolve')]
    #[Summary('DriveLocation Resolve')]
    public function resolveDriveLocation(DriveLocationResolveRequestDto $requestDto): DriveLocationResolveResponseDto
    {
        $this->prepareCloudDriveAction();
        $driveSpaceId = $requestDto->driveSpaceId;
        $location = $requestDto->path;
        // contract decision 5: a mount names a space of the host's mount resolver; the service walks the path inside it
        $driveLocationReference = DriveLocationReference::fromLocation($requestDto->path);
        if (!$driveLocationReference->isNodeReference() && $driveLocationReference->mountName !== null) {
            /** @var DriveSpacesService $driveSpacesService */
            $driveSpacesService = DDDService::instance()->getService(DriveSpacesService::class);
            $mountedDriveSpace = $driveSpacesService->findReadableSpaceByMountName($driveLocationReference->mountName);
            if ($mountedDriveSpace !== null) {
                $driveSpaceId = (int)$mountedDriveSpace->id;
                $location = $driveLocationReference->path;
            } elseif ($driveLocationReference->pathWhenMountIsUnknown !== null) {
                $location = $driveLocationReference->pathWhenMountIsUnknown;
            } else {
                throw DriveLocationNotFoundException::forMissingSegment(null, $driveLocationReference->path, $driveLocationReference->mountName, null);
            }
        }
        /** @var DriveLocationResolveResponseDto $responseDto */
        $responseDto = $this->forwardToDriveService('GET', '/spaces/' . $driveSpaceId . '/resolve', null, DriveLocationResolveResponseDto::class, false, [], ['path' => $location]);
        $this->applyHostStepsToListItems($responseDto->ancestors);
        if ($responseDto->item !== null) {
            $this->getDriveActorNamesService()->fillNames([$responseDto->item]);
            $this->getDriveHostUrlsService()->applyToListItem($responseDto->item);
            $responseDto->adminLink ??= $this->getDriveHostUrlsService()->buildAdminLinkOfListItem($responseDto->item, $responseDto->path);
        }
        return $responseDto;
    }

    /**
     * The version history of a file, newest first: scan status, author, comment, which one the file shows, which can
     * be restored.
     *
     * @throws Exception
     */
    #[Get('/nodes/{driveNodeId}/versions')]
    #[Summary('DriveFileVersions List')]
    public function listDriveFileVersions(DriveNodeGetRequestDto $requestDto): DriveFileVersionsGetResponseDto
    {
        $this->prepareCloudDriveAction();
        /** @var DriveFileVersionsGetResponseDto $responseDto */
        $responseDto = $this->forwardToDriveService('GET', '/nodes/' . $requestDto->driveNodeId . '/versions', $requestDto, DriveFileVersionsGetResponseDto::class);
        // names as the audience sees them; SHARED: staff under the host's name, the principal keys removed
        $this->getDriveActorNamesService()->fillNames([$responseDto->items]);
        return $responseDto;
    }

    /**
     * Makes an older version the newest again (its released content; no bytes are copied). A version the scan
     * blocked or that waits for its scan cannot be restored.
     *
     * @throws Exception
     */
    #[Post('/nodes/{driveNodeId}/versions/{driveFileVersionId}/restore')]
    #[Summary('DriveFileVersion Restore')]
    public function restoreDriveFileVersion(DriveVersionRestoreRequestDto $requestDto): DriveNodeGetResponseDto
    {
        $this->prepareCloudDriveAction();
        return $this->forwardDriveNodeRequest('POST', '/nodes/' . $requestDto->driveNodeId . '/versions/' . $requestDto->driveFileVersionId . '/restore', $requestDto, true);
    }

    /**
     * The newest history entries of a file or folder, newest first: changes (created, versioned, released, blocked,
     * moved, renamed, trashed, restored …), accesses (viewed, downloaded, read by the agent) and the application's own
     * events; `eventTypes` (comma-separated) or `eventGroup` (`changes`, `accesses`) narrow it.
     *
     * @throws Exception
     */
    #[Get('/nodes/{driveNodeId}/events')]
    #[Summary('DriveNode History')]
    public function listDriveNodeEvents(DriveNodeEventsGetRequestDto $requestDto): DriveChangeEventsGetResponseDto
    {
        $this->prepareCloudDriveAction();
        /** @var DriveChangeEventsGetResponseDto $responseDto */
        $responseDto = $this->forwardToDriveService('GET', '/nodes/' . $requestDto->driveNodeId . '/events', $requestDto, DriveChangeEventsGetResponseDto::class);
        $this->getDriveActorNamesService()->fillNames([$responseDto->items]);
        return $responseDto;
    }

    /**
     * Moves files and folders of a space into one of its folders (at most 200, one transaction); what cannot move
     * is skipped with its reason.
     *
     * @throws Exception
     */
    #[Post('/spaces/{driveSpaceId}/nodes/move')]
    #[Summary('DriveNodes Bulk Move')]
    public function moveDriveNodes(DriveNodesBulkRequestDto $requestDto): DriveNodesBulkResponseDto
    {
        $this->prepareCloudDriveAction();
        /** @var DriveNodesBulkResponseDto $responseDto */
        $responseDto = $this->forwardToDriveService('POST', '/spaces/' . $requestDto->driveSpaceId . '/nodes/move', $requestDto, DriveNodesBulkResponseDto::class, true);
        return $responseDto;
    }

    /**
     * Copies files and folders of a space into a folder of the same or another space (at most 500; folders with their
     * subtree, at most 5000 nodes; read right on the source, write right on the target). Only released files are
     * copied; every node asked for answers its copy or its reason. A taken name gets the copy name of the host's
     * language ({@see DriveSpacesService::buildCopyNameTemplates()}; whatever the browser sent there is replaced).
     *
     * @throws Exception
     */
    #[Post('/spaces/{driveSpaceId}/nodes/copy')]
    #[Summary('DriveNodes Bulk Copy')]
    public function copyDriveNodes(DriveNodesCopyRequestDto $requestDto, DriveSpacesService $driveSpacesService): DriveNodesCopyResponseDto
    {
        $this->prepareCloudDriveAction();
        $driveCopyNameTemplates = $driveSpacesService->buildCopyNameTemplates();
        $requestDto->copyNameTemplate = $driveCopyNameTemplates->copyNameTemplate;
        $requestDto->copyNameTemplateNumbered = $driveCopyNameTemplates->copyNameTemplateNumbered;
        /** @var DriveNodesCopyResponseDto $responseDto */
        $responseDto = $this->forwardToDriveService('POST', '/spaces/' . $requestDto->driveSpaceId . '/nodes/copy', $requestDto, DriveNodesCopyResponseDto::class, true);
        return $responseDto;
    }

    /**
     * Moves files and folders of a space to its trash (at most 200, one transaction; folders with their subtree).
     *
     * @throws Exception
     */
    #[Post('/spaces/{driveSpaceId}/nodes/trash')]
    #[Summary('DriveNodes Bulk Trash')]
    public function trashDriveNodes(DriveNodesBulkRequestDto $requestDto): DriveNodesBulkResponseDto
    {
        $this->prepareCloudDriveAction();
        /** @var DriveNodesBulkResponseDto $responseDto */
        $responseDto = $this->forwardToDriveService('POST', '/spaces/' . $requestDto->driveSpaceId . '/nodes/trash', $requestDto, DriveNodesBulkResponseDto::class, true);
        return $responseDto;
    }

    /**
     * Restores trashed files and folders of a space (at most 200, one transaction).
     *
     * @throws Exception
     */
    #[Post('/spaces/{driveSpaceId}/nodes/restore')]
    #[Summary('DriveNodes Bulk Restore')]
    public function restoreDriveNodes(DriveNodesBulkRequestDto $requestDto): DriveNodesBulkResponseDto
    {
        $this->prepareCloudDriveAction();
        /** @var DriveNodesBulkResponseDto $responseDto */
        $responseDto = $this->forwardToDriveService('POST', '/spaces/' . $requestDto->driveSpaceId . '/nodes/restore', $requestDto, DriveNodesBulkResponseDto::class, true);
        return $responseDto;
    }

    /**
     * Deletes trashed files and folders of a space for good, now (at most 200; needs the manage right, or the write
     * right with the grant `canEmptyTrash`): their
     * versions, their content in the store, and the quota they held. The application's links to them go with the
     * `PURGED` events of the change feed.
     *
     * @throws Exception
     */
    #[Post('/spaces/{driveSpaceId}/nodes/purge')]
    #[Summary('DriveNodes Purge')]
    public function purgeDriveNodes(DriveNodesBulkRequestDto $requestDto): DriveNodesBulkResponseDto
    {
        $this->prepareCloudDriveAction();
        /** @var DriveNodesBulkResponseDto $responseDto */
        $responseDto = $this->forwardToDriveService('POST', '/spaces/' . $requestDto->driveSpaceId . '/nodes/purge', $requestDto, DriveNodesBulkResponseDto::class, true);
        return $responseDto;
    }

    /**
     * Empties a space's trash for good (needs the manage right, or the write right with the grant `canEmptyTrash`); at
     * most 200 trashed nodes per call — `hasMore`
     * asks for another call.
     *
     * @throws Exception
     */
    #[Post('/spaces/{driveSpaceId}/trash/empty')]
    #[Summary('DriveTrash Empty')]
    public function emptyDriveTrash(DriveSpaceGetRequestDto $requestDto): DriveNodesBulkResponseDto
    {
        $this->prepareCloudDriveAction();
        /** @var DriveNodesBulkResponseDto $responseDto */
        $responseDto = $this->forwardToDriveService('POST', '/spaces/' . $requestDto->driveSpaceId . '/trash/empty', $requestDto, DriveNodesBulkResponseDto::class, true);
        return $responseDto;
    }

    /**
     * The trash over every space the caller can read (connected drives excepted), or over the named ones: files and
     * folders trashed on their own and, with a drive service that trashes single versions (`includesVersions`), older
     * versions of live files; each with its original place (space and folder path, `isOriginFolderGone` when a
     * restore goes to the space's root), who trashed it, when it is deleted for good and the caller's rights; per
     * space its count and whether the caller may empty it. One call per space to the service.
     *
     * @throws Exception
     */
    #[Get('/trash')]
    #[Summary('DriveTrash Overview')]
    public function listDriveTrashOverview(DriveTrashOverviewGetRequestDto $requestDto, DriveSpacesService $driveSpacesService, DriveTrashOverviewService $driveTrashOverviewService, DriveServiceSettingsService $driveServiceSettingsService): DriveTrashOverviewGetResponseDto
    {
        $this->prepareCloudDriveAction();
        /** @var DriveSpacesGetResponseDto $spacesResponseDto */
        $spacesResponseDto = $this->forwardToDriveService('GET', '/spaces/list', null, DriveSpacesGetResponseDto::class);
        $this->removeHiddenDriveSpaces($spacesResponseDto, $driveSpacesService);
        $this->applyDriveSpaceLabels($spacesResponseDto->items, $spacesResponseDto->driveSpaces->getElements(), $driveSpacesService);
        $requestedSpaceIds = array_fill_keys($requestDto->getSpaceIds(), true);
        $driveServiceSettings = $driveServiceSettingsService->getSettings();
        $responseDto = new DriveTrashOverviewGetResponseDto();
        $responseDto->includesVersions = $driveServiceSettings->versionTrashEnabled;
        $responseDto->areas = new DriveTrashAreas();
        $listedSpaceItems = [];
        foreach (($spacesResponseDto->items ?? new DriveSpaceListItems())->getElements() as $driveSpaceListItem) {
            if (!DriveTrashOverviewService::isSpaceInOverview($driveSpaceListItem) || ($requestedSpaceIds !== [] && !isset($requestedSpaceIds[$driveSpaceListItem->id]))) {
                continue;
            }
            $listedSpaceItems[] = $driveSpaceListItem;
            $driveTrashArea = $driveTrashOverviewService->buildArea($driveSpaceListItem);
            $responseDto->areas->add($driveTrashArea);
        }
        $entries = new DriveTrashEntries();
        if ($driveServiceSettings->trashAcrossSpacesEnabled) {
            // one call (C20) over exactly the spaces this host lists (hidden ones never reach the answer)
            if ($listedSpaceItems !== []) {
                $serviceQuery = ['spaceIds' => implode(',', array_map(static fn(DriveSpaceListItem $driveSpaceListItem): int => $driveSpaceListItem->id, $listedSpaceItems)), 'limit' => DriveTrashOverviewService::normalizePageLimit($requestDto->limit)];
                if ($requestDto->driveSpaceId !== null) {
                    $serviceQuery['driveSpaceId'] = $requestDto->driveSpaceId;
                }
                if ($requestDto->cursor !== null && $requestDto->cursor !== '') {
                    $serviceQuery['cursor'] = $requestDto->cursor;
                }
                /** @var DriveTrashOverviewGetResponseDto $serviceResponseDto */
                $serviceResponseDto = $this->forwardToDriveService('GET', '/trash', null, DriveTrashOverviewGetResponseDto::class, false, [], $serviceQuery);
                $driveTrashOverviewService->mergeServiceAreas($responseDto->areas, $serviceResponseDto->areas);
                $entries = $driveTrashOverviewService->labelServiceEntries($serviceResponseDto->entries, $responseDto->areas);
                $responseDto->nextCursor = $serviceResponseDto->nextCursor;
                $responseDto->isCut = $serviceResponseDto->isCut;
            }
        } else {
            // a drive service without C20: space by space (C5, the folders for the origin, D8), one page per space
            $limitPerSpace = DriveTrashOverviewService::normalizeLimitPerSpace($requestDto->limitPerSpace);
            foreach ($listedSpaceItems as $driveSpaceListItem) {
                $driveTrashArea = $responseDto->areas->getByUniqueKey(DriveTrashArea::uniqueKeyStatic((string)$driveSpaceListItem->id));
                // the area filter: the other spaces are counted, their entries are not listed
                $entriesOfSpace = $requestDto->driveSpaceId === null || $requestDto->driveSpaceId === $driveSpaceListItem->id ? $entries : new DriveTrashEntries();
                /** @var DriveNodesGetResponseDto $trashResponseDto */
                $trashResponseDto = $this->forwardToDriveService('GET', '/spaces/' . $driveSpaceListItem->id . '/trash', null, DriveNodesGetResponseDto::class, false, [], ['limit' => $limitPerSpace]);
                $trashedItems = $trashResponseDto->items ?? new DriveNodeListItems();
                $driveTrashArea->isCut = $trashResponseDto->nextCursor !== null;
                if ($trashedItems->count() > 0) {
                    /** @var DriveFoldersGetResponseDto $foldersResponseDto */
                    $foldersResponseDto = $this->forwardToDriveService('GET', '/spaces/' . $driveSpaceListItem->id . '/folders', null, DriveFoldersGetResponseDto::class);
                    $driveTrashOverviewService->addNodeEntries($entriesOfSpace, $driveTrashArea, $trashedItems, $driveTrashOverviewService->buildFolderPaths($foldersResponseDto->items));
                }
                if ($responseDto->includesVersions) {
                    /** @var DriveTrashedVersionsGetResponseDto $versionsResponseDto */
                    $versionsResponseDto = $this->forwardToDriveService('GET', '/spaces/' . $driveSpaceListItem->id . '/trash/versions', null, DriveTrashedVersionsGetResponseDto::class, false, [], ['limit' => $limitPerSpace]);
                    $driveTrashOverviewService->addVersionEntries($entriesOfSpace, $driveTrashArea, $versionsResponseDto->items);
                    $driveTrashArea->isCut = $driveTrashArea->isCut || $versionsResponseDto->nextCursor !== null;
                }
            }
            $entries = $driveTrashOverviewService->sortEntries($entries);
        }
        // names as the audience sees them; SHARED: staff under the host's name, the principal keys removed
        $this->getDriveActorNamesService()->fillNames([$entries]);
        $responseDto->entries = $entries;
        return $responseDto;
    }

    /**
     * Puts an older version of a file in the trash on its own (the right that trashes the file; never the version the
     * file shows nor its newest); answers the file's history without it. Restorable during the space's trash
     * retention, then deleted for good.
     *
     * @throws Exception
     */
    #[Post('/nodes/{driveNodeId}/versions/{driveFileVersionId}/trash')]
    #[Summary('DriveFileVersion Trash')]
    public function trashDriveFileVersion(DriveVersionRestoreRequestDto $requestDto): DriveFileVersionsGetResponseDto
    {
        $this->prepareCloudDriveAction();
        /** @var DriveFileVersionsGetResponseDto $responseDto */
        $responseDto = $this->forwardToDriveService('POST', '/nodes/' . $requestDto->driveNodeId . '/versions/' . $requestDto->driveFileVersionId . '/trash', $requestDto, DriveFileVersionsGetResponseDto::class, true);
        $this->getDriveActorNamesService()->fillNames([$responseDto->items]);
        return $responseDto;
    }

    /**
     * Puts a trashed version back into its file's history (not as the current version); answers the history.
     *
     * @throws Exception
     */
    #[Post('/nodes/{driveNodeId}/versions/{driveFileVersionId}/trash/restore')]
    #[Summary('DriveFileVersion Restore From Trash')]
    public function restoreTrashedDriveFileVersion(DriveVersionRestoreRequestDto $requestDto): DriveFileVersionsGetResponseDto
    {
        $this->prepareCloudDriveAction();
        /** @var DriveFileVersionsGetResponseDto $responseDto */
        $responseDto = $this->forwardToDriveService('POST', '/nodes/' . $requestDto->driveNodeId . '/versions/' . $requestDto->driveFileVersionId . '/trash/restore', $requestDto, DriveFileVersionsGetResponseDto::class, true);
        $this->getDriveActorNamesService()->fillNames([$responseDto->items]);
        return $responseDto;
    }

    /**
     * Deletes trashed versions of a space for good, now (at most 200; the manage right or the grant `canEmptyTrash`, like files); their bytes leave
     * the quota at once.
     *
     * @throws Exception
     */
    #[Post('/spaces/{driveSpaceId}/versions/purge')]
    #[Summary('DriveFileVersions Purge')]
    public function purgeTrashedDriveFileVersions(DriveVersionsBulkRequestDto $requestDto): DriveNodesBulkResponseDto
    {
        $this->prepareCloudDriveAction();
        /** @var DriveNodesBulkResponseDto $responseDto */
        $responseDto = $this->forwardToDriveService('POST', '/spaces/' . $requestDto->driveSpaceId . '/versions/purge', $requestDto, DriveNodesBulkResponseDto::class, true);
        return $responseDto;
    }

    /**
     * What moving files and folders of a space into another space would do; nothing is written: counts, whether the
     * target's quota takes it, taken names, files the target refuses (type policy, not released), links of the
     * application that are lost.
     *
     * @throws Exception
     */
    #[Post('/spaces/{driveSpaceId}/nodes/transfer/preview')]
    #[Summary('DriveNodes Transfer Preview')]
    public function previewDriveNodesTransfer(
        DriveNodesTransferRequestDto $requestDto,
        DriveSpacesService $driveSpacesService,
        DriveSpaceTransfersService $driveSpaceTransfersService
    ): DriveSpaceTransferPreviewResponseDto {
        $this->prepareCloudDriveAction();
        $responseDto = new DriveSpaceTransferPreviewResponseDto();
        $targetDriveSpace = $driveSpacesService->requireSpaceWithRight($requestDto->targetDriveSpaceId, DriveScopeGrant::RIGHT_WRITE);
        // H1, then the lost links of the application's transfer listeners
        $responseDto->preview = $driveSpaceTransfersService->previewTransfer(
            $this->findDriveTransferNodes($requestDto, $driveSpacesService),
            $targetDriveSpace,
            $this->findDriveTransferTargetFolder($requestDto, $targetDriveSpace)
        );
        return $responseDto;
    }

    /**
     * Moves files and folders of a space (at most 200, folders with their live content) into another space: each
     * file's current content written and scanned in the target, the application's links moved along, then the moved
     * source nodes purged. Needs the write right on both spaces. As a job with `asyncTransfer` (`state` QUEUED).
     *
     * @throws Exception
     */
    #[Post('/spaces/{driveSpaceId}/nodes/transfer')]
    #[Summary('DriveNodes Transfer')]
    public function transferDriveNodes(
        DriveNodesTransferRequestDto $requestDto,
        DriveSpacesService $driveSpacesService,
        DriveSpaceTransfersService $driveSpaceTransfersService
    ): DriveSpaceTransferResponseDto {
        $this->prepareCloudDriveAction();
        $responseDto = new DriveSpaceTransferResponseDto();
        $targetDriveSpace = $driveSpacesService->requireSpaceWithRight($requestDto->targetDriveSpaceId, DriveScopeGrant::RIGHT_WRITE);
        // H2 (target written, source locked), the application re-links its rows, H4 (source purged)
        $responseDto->result = $driveSpaceTransfersService->transferNodes(
            $this->findDriveTransferNodes($requestDto, $driveSpacesService),
            $targetDriveSpace,
            $this->findDriveTransferTargetFolder($requestDto, $targetDriveSpace)
        );
        return $responseDto;
    }

    /**
     * The nodes of a transfer request, all of its source space (one list call with the ids)
     *
     * @throws Exception
     */
    protected function findDriveTransferNodes(DriveNodesTransferRequestDto $requestDto, DriveSpacesService $driveSpacesService): DriveNodes
    {
        $sourceDriveSpace = $driveSpacesService->requireSpaceWithRight($requestDto->driveSpaceId, DriveScopeGrant::RIGHT_WRITE);
        $driveNodeIds = array_values(array_unique(array_map('intval', $requestDto->driveNodeIds)));
        if ($driveNodeIds === []) {
            throw new BadRequestException('Name the files and folders to move (driveNodeIds).');
        }
        if (count($driveNodeIds) > DriveNodeListQuery::MAX_NODE_IDS) {
            throw new BadRequestException(sprintf('At most %d driveNodeIds.', DriveNodeListQuery::MAX_NODE_IDS));
        }
        $driveNodeListQuery = new DriveNodeListQuery();
        $driveNodeListQuery->driveNodeIds = $driveNodeIds;
        $driveNodeListQuery->isRecursive = true;
        $driveNodeListQuery->includeSystem = true;
        $driveNodeListQuery->limit = count($driveNodeIds);
        $foundDriveNodes = $this->getDriveNodesService()->findNodesByListQuery($sourceDriveSpace, $driveNodeListQuery);
        $foundDriveNodesById = [];
        foreach ($foundDriveNodes->getElements() as $foundDriveNode) {
            $foundDriveNodesById[(int)$foundDriveNode->id] = $foundDriveNode;
        }
        $driveNodes = new DriveNodes();
        foreach ($driveNodeIds as $driveNodeId) {
            if (!isset($foundDriveNodesById[$driveNodeId])) {
                throw new NotFoundException(sprintf('Drive node %d not found in space %d.', $driveNodeId, (int)$sourceDriveSpace->id));
            }
            $driveNodes->add($foundDriveNodesById[$driveNodeId]);
        }
        return $driveNodes;
    }

    /**
     * The target folder of a transfer request; null = the target's root.
     *
     * @throws Exception
     */
    protected function findDriveTransferTargetFolder(DriveNodesTransferRequestDto $requestDto, DriveSpace $targetDriveSpace): ?DriveNode
    {
        if ($requestDto->targetFolderNodeId === null) {
            return null;
        }
        $targetFolderNode = $this->getDriveNodesService()->findNodeOfSpace($targetDriveSpace, $requestDto->targetFolderNodeId);
        if ($targetFolderNode === null) {
            throw new NotFoundException('Target folder not found in the target space.');
        }
        return $targetFolderNode;
    }

    /**
     * One call of the service route of the same shape under the current call context: the request DTO's query and
     * body parameters (path parameters are in `$path`), an operation key on a mutating route, the answer hydrated into
     * the host route's response DTO.
     *
     * @template T of RestResponseDto
     * @param class-string<T> $responseDtoClass
     * @param string[] $excludedParameterNames parameters only the host reads
     * @param array<string, mixed> $extraQuery
     * @return T
     * @throws Exception the service's refusal as the client's exception of its status
     */
    protected function forwardToDriveService(
        string $method,
        string $path,
        ?RequestDto $requestDto,
        string $responseDtoClass,
        bool $isMutating = false,
        array $excludedParameterNames = [],
        array $extraQuery = []
    ): RestResponseDto {
        $driveServiceRequestParts = $requestDto !== null ? static::buildDriveServiceRequestParts($requestDto, $excludedParameterNames) : new DriveServiceRequestParts();
        $query = $extraQuery + $driveServiceRequestParts->query;
        $body = $driveServiceRequestParts->body;
        $isBodyMethod = in_array(strtoupper($method), ['POST', 'PUT', 'PATCH', 'DELETE'], true);
        $driveServiceResponse = $this->getDriveServiceClient()->requestJson(
            $method,
            $path,
            $query,
            $isBodyMethod ? ($body !== [] ? $body : new stdClass()) : null,
            $isMutating ? DriveServiceClient::OPERATION_KEY_AUTO : null
        );
        return static::hydrateDriveResponseDto($driveServiceResponse, $responseDtoClass);
    }

    /**
     * A node answer (C7, C8, C10–C13, D2, F5) with the host's names and thumbnail
     *
     * @param string[] $excludedParameterNames
     * @throws Exception
     */
    protected function forwardDriveNodeRequest(string $method, string $path, ?RequestDto $requestDto, bool $isMutating = false, array $excludedParameterNames = []): DriveNodeGetResponseDto
    {
        /** @var DriveNodeGetResponseDto $responseDto */
        $responseDto = $this->forwardToDriveService($method, $path, $requestDto, DriveNodeGetResponseDto::class, $isMutating, $excludedParameterNames);
        $this->getDriveActorNamesService()->fillNames([$responseDto->item, $responseDto->copyOrigin]);
        $this->getDriveHostUrlsService()->applyToListItem($responseDto->item);
        return $responseDto;
    }

    /** Milliseconds since a `hrtime(true)` start */
    protected static function findSearchStageMilliseconds(int|float $startedAtNanoseconds): int
    {
        return (int)round((hrtime(true) - $startedAtNanoseconds) / 1_000_000);
    }

    /**
     * A search of the screen that took {@see DriveSearchService::SLOW_SCREEN_SEARCH_MILLISECONDS} or longer, with its
     * stages in the log (`[CloudDrive] screen search /search took … ms: translate=… service=… rank=… hostSteps=…`;
     * the drive service answers its own stages as `Server-Timing` and in its log)
     *
     * @param array<string, int> $stageMilliseconds stage => milliseconds (method-local map)
     */
    protected function logSlowSearch(string $route, array $stageMilliseconds): void
    {
        $totalMilliseconds = array_sum($stageMilliseconds);
        if ($totalMilliseconds < DriveSearchService::SLOW_SCREEN_SEARCH_MILLISECONDS) {
            return;
        }
        $stages = [];
        foreach ($stageMilliseconds as $stage => $milliseconds) {
            $stages[] = $stage . '=' . $milliseconds;
        }
        DDDService::instance()->getLogger()->warning('[CloudDrive] screen search ' . $route . ' took ' . $totalMilliseconds . ' ms: ' . implode(' ', $stages));
    }

    /**
     * The stages of a screen search in `Server-Timing` form: the host's (`translate`, `service`, `rank`, `hostSteps`,
     * `total`), then the drive service's own (its `searchTimings`) prefixed `service-`
     *
     * @param array<string, int> $stageMilliseconds stage => milliseconds (method-local map)
     */
    public static function buildSearchTimings(array $stageMilliseconds, ?string $serviceTimings): string
    {
        $timings = [];
        foreach ($stageMilliseconds + ['total' => array_sum($stageMilliseconds)] as $stage => $milliseconds) {
            $timings[] = $stage . ';dur=' . $milliseconds;
        }
        foreach (array_filter(array_map('trim', explode(',', (string)$serviceTimings))) as $serviceTiming) {
            $timings[] = DriveNodeListPage::SERVICE_SEARCH_TIMING_PREFIX . $serviceTiming;
        }
        return implode(', ', $timings);
    }

    /** Names (one batch) and thumbnail URLs of a list answer */
    protected function applyHostStepsToListItems(?iterable $driveNodeListItems): void
    {
        if ($driveNodeListItems === null) {
            return;
        }
        $this->getDriveActorNamesService()->fillNames([$driveNodeListItems]);
        $this->getDriveHostUrlsService()->applyToListItems($driveNodeListItems);
    }

    /**
     * The host's labels of spaces (display name, group label, group code: the hooks of {@see DriveSpacesService}) and
     * the host's order of a list: by the rank of the group code, the group code, the display name, the id
     *
     * @param DriveSpace[] $driveSpaces the spaces of the items
     */
    protected function applyDriveSpaceLabels(?DriveSpaceListItems $driveSpaceListItems, array $driveSpaces, DriveSpacesService $driveSpacesService): void
    {
        if ($driveSpaceListItems === null) {
            return;
        }
        $driveSpacesById = [];
        foreach ($driveSpaces as $driveSpace) {
            if ($driveSpace instanceof DriveSpace && isset($driveSpace->id)) {
                $driveSpacesById[(int)$driveSpace->id] = $driveSpace;
            }
        }
        foreach ($driveSpaceListItems->getElements() as $driveSpaceListItem) {
            $driveSpace = $driveSpacesById[$driveSpaceListItem->id] ?? null;
            if ($driveSpace === null) {
                continue;
            }
            $driveSpaceListItem->displayName = $driveSpacesService->buildSpaceDisplayName($driveSpace);
            $driveSpaceListItem->groupLabel = $driveSpacesService->buildSpaceGroupLabel($driveSpace);
            $driveSpaceListItem->displayGroup = $driveSpacesService->buildSpaceDisplayGroup($driveSpace);
            $driveSpacesService->applySpaceNestingToItem($driveSpace, $driveSpaceListItem);
            $driveSpacesService->applySpaceOfferToItem($driveSpace, $driveSpaceListItem);
        }
        $driveSpaceListItems->sort($this->compareDriveSpaceListItems(...));
    }

    /** The order of the space list: {@see DriveSpacesService::compareSpaceListItems()} (group, nesting entry, rank there, name, id) */
    protected function compareDriveSpaceListItems(DriveSpaceListItem $driveSpaceListItem, DriveSpaceListItem $otherDriveSpaceListItem): int
    {
        /** @var DriveSpacesService $driveSpacesService */
        $driveSpacesService = DDDService::instance()->getService(DriveSpacesService::class);
        return $driveSpacesService->compareSpaceListItems($driveSpaceListItem, $otherDriveSpaceListItem);
    }

    /** The write result an agent note reads, from the node answer of F5 (the newest version is the one written) */
    protected function buildDriveFileWriteResultOfResponse(DriveNodeGetResponseDto $responseDto): DriveFileWriteResult
    {
        $driveFileWriteResult = new DriveFileWriteResult();
        $driveFileWriteResult->driveNode = $responseDto->driveNode ?? null;
        $driveFileWriteResult->isConflict = (bool)$responseDto->isConflict;
        $driveFileWriteResult->conflictReason = $responseDto->conflictReason;
        $newestVersion = $responseDto->driveFileVersions?->first();
        $driveFileWriteResult->driveFileVersion = $newestVersion instanceof DriveFileVersion ? $newestVersion : null;
        $driveFileWriteResult->isNewFile = $newestVersion instanceof DriveFileVersion && (int)$newestVersion->versionNumber === 1;
        return $driveFileWriteResult;
    }

    /** The answer of a byte route as the host route's DTO */
    protected function buildDriveUploadBytesResponse(DriveServiceResponse $driveServiceResponse): DriveUploadBytesResponseDto
    {
        /** @var DriveUploadBytesResponseDto $responseDto */
        $responseDto = static::hydrateDriveResponseDto($driveServiceResponse, DriveUploadBytesResponseDto::class);
        return $responseDto;
    }

    /**
     * The query and body parameters of a request DTO (by their `#[Parameter(in: …)]`, the DTO's own, not those of
     * {@see RequestDto}), unset and null values left out
     *
     * @param string[] $excludedParameterNames
     */
    public static function buildDriveServiceRequestParts(RequestDto $requestDto, array $excludedParameterNames = []): DriveServiceRequestParts
    {
        $driveServiceRequestParts = new DriveServiceRequestParts();
        foreach ((new ReflectionObject($requestDto))->getProperties(ReflectionProperty::IS_PUBLIC) as $reflectionProperty) {
            // the framework's own request parameters (`noCache`, the output format) are the host's, never the service's
            if ($reflectionProperty->isStatic() || $reflectionProperty->getDeclaringClass()->getName() === RequestDto::class
                || in_array($reflectionProperty->getName(), $excludedParameterNames, true) || !$reflectionProperty->isInitialized($requestDto)
            ) {
                continue;
            }
            $parameterAttributes = $reflectionProperty->getAttributes(Parameter::class);
            if ($parameterAttributes === []) {
                continue;
            }
            $parameterLocation = $parameterAttributes[0]->newInstance()->in;
            $value = $reflectionProperty->getValue($requestDto);
            if ($value === null) {
                continue;
            }
            if ($parameterLocation === Parameter::QUERY) {
                $driveServiceRequestParts->query[$reflectionProperty->getName()] = $value;
            } elseif ($parameterLocation === Parameter::BODY || $parameterLocation === Parameter::POST) {
                $driveServiceRequestParts->body[$reflectionProperty->getName()] = $value;
            }
        }
        return $driveServiceRequestParts;
    }

    /**
     * @template T of RestResponseDto
     * @param class-string<T> $responseDtoClass
     * @return T
     */
    public static function hydrateDriveResponseDto(DriveServiceResponse $driveServiceResponse, string $responseDtoClass): RestResponseDto
    {
        $responseDto = new $responseDtoClass();
        $data = $driveServiceResponse->data ?? new stdClass();
        $responseDto->setPropertiesFromObject($data, false);
        // a search answer whose body does not declare `searchTimings` still names its stages in `Server-Timing`
        if (property_exists($responseDto, 'searchTimings') && ($responseDto->searchTimings ?? null) === null) {
            $responseDto->searchTimings = DriveSearchService::findServiceSearchTimingsOfAnswer($driveServiceResponse);
        }
        return $responseDto;
    }

    protected function getDriveServiceClient(): DriveServiceClient
    {
        /** @var DriveServiceClient $driveServiceClient */
        $driveServiceClient = DDDService::instance()->getService(DriveServiceClient::class);
        return $driveServiceClient;
    }

    protected function getDriveUploadBytesService(): DriveUploadBytesService
    {
        /** @var DriveUploadBytesService $driveUploadBytesService */
        $driveUploadBytesService = DDDService::instance()->getService(DriveUploadBytesService::class);
        return $driveUploadBytesService;
    }

    protected function getDriveHostUrlsService(): DriveHostUrlsService
    {
        /** @var DriveHostUrlsService $driveHostUrlsService */
        $driveHostUrlsService = DDDService::instance()->getService(DriveHostUrlsService::class);
        return $driveHostUrlsService;
    }

    protected function getDriveActorNamesService(): DriveActorNamesService
    {
        /** @var DriveActorNamesService $driveActorNamesService */
        $driveActorNamesService = DDDService::instance()->getService(DriveActorNamesService::class);
        return $driveActorNamesService;
    }

    protected function getDriveNodesService(): DriveNodesService
    {
        /** @var DriveNodesService $driveNodesService */
        $driveNodesService = DDDService::instance()->getService(DriveNodesService::class);
        return $driveNodesService;
    }

    /**
     * The host's translations of a short content query on a search request (`translatedTerms`, when the caller sent
     * none and the host translates: `search.queryTranslation`). A known translation applies at once. A word met for
     * the first time is searched without them (pending); its model call starts only on a request with
     * `translateQuery=true` (the typing rested on the query) and runs after the response; null when nothing is
     * translated.
     */
    protected function applyQueryTranslationToSearchRequestDto(DriveSearchGetRequestDto|DriveCrossSpaceSearchGetRequestDto $requestDto): ?DriveSearchQueryTranslation
    {
        // a filter-only search has no words to translate
        if (trim($requestDto->query) === '' || $requestDto->inContent !== true || trim((string)($requestDto->translatedTerms ?? '')) !== '' || ($requestDto->literalQuery ?? false) === true) {
            return null;
        }
        $driveSearchQueryTranslationService = $this->getDriveSearchQueryTranslationService();
        $driveSearchQueryTranslation = $driveSearchQueryTranslationService->translateTypedQuery($requestDto->query, ($requestDto->translateQuery ?? false) === true);
        if ($driveSearchQueryTranslation->terms !== []) {
            $requestDto->translatedTerms = implode('|', $driveSearchQueryTranslation->terms);
        }
        if ($driveSearchQueryTranslation->isPending) {
            // the translations are not known yet: a correction would replace a real word whose translations may hit
            // ("zahn" by "tooth"); the service offers it as `didYouMean` only, the screen's second request may correct
            $requestDto->autoCorrect = false;
        }
        return $driveSearchQueryTranslation;
    }

    /**
     * The translation's state on the answer (`queryTranslationSkippedReason`, `queryTranslationPending`,
     * `queryTranslationRestMilliseconds` when it waits for `translateQuery=true`); a pending translation started by
     * this request runs after the response. The service's correction (`correctedQuery`: the typed query's known
     * translation found nothing) is translated under its own key; a `didYouMean` never is.
     */
    protected function applyQueryTranslationToSearchResponseDto(DriveSearchGetRequestDto|DriveCrossSpaceSearchGetRequestDto $requestDto, DriveNodesGetResponseDto|DriveCrossSpaceSearchGetResponseDto $responseDto, ?DriveSearchQueryTranslation $driveSearchQueryTranslation): void
    {
        if ($driveSearchQueryTranslation === null) {
            return;
        }
        $responseDto->queryTranslationSkippedReason = $driveSearchQueryTranslation->skippedReason;
        $responseDto->queryTranslationPending = $driveSearchQueryTranslation->isPending;
        if ($driveSearchQueryTranslation->isAwaitingRestedQuery) {
            $driveSearchQueryTranslationService = $this->getDriveSearchQueryTranslationService();
            $responseDto->queryTranslationRestMilliseconds = $driveSearchQueryTranslationService->findRestMilliseconds();
        } elseif ($driveSearchQueryTranslation->isPending && !$driveSearchQueryTranslation->isInFlightElsewhere) {
            $driveSearchQueryTranslationService = $this->getDriveSearchQueryTranslationService();
            $driveSearchQueryTranslationService->deferTranslation($requestDto->query);
        } elseif (!$driveSearchQueryTranslation->isPending && ($responseDto->correctedQuery ?? null) !== null) {
            $driveSearchQueryTranslationService = $this->getDriveSearchQueryTranslationService();
            $driveSearchQueryTranslationService->deferTranslationOfCorrection((string)$responseDto->correctedQuery);
        }
    }

    protected function getDriveSearchQueryTranslationService(): DriveSearchQueryTranslationService
    {
        /** @var DriveSearchQueryTranslationService $driveSearchQueryTranslationService */
        $driveSearchQueryTranslationService = DDDService::instance()->getService(DriveSearchQueryTranslationService::class);
        return $driveSearchQueryTranslationService;
    }

    protected function getDriveSearchService(): DriveSearchService
    {
        /** @var DriveSearchService $driveSearchService */
        $driveSearchService = DDDService::instance()->getService(DriveSearchService::class);
        return $driveSearchService;
    }
}
