<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Admin\CloudDrive;

use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveArchiveResponseDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveExternalArchiveCreateRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveExternalItemsBulkRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveExternalItemsBulkResponseDto;
use DDD\Domain\AI\Exceptions\Connections\AgentConnectionRefusedException;
use DDD\Domain\AI\Libs\Connections\AgentConnectionDriveSearchFilters;
use DDD\Domain\AI\Entities\Connections\AgentConnectionsAccountRights;
use DDD\Domain\AI\Services\Conversations\Entitlements\AIConversationEntitlementsService;
use DDD\Domain\CloudDrive\Entities\Content\DriveContentGrant;
use DDD\Domain\CloudDrive\Entities\Contexts\DriveScopeGrant;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalItemDetails;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodes;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\Uploads\DriveUploadRequest;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveAdminService;
use DDD\Domain\CloudDrive\Services\Content\DriveHostUrlsService;
use DDD\Domain\CloudDrive\Services\Content\DriveUploadBytesService;
use DDD\Domain\CloudDrive\Services\DriveActorNamesService;
use DDD\Domain\CloudDrive\Services\DriveCallContextsService;
use DDD\Domain\CloudDrive\Services\DriveNodesService;
use DDD\Domain\CloudDrive\Services\DriveSpacesService;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\ForbiddenException;
use DDD\Infrastructure\Exceptions\InternalErrorException;
use DDD\Infrastructure\Exceptions\NotFoundException;
use DDD\Infrastructure\Services\AuthService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Modules\CloudDrive\CloudDriveModule;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveExternalChildrenGetRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveExternalChildrenGetResponseDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveExternalContentPostRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveExternalContentResponseDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveExternalCopyFromDriveRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveExternalCopyToDriveRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveExternalCopyToDriveResponseDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveExternalFolderCreateRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveExternalFoldersGetResponseDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveExternalItemGetRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveExternalItemGetResponseDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveExternalItemMoveRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveExternalItemTrashResponseDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveExternalSearchGetRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveExternalSearchGetResponseDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveExternalSpaceGetRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveExternalSpaceGetResponseDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveExternalSpacesGetResponseDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveExternalUploadCompleteRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveRenditionResponseDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveUploadBytesResponseDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveUploadContentPutRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveUploadPartPutRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveUploadPartsRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveUploadReservationResponseDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveUploadReserveRequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Summary;
use DDD\Presentation\Base\Router\Routes\Get;
use DDD\Presentation\Base\Router\Routes\Post;
use DDD\Presentation\Base\Router\Routes\Put;
use stdClass;
use Symfony\Component\HttpFoundation\Request;

/**
 * The file manager's backend for EXTERNAL drives (a released root of a drive connection of mgamadeus/ddd-agents, e.g.
 * a Google Drive folder or shared drive): the spaces with the facts of their connection, folders, the known folder
 * tree, one item with its path, search, content (download, inline, PDF rendition), uploads (reserve, parts,
 * complete), new folder, rename and move, trash, and the copy of a file into one of the drive's own spaces. A host
 * mounts it with one controller beside the one of {@see CloudDriveControllerTrait}
 * (`#[Route('/common/cloudDrive/external')] class AdminCloudDriveExternalController extends AdminController { use
 * CloudDriveExternalControllerTrait; }`) with the same access hook.
 *
 * Who sees and changes what is decided by the connection alone, for the signed-in account: its owner, or a release
 * to an agent space the account is a member of, the roots and the FILES level of that reach. The drive's own space
 * rights never reach an external space. Every provider call runs through the connection gate (level, roots, stage
 * guard, audit); a person's click is the yes of a write. The items answer in the shape of the node routes
 * (`DriveNodeListItem` with a few fields more), so a file manager draws both with one mapping.
 */
trait CloudDriveExternalControllerTrait
{
    /** An application whose rule is an account predicate, not a role, throws ForbiddenException here */
    protected function throwForbiddenUnlessCloudDriveAccessAllowed(): void
    {
    }

    /** The audience the callers of this controller act as when a file is copied into one of the drive's own spaces */
    protected function getDriveAudience(): string
    {
        return DriveSpace::AUDIENCE_INTERNAL;
    }

    /**
     * HOST HOOK: whether the signed-in account manages the agent's system connections (the hook of the same name of
     * the connections admin; default the right `manageSystemAgentConnections`). Such an account, like the owner of
     * an own connection, sees the path above a released folder root (`external.rootPath`).
     */
    protected function mayManageSystemConnectionsOfExternalDrives(): bool
    {
        /** @var AIConversationEntitlementsService $aIConversationEntitlementsService */
        $aIConversationEntitlementsService = DDDService::instance()->getService(AIConversationEntitlementsService::class);
        $accountRights = $aIConversationEntitlementsService->findComposedAccountRightsOfCurrentAccount();
        return $accountRights !== null && $accountRights->getMissingRightNames([AgentConnectionsAccountRights::MANAGE_SYSTEM_AGENT_CONNECTIONS]) === [];
    }

    /**
     * Runs first in every action: the access hook, external drives available at all, and the signed-in account the
     * connection is asked for.
     *
     * @return int the signed-in account
     * @throws ForbiddenException
     * @throws BadRequestException
     */
    protected function prepareCloudDriveExternalAction(): int
    {
        $this->throwForbiddenUnlessCloudDriveAccessAllowed();
        if (!class_exists(CloudDriveModule::AGENT_CONNECTIONS_CLASS)) {
            throw new ForbiddenException('External drives are not available.');
        }
        $authAccount = AuthService::instance()->getAccount();
        if ($authAccount === null || !isset($authAccount->id)) {
            throw new ForbiddenException('External drives need a signed-in account.');
        }
        /** @var DriveCallContextsService $driveCallContextsService */
        $driveCallContextsService = DDDService::instance()->getService(DriveCallContextsService::class);
        $driveCallContextsService->setCurrentAudience($this->getDriveAudience());
        return (int)$authAccount->id;
    }

    protected function getExternalDriveAdminService(): ExternalDriveAdminService
    {
        /** @var ExternalDriveAdminService $externalDriveAdminService */
        $externalDriveAdminService = DDDService::instance()->getService(ExternalDriveAdminService::class);
        return $externalDriveAdminService;
    }

    /**
     * The external drives the signed-in account reaches: its own drive connections and the ones released to an agent
     * space it works in, one space per released root, each with the facts of its connection and root.
     *
     * @throws ForbiddenException
     * @throws BadRequestException
     */
    #[Get('/spaces/list')]
    #[Summary('DriveExternalSpaces List')]
    public function listExternalDriveSpaces(): DriveExternalSpacesGetResponseDto
    {
        $accountId = $this->prepareCloudDriveExternalAction();
        $externalDriveAdminService = $this->getExternalDriveAdminService();
        $managesSystemConnections = $this->mayManageSystemConnectionsOfExternalDrives();
        $responseDto = new DriveExternalSpacesGetResponseDto();
        $responseDto->items = $externalDriveAdminService->findSpaceListItemsOfAccount($accountId, $managesSystemConnections);
        $responseDto->connections = $externalDriveAdminService->findConnectionListItemsOfAccount($accountId, $managesSystemConnections, $responseDto->items);
        return $responseDto;
    }

    /**
     * One external drive with the facts of its connection and root.
     *
     * @throws NotFoundException
     * @throws ForbiddenException
     * @throws BadRequestException
     */
    #[Get('/spaces/{driveSpaceId}', requirements: ['driveSpaceId' => '\d+'])]
    #[Summary('DriveExternalSpace Details')]
    public function getExternalDriveSpace(DriveExternalSpaceGetRequestDto $requestDto): DriveExternalSpaceGetResponseDto
    {
        $accountId = $this->prepareCloudDriveExternalAction();
        $responseDto = new DriveExternalSpaceGetResponseDto();
        $responseDto->item = $this->getExternalDriveAdminService()->requireSpaceListItem($requestDto->driveSpaceId, $accountId, $this->mayManageSystemConnectionsOfExternalDrives());
        return $responseDto;
    }

    /**
     * One page of a folder (the root when none is named), folders first, then by name. The folder is listed at the
     * provider again when the stored listing is older than two minutes.
     *
     * @throws NotFoundException
     * @throws ForbiddenException
     * @throws BadRequestException
     */
    #[Get('/spaces/{driveSpaceId}/children')]
    #[Summary('DriveExternalItems List')]
    public function listExternalDriveChildren(DriveExternalChildrenGetRequestDto $requestDto): DriveExternalChildrenGetResponseDto
    {
        $accountId = $this->prepareCloudDriveExternalAction();
        $externalDriveAdminService = $this->getExternalDriveAdminService();
        $driveExternalItemsPage = $externalDriveAdminService->listChildren(
            $externalDriveAdminService->requireSpace($requestDto->driveSpaceId),
            $accountId,
            $requestDto->parentItemId,
            $requestDto->cursor,
            $requestDto->limit
        );
        $responseDto = new DriveExternalChildrenGetResponseDto();
        $responseDto->items = $driveExternalItemsPage->items;
        $responseDto->nextCursor = $driveExternalItemsPage->nextCursor;
        return $responseDto;
    }

    /**
     * Every folder of the space that is known so far, the root included, flat (a folder tree in one call; no provider
     * call). A folder is known once its parent was listed or a search met it.
     *
     * @throws NotFoundException
     * @throws ForbiddenException
     * @throws BadRequestException
     */
    #[Get('/spaces/{driveSpaceId}/folders')]
    #[Summary('DriveExternalFolders List')]
    public function listExternalDriveFolders(DriveExternalSpaceGetRequestDto $requestDto): DriveExternalFoldersGetResponseDto
    {
        $accountId = $this->prepareCloudDriveExternalAction();
        $externalDriveAdminService = $this->getExternalDriveAdminService();
        $driveExternalItemsPage = $externalDriveAdminService->listKnownFolders($externalDriveAdminService->requireSpace($requestDto->driveSpaceId), $accountId);
        $responseDto = new DriveExternalFoldersGetResponseDto();
        $responseDto->items = $driveExternalItemsPage->items;
        $responseDto->isTruncated = $driveExternalItemsPage->isTruncated;
        return $responseDto;
    }

    /**
     * A search of the provider inside this space's root only, files first. Every hit has an id and a parent (the
     * folders above it join the known folders).
     *
     * @throws NotFoundException
     * @throws ForbiddenException
     * @throws BadRequestException
     */
    #[Get('/spaces/{driveSpaceId}/search')]
    #[Summary('DriveExternalItems Search')]
    public function searchExternalDriveItems(DriveExternalSearchGetRequestDto $requestDto): DriveExternalSearchGetResponseDto
    {
        $accountId = $this->prepareCloudDriveExternalAction();
        $externalDriveAdminService = $this->getExternalDriveAdminService();
        $requestDto->requireWordsOrFilter();
        $driveSpace = $externalDriveAdminService->requireSpace($requestDto->driveSpaceId);
        $driveSearchRequest = $requestDto->buildSearchRequest();
        try {
            // what only this route knows: the creation window, a folder of the space, the SHARED_DRIVE type
            $placeFilters = new AgentConnectionDriveSearchFilters(
                createdFrom: $requestDto->createdFrom,
                createdTo: $requestDto->createdTo,
                types: $requestDto->getProviderOnlyTypeNames(),
                inFolderId: $requestDto->inFolderId !== null ? $externalDriveAdminService->requireProviderFolderIdOfItem($driveSpace, $accountId, $requestDto->inFolderId) : null,
            );
        } catch (AgentConnectionRefusedException $refused) {
            throw new BadRequestException($refused->getMessage());
        }
        $driveExternalItemsPage = $externalDriveAdminService->searchPlace($driveSpace, $accountId, $driveSearchRequest, $placeFilters);
        $responseDto = new DriveExternalSearchGetResponseDto();
        $responseDto->items = $driveExternalItemsPage->items;
        $responseDto->nextContinuation = $driveExternalItemsPage->nextCursor;
        $responseDto->supportedSearchFilters = $externalDriveAdminService->findSupportedSearchRequestFilters($driveSpace, $accountId);
        $responseDto->unsupportedFilters = $driveExternalItemsPage->unsupportedFilters;
        $responseDto->isCut = $driveExternalItemsPage->isCut;
        return $responseDto;
    }

    /**
     * One item, read fresh at the provider, with its path and the folders above it.
     *
     * @throws NotFoundException
     * @throws ForbiddenException
     * @throws BadRequestException
     */
    #[Get('/items/{driveExternalItemId}', requirements: ['driveExternalItemId' => '\d+'])]
    #[Summary('DriveExternalItem Details')]
    public function getExternalDriveItem(DriveExternalItemGetRequestDto $requestDto): DriveExternalItemGetResponseDto
    {
        $accountId = $this->prepareCloudDriveExternalAction();
        return $this->buildExternalDriveItemResponse($this->getExternalDriveAdminService()->getItemDetails($requestDto->driveExternalItemId, $accountId));
    }

    /**
     * A short-lived content URL of an item: DOWNLOAD (the original as an attachment; a Google Doc, Sheet or Slides as
     * its PDF export) or INLINE (a preview; a native document as its text view). The bytes are fetched from the
     * provider once per revision, scanned, and served by the backend; the URL holds a signed token and every fetch
     * checks the account's reach, the item's place in the released folders and its revision again. `state` READY
     * carries the grant; PENDING (`reasonCode` SCAN_PENDING) means the malware scan of the fetched bytes still runs:
     * ask again after `retryAfterSeconds` (no new provider download). A blocked file answers 400 with `reasonCode`
     * CONTENT_INFECTED, CONTENT_BLOCKED or CONTENT_SCAN_FAILED.
     *
     * @throws NotFoundException
     * @throws ForbiddenException
     * @throws BadRequestException
     * @throws InternalErrorException
     */
    #[Post('/items/{driveExternalItemId}/content')]
    #[Summary('DriveExternalItem Content')]
    public function createExternalDriveItemContent(DriveExternalContentPostRequestDto $requestDto): DriveExternalContentResponseDto
    {
        $accountId = $this->prepareCloudDriveExternalAction();
        $purpose = strtoupper((string)($requestDto->purpose ?? DriveContentGrant::PURPOSE_DOWNLOAD));
        return DriveExternalContentResponseDto::fromAnswer($this->getExternalDriveAdminService()->requestContentGrant($requestDto->driveExternalItemId, $accountId, $purpose));
    }

    /**
     * The PDF rendition of an item, with the contract of the node rendition route: READY with a short-lived inline
     * URL, PENDING while a worker converts an Office file (ask again every few seconds) or FAILED with a reason. A
     * Google Doc, Sheet or Slides is the provider's PDF export, READY at once. While the malware scan of the fetched
     * bytes still runs it answers PENDING with `reasonCode` SCAN_PENDING, `retryAfterSeconds` and a `Retry-After`
     * header (no new provider download). The first view of a large file (setting
     * `connectedDriveViewing.deferFetchAboveBytes`, 8 MB) answers PENDING with `reasonCode` FETCH_PENDING at once and
     * fetches the bytes after the response. A blocked file answers 400 with `reasonCode` CONTENT_INFECTED,
     * CONTENT_BLOCKED or CONTENT_SCAN_FAILED. `hasPdfRendition` of the item says whether the route is worth calling;
     * for any other file it answers 400.
     *
     * @throws NotFoundException
     * @throws ForbiddenException
     * @throws BadRequestException
     * @throws InternalErrorException
     */
    #[Get('/items/{driveExternalItemId}/rendition')]
    #[Summary('DriveExternalItem Rendition')]
    public function getExternalDriveItemRendition(DriveExternalItemGetRequestDto $requestDto): DriveRenditionResponseDto
    {
        $accountId = $this->prepareCloudDriveExternalAction();
        return DriveRenditionResponseDto::fromRendition($this->getExternalDriveAdminService()->requestRenditionDeferringFetch($requestDto->driveExternalItemId, $accountId));
    }

    /**
     * A new folder at the provider.
     *
     * @throws NotFoundException
     * @throws ForbiddenException
     * @throws BadRequestException
     */
    #[Post('/spaces/{driveSpaceId}/folders')]
    #[Summary('DriveExternalFolder Creation')]
    public function createExternalDriveFolder(DriveExternalFolderCreateRequestDto $requestDto): DriveExternalItemGetResponseDto
    {
        $accountId = $this->prepareCloudDriveExternalAction();
        $externalDriveAdminService = $this->getExternalDriveAdminService();
        return $this->buildExternalDriveItemResponse($externalDriveAdminService->createFolder(
            $externalDriveAdminService->requireSpace($requestDto->driveSpaceId),
            $accountId,
            $requestDto->parentItemId,
            $requestDto->name
        ));
    }

    /**
     * Reserves an upload into an external drive (the largest file, the type rules): the bytes go to the backend as
     * for a node upload (`PUT …/uploads/{driveBlobId}/content` or `…/parts/{partNumber}`), then complete the upload.
     *
     * @throws NotFoundException
     * @throws ForbiddenException
     * @throws BadRequestException
     * @throws InternalErrorException
     */
    #[Post('/spaces/{driveSpaceId}/uploads')]
    #[Summary('DriveExternalUpload Reservation')]
    public function reserveExternalDriveUpload(DriveUploadReserveRequestDto $requestDto): DriveUploadReservationResponseDto
    {
        $accountId = $this->prepareCloudDriveExternalAction();
        $externalDriveAdminService = $this->getExternalDriveAdminService();
        $driveUploadRequest = new DriveUploadRequest();
        $driveUploadRequest->sizeBytes = $requestDto->sizeBytes;
        $driveUploadRequest->contentType = $requestDto->contentType;
        $driveUploadRequest->contentMd5 = $requestDto->contentMd5;
        $driveUploadRequest->sha256 = $requestDto->sha256 !== null ? strtolower($requestDto->sha256) : null;
        $driveUploadRequest->idempotencyKey = $requestDto->idempotencyKey;
        $driveUploadRequest->fileName = $requestDto->fileName !== null && trim($requestDto->fileName) !== '' ? trim($requestDto->fileName) : null;
        $responseDto = new DriveUploadReservationResponseDto();
        $responseDto->reservation = $externalDriveAdminService->reserveUpload($externalDriveAdminService->requireSpace($requestDto->driveSpaceId), $accountId, $driveUploadRequest);
        // the service's byte routes and the upload token stay with the host
        DriveUploadBytesService::stripHostOnlyFields($responseDto->reservation);
        return $responseDto;
    }

    /**
     * The state of a running upload, to resume it: the parts the store holds already.
     *
     * @throws NotFoundException
     * @throws ForbiddenException
     * @throws BadRequestException
     */
    #[Post('/uploads/{driveBlobId}/parts')]
    #[Summary('DriveExternalUpload Parts')]
    public function createExternalDriveUploadParts(DriveUploadPartsRequestDto $requestDto): DriveUploadReservationResponseDto
    {
        $accountId = $this->prepareCloudDriveExternalAction();
        $externalDriveAdminService = $this->getExternalDriveAdminService();
        $responseDto = new DriveUploadReservationResponseDto();
        $responseDto->reservation = $externalDriveAdminService->buildUploadReservation($externalDriveAdminService->requireUpload($requestDto->driveBlobId, $accountId));
        DriveUploadBytesService::stripHostOnlyFields($responseDto->reservation);
        return $responseDto;
    }

    /**
     * The whole content of a single-part upload, streamed from the request body through the backend into the drive
     * (F3 with the upload token of K9 / K17, which the host holds). Send `Content-Type: application/octet-stream` and
     * `Content-Length`.
     *
     * @throws NotFoundException
     * @throws ForbiddenException
     * @throws BadRequestException
     * @throws InternalErrorException
     */
    #[Put('/uploads/{driveBlobId}/content')]
    #[Summary('DriveExternalUpload Content')]
    public function putExternalDriveUploadContent(DriveUploadContentPutRequestDto $requestDto, Request $request): DriveUploadBytesResponseDto
    {
        $accountId = $this->prepareCloudDriveExternalAction();
        $externalDriveAdminService = $this->getExternalDriveAdminService();
        $this->requireContentLengthOfExternalUpload($request);
        return $this->sendExternalDriveUploadBytes($externalDriveAdminService, $requestDto->driveBlobId, $accountId, null, $request);
    }

    /**
     * One part of a multipart upload, streamed from the request body through the backend into the drive's part (F4). Send
     * `Content-Type: application/octet-stream`, `Content-Length` and optionally `Content-MD5`.
     *
     * @throws NotFoundException
     * @throws ForbiddenException
     * @throws BadRequestException
     * @throws InternalErrorException
     */
    #[Put('/uploads/{driveBlobId}/parts/{partNumber}', requirements: ['partNumber' => '\d+'])]
    #[Summary('DriveExternalUpload Part')]
    public function putExternalDriveUploadPart(DriveUploadPartPutRequestDto $requestDto, Request $request): DriveUploadBytesResponseDto
    {
        $accountId = $this->prepareCloudDriveExternalAction();
        $externalDriveAdminService = $this->getExternalDriveAdminService();
        $this->requireContentLengthOfExternalUpload($request);
        return $this->sendExternalDriveUploadBytes($externalDriveAdminService, $requestDto->driveBlobId, $accountId, $requestDto->partNumber, $request);
    }

    /**
     * Completes an upload into a file at the provider: a new file in the folder, or new content of the file of that
     * name when `expectedRevision` or `replaceExisting` is sent. Without either, a file of that name answers
     * `isConflict` with the file and nothing is written (the upload stays open for the retry). The bytes are scanned
     * first; refused bytes answer 400 with the reason. A scan that has not ended yet answers `uploadState` PENDING
     * (`reasonCode` SCAN_PENDING, `retryAfterSeconds`): the upload is kept, the same completion sent again continues.
     *
     * @throws NotFoundException
     * @throws ForbiddenException
     * @throws BadRequestException
     * @throws InternalErrorException
     */
    #[Post('/uploads/{driveBlobId}/complete')]
    #[Summary('DriveExternalUpload Completion')]
    public function completeExternalDriveUpload(DriveExternalUploadCompleteRequestDto $requestDto): DriveExternalItemGetResponseDto
    {
        $accountId = $this->prepareCloudDriveExternalAction();
        $externalDriveAdminService = $this->getExternalDriveAdminService();
        $driveBlob = $externalDriveAdminService->requireUpload($requestDto->driveBlobId, $accountId);
        return $this->buildExternalDriveItemResponse($externalDriveAdminService->completeUpload(
            $driveBlob,
            $accountId,
            $requestDto->parentItemId,
            $requestDto->name,
            $requestDto->expectedRevision !== null && $requestDto->expectedRevision !== '' ? $requestDto->expectedRevision : null,
            $requestDto->replaceExisting ?? false
        ));
    }

    /**
     * Renames and/or moves an item inside its own drive (the target folder is an item of the SAME space).
     *
     * @throws NotFoundException
     * @throws ForbiddenException
     * @throws BadRequestException
     */
    #[Post('/items/{driveExternalItemId}/move')]
    #[Summary('DriveExternalItem Move')]
    public function moveExternalDriveItem(DriveExternalItemMoveRequestDto $requestDto): DriveExternalItemGetResponseDto
    {
        $accountId = $this->prepareCloudDriveExternalAction();
        return $this->buildExternalDriveItemResponse($this->getExternalDriveAdminService()->moveItem(
            $requestDto->driveExternalItemId,
            $accountId,
            $requestDto->targetParentItemId,
            $requestDto->name
        ));
    }

    /**
     * Moves an item to the provider's trash (it is restored there); it leaves the lists.
     *
     * @throws NotFoundException
     * @throws ForbiddenException
     * @throws BadRequestException
     */
    #[Post('/items/{driveExternalItemId}/trash')]
    #[Summary('DriveExternalItem Trash')]
    public function trashExternalDriveItem(DriveExternalItemGetRequestDto $requestDto): DriveExternalItemTrashResponseDto
    {
        $accountId = $this->prepareCloudDriveExternalAction();
        $responseDto = new DriveExternalItemTrashResponseDto();
        $responseDto->parentNodeId = $this->getExternalDriveAdminService()->trashItem($requestDto->driveExternalItemId, $accountId);
        $responseDto->trashedItemId = $requestDto->driveExternalItemId;
        return $responseDto;
    }

    /**
     * Moves several items of one connected drive into one of its folders, item by item: every item answers done or
     * skipped with its reason (`results`), one never stops the others.
     *
     * @throws NotFoundException
     * @throws ForbiddenException
     * @throws BadRequestException no items, too many, no target
     */
    #[Post('/spaces/{driveSpaceId}/items/move')]
    #[Summary('DriveExternalItems Bulk Move')]
    public function moveExternalDriveItems(DriveExternalItemsBulkRequestDto $requestDto): DriveExternalItemsBulkResponseDto
    {
        $accountId = $this->prepareCloudDriveExternalAction();
        if ($requestDto->targetParentItemId === null) {
            throw new BadRequestException('Name the target folder (targetParentItemId).');
        }
        $this->requireExternalItemsOfSpace($requestDto->driveSpaceId, $accountId);
        return DriveExternalItemsBulkResponseDto::ofResults($this->getExternalDriveAdminService()->moveItems($requestDto->driveExternalItemIds, $accountId, $requestDto->targetParentItemId));
    }

    /**
     * Copies several items of one connected drive into one of its folders at the provider (a folder with the files
     * below it), item by item, each done (the copy, the files copied, what was refused) or skipped with its reason.
     * Level CREATE of the connection; a taken name gets the copy name of the host's language.
     *
     * @throws NotFoundException
     * @throws ForbiddenException
     * @throws BadRequestException
     */
    #[Post('/spaces/{driveSpaceId}/items/copy')]
    #[Summary('DriveExternalItems Bulk Copy')]
    public function copyExternalDriveItems(DriveExternalItemsBulkRequestDto $requestDto, DriveSpacesService $driveSpacesService): DriveExternalItemsBulkResponseDto
    {
        $accountId = $this->prepareCloudDriveExternalAction();
        if ($requestDto->targetParentItemId === null) {
            throw new BadRequestException('Name the target folder (targetParentItemId).');
        }
        $this->requireExternalItemsOfSpace($requestDto->driveSpaceId, $accountId);
        $driveCopyNameTemplates = $driveSpacesService->buildCopyNameTemplates();
        return DriveExternalItemsBulkResponseDto::ofResults($this->getExternalDriveAdminService()->copyItems(
            $requestDto->driveSpaceId,
            $requestDto->driveExternalItemIds,
            $accountId,
            $requestDto->targetParentItemId,
            $driveCopyNameTemplates->copyNameTemplate,
            $driveCopyNameTemplates->copyNameTemplateNumbered
        ));
    }

    /**
     * Copies files of our drive into one folder of a connected drive ("save in Google Drive"), file by file: each read
     * under the person's own rights (its READ right on our space), through the intake of the connected drive, uploaded
     * under a free name (the host's copy name), each done (`driveNodeId`, the copy as `item`) or skipped with its
     * reason. Level CREATE of the connection, like an upload; folders of our drive are skipped (select their files).
     *
     * @throws NotFoundException
     * @throws ForbiddenException
     * @throws BadRequestException
     */
    #[Post('/spaces/{driveSpaceId}/items/copyFromDrive')]
    #[Summary('DriveExternalItems Copy From Drive')]
    public function copyDriveNodesIntoExternalDrive(DriveExternalCopyFromDriveRequestDto $requestDto, DriveSpacesService $driveSpacesService): DriveExternalItemsBulkResponseDto
    {
        $accountId = $this->prepareCloudDriveExternalAction();
        $driveCopyNameTemplates = $driveSpacesService->buildCopyNameTemplates();
        return DriveExternalItemsBulkResponseDto::ofResults($this->getExternalDriveAdminService()->copyDriveNodesIntoFolder(
            $requestDto->driveSpaceId,
            $requestDto->driveNodeIds,
            $accountId,
            $requestDto->targetParentItemId,
            $driveCopyNameTemplates->copyNameTemplate,
            $driveCopyNameTemplates->copyNameTemplateNumbered
        ));
    }

    /**
     * Moves several items of one connected drive to the provider's trash (restored there), item by item, each done or
     * skipped with its reason.
     *
     * @throws NotFoundException
     * @throws ForbiddenException
     * @throws BadRequestException
     */
    #[Post('/spaces/{driveSpaceId}/items/trash')]
    #[Summary('DriveExternalItems Bulk Trash')]
    public function trashExternalDriveItems(DriveExternalItemsBulkRequestDto $requestDto): DriveExternalItemsBulkResponseDto
    {
        $accountId = $this->prepareCloudDriveExternalAction();
        $this->requireExternalItemsOfSpace($requestDto->driveSpaceId, $accountId);
        return DriveExternalItemsBulkResponseDto::ofResults($this->getExternalDriveAdminService()->trashItems($requestDto->driveExternalItemIds, $accountId));
    }

    /**
     * Items of a connected drive as one ZIP download: folders with everything below them, each file fetched as for a
     * single download (a Google Doc, Sheet or Slides as its PDF export) and scanned; what cannot be fetched or is not
     * released is left out and listed inside the ZIP. Same answer as the drive's own ZIP route.
     *
     * @throws NotFoundException
     * @throws ForbiddenException
     * @throws BadRequestException
     * @throws InternalErrorException
     */
    #[Post('/spaces/{driveSpaceId}/archives')]
    #[Summary('DriveExternalArchive Create')]
    public function createExternalDriveArchive(DriveExternalArchiveCreateRequestDto $requestDto): DriveArchiveResponseDto
    {
        $accountId = $this->prepareCloudDriveExternalAction();
        $responseDto = new DriveArchiveResponseDto();
        $responseDto->archive = $this->getExternalDriveAdminService()->prepareArchive($requestDto->driveSpaceId, $accountId, $requestDto->driveExternalItemIds, $requestDto->fileName);
        return $responseDto;
    }

    /**
     * The space of a bulk call is one the account reaches (each item is checked again by its own step)
     *
     * @throws NotFoundException
     * @throws ForbiddenException
     */
    protected function requireExternalItemsOfSpace(int $driveSpaceId, int $accountId): void
    {
        $this->getExternalDriveAdminService()->requireArchiveReach($driveSpaceId, $accountId);
    }

    /**
     * Copies one file into a folder of one of the drive's OWN spaces: the bytes are read through the connection
     * (reach, released folders, scan) and written by the drive's import under the caller's rights on the target
     * space (flow rule, origin in the version comment). A Google Doc or Slides is copied as its markdown view, a
     * Sheet as CSV. When the flow rule asks for the owner's consent the answer is `needsOwnerConsent`; send the
     * person's yes as `hasOwnerConsent`.
     *
     * @throws NotFoundException
     * @throws ForbiddenException
     * @throws BadRequestException
     * @throws InternalErrorException
     */
    #[Post('/items/{driveExternalItemId}/copyToDrive')]
    #[Summary('DriveExternalItem Copy To Drive')]
    public function copyExternalDriveItemToDrive(
        DriveExternalCopyToDriveRequestDto $requestDto,
        DriveSpacesService $driveSpacesService,
        DriveNodesService $driveNodesService
    ): DriveExternalCopyToDriveResponseDto {
        $accountId = $this->prepareCloudDriveExternalAction();
        $targetDriveSpace = $driveSpacesService->requireSpaceWithRight($requestDto->targetDriveSpaceId, DriveScopeGrant::RIGHT_WRITE);
        $targetFolderPath = trim((string)($requestDto->targetFolderPath ?? ''));
        if ($requestDto->targetFolderNodeId !== null) {
            $targetFolderNode = $driveNodesService->findNodeOfSpace($targetDriveSpace, $requestDto->targetFolderNodeId);
            if (!$targetFolderNode instanceof DriveNode || !$targetFolderNode->isFolder()) {
                throw new NotFoundException('Target folder not found.');
            }
            $targetFolderPath = $driveNodesService->buildPath($targetFolderNode);
        }
        $driveImportResult = $this->getExternalDriveAdminService()->copyItemToDrive(
            $requestDto->driveExternalItemId,
            $accountId,
            $targetDriveSpace,
            $targetFolderPath,
            $requestDto->hasOwnerConsent ?? false
        );
        $responseDto = new DriveExternalCopyToDriveResponseDto();
        $driveImportedFile = $driveImportResult->importedFiles->first();
        if ($driveImportedFile === null) {
            $refusalReason = $driveImportResult->refusedLines[0] ?? 'The file was not copied.';
            if (!$driveImportResult->needsOwnerConsent) {
                throw new BadRequestException($refusalReason);
            }
            $responseDto->needsOwnerConsent = true;
            $responseDto->refusalReason = $refusalReason;
            return $responseDto;
        }
        $responseDto->driveNode = $driveImportedFile->driveNode;
        $responseDto->path = $driveImportedFile->path;
        $responseDto->isUnchanged = $driveImportedFile->isUnchanged;
        $driveNodes = new DriveNodes();
        $driveNodes->add($driveImportedFile->driveNode);
        $responseDto->item = $driveNodesService->buildListItems($driveNodes, $targetDriveSpace)->first();
        if ($responseDto->item !== null) {
            /** @var DriveActorNamesService $driveActorNamesService */
            $driveActorNamesService = DDDService::instance()->getService(DriveActorNamesService::class);
            $driveActorNamesService->fillNames([$responseDto->item]);
            /** @var DriveHostUrlsService $driveHostUrlsService */
            $driveHostUrlsService = DDDService::instance()->getService(DriveHostUrlsService::class);
            $driveHostUrlsService->applyToListItem($responseDto->item);
        }
        return $responseDto;
    }

    /**
     * The upload byte step of an external drive: the connection's reach of the upload (`requireUpload()`), the
     * reservation again with a fresh upload token (K17), then the request body streamed to F3 / F4
     * ({@see DriveUploadBytesService::sendRequestBody()})
     *
     * @throws NotFoundException
     * @throws ForbiddenException
     * @throws BadRequestException
     * @throws InternalErrorException
     */
    protected function sendExternalDriveUploadBytes(ExternalDriveAdminService $externalDriveAdminService, int $driveBlobId, int $accountId, ?int $partNumber, Request $request): DriveUploadBytesResponseDto
    {
        $driveUploadReservation = $externalDriveAdminService->buildUploadReservation($externalDriveAdminService->requireUpload($driveBlobId, $accountId));
        /** @var DriveUploadBytesService $driveUploadBytesService */
        $driveUploadBytesService = DDDService::instance()->getService(DriveUploadBytesService::class);
        $driveUploadTarget = $driveUploadBytesService->findUploadTargetOfReservation($driveUploadReservation, $partNumber);
        $driveServiceResponse = $driveUploadBytesService->sendRequestBody($request, $driveUploadTarget->bytePath, $driveUploadTarget->uploadToken);
        $responseDto = new DriveUploadBytesResponseDto();
        $data = $driveServiceResponse->data ?? new stdClass();
        $responseDto->setPropertiesFromObject($data, false);
        return $responseDto;
    }

    protected function buildExternalDriveItemResponse(DriveExternalItemDetails $driveExternalItemDetails): DriveExternalItemGetResponseDto
    {
        $responseDto = new DriveExternalItemGetResponseDto();
        $responseDto->item = $driveExternalItemDetails->item;
        $responseDto->path = $driveExternalItemDetails->path;
        $responseDto->ancestors = $driveExternalItemDetails->ancestors;
        $responseDto->isConflict = $driveExternalItemDetails->isConflict;
        $responseDto->conflictReason = $driveExternalItemDetails->conflictReason;
        $responseDto->uploadState = $driveExternalItemDetails->uploadState;
        $responseDto->reasonCode = $driveExternalItemDetails->reasonCode;
        $responseDto->retryAfterSeconds = $driveExternalItemDetails->retryAfterSeconds;
        return $responseDto;
    }

    /**
     * @throws BadRequestException
     */
    protected function requireContentLengthOfExternalUpload(Request $request): int
    {
        $contentLength = $request->headers->get('Content-Length');
        if ($contentLength === null || !ctype_digit((string)$contentLength)) {
            throw new BadRequestException('Send the bytes with a Content-Length header.');
        }
        return (int)$contentLength;
    }
}
