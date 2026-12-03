<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services;

use DDD\Domain\CloudDrive\Entities\Archives\DriveArchive;
use DDD\Domain\CloudDrive\Entities\Archives\DriveArchiveBlobEntries;
use DDD\Domain\CloudDrive\Entities\Archives\DriveArchiveSkippedItems;
use DDD\Domain\CloudDrive\Entities\Content\DriveArchiveContentToken;
use DDD\Domain\CloudDrive\Entities\Content\DriveContentToken;
use DDD\Domain\CloudDrive\Entities\Contexts\DriveCallContext;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveAdminService;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceCallsTrait;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceResponse;
use DDD\Infrastructure\Base\DateTime\DateTime;
use DDD\Infrastructure\Exceptions\Exception;
use DDD\Infrastructure\Exceptions\ForbiddenException;
use DDD\Infrastructure\Exceptions\InternalErrorException;
use DDD\Infrastructure\Services\AuthService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;

/**
 * ZIP downloads of several files and folders. The service resolves and checks the selection (rights, released content
 * only, its limits `archives.*`, paths, collisions, Unicode) and streams the ZIP from the store; the host answers a
 * download URL of its own ({@see DriveArchiveContentToken} below `transfer.contentUrlPrefix`, the route of
 * `CloudDriveContentControllerTrait`), and every fetch of it asks the service for a fresh delivery (E6) and streams it
 * or hands it to nginx, exactly like a single file ({@see DriveContentStreamsService::createDeliveryResponse()}).
 *
 * - {@see prepareNodeArchive()}: files and folders of one of the drive's own spaces, under the current context (E5);
 * - {@see prepareBlobArchive()}: released blobs of a connected drive's space with the host's paths, as SYSTEM after
 *   the host checked the connection (K18; `ExternalDriveAdminService::prepareArchive()`).
 */
class DriveArchivesService extends Service
{
    use DriveServiceCallsTrait;

    /** @var string The SYSTEM job of a connected drive's archive (K18 and its deliveries) */
    public const string EXTERNAL_ARCHIVE_JOB = 'external-archive';

    /**
     * E5: files and folders of a space as one ZIP (folders with their whole subtree) under the current context; the
     * answer carries the host's download URL
     *
     * @param int[] $driveNodeIds
     * @throws Exception the service's refusal (400 `ARCHIVE_LIMIT_EXCEEDED`, `ARCHIVE_EMPTY`; 404 the space)
     */
    public function prepareNodeArchive(int $driveSpaceId, array $driveNodeIds, ?string $fileName = null, bool $includeSystem = false): DriveArchive
    {
        $driveServiceResponse = $this->getDriveServiceClient()->requestJson('POST', '/spaces/' . $driveSpaceId . '/archives', [], [
            'driveNodeIds' => array_values(array_map('intval', $driveNodeIds)),
            'fileName' => $fileName,
            'includeSystem' => $includeSystem ? true : null,
        ]);
        $driveArchive = static::buildArchive($driveServiceResponse);
        $driveArchive->downloadUrl = $this->mintDownloadUrl($driveArchive, $driveSpaceId, false);
        return $driveArchive;
    }

    /**
     * K18 (SYSTEM): released blobs of a space with their paths inside the ZIP, and the items the host left out itself.
     * Only for a caller that checked the reach of the space (a connected drive: `ExternalDriveAdminService`).
     *
     * @throws Exception
     */
    public function prepareBlobArchive(int $driveSpaceId, DriveArchiveBlobEntries $driveArchiveBlobEntries, DriveArchiveSkippedItems $skippedItems, ?string $fileName = null): DriveArchive
    {
        $entries = [];
        foreach ($driveArchiveBlobEntries->getElements() as $driveArchiveBlobEntry) {
            $entries[] = ['driveBlobId' => $driveArchiveBlobEntry->driveBlobId, 'path' => $driveArchiveBlobEntry->path];
        }
        $skippedRows = [];
        foreach ($skippedItems->getElements() as $driveArchiveSkippedItem) {
            $skippedRows[] = ['path' => $driveArchiveSkippedItem->path, 'reasonCode' => $driveArchiveSkippedItem->reasonCode, 'reason' => $driveArchiveSkippedItem->reason];
        }
        $driveServiceResponse = $this->getDriveServiceClient()->requestJson('POST', '/system/spaces/' . $driveSpaceId . '/archives', [], [
            'entries' => $entries,
            'skippedItems' => $skippedRows,
            'fileName' => $fileName,
        ], null, DriveCallContext::forSystem(self::EXTERNAL_ARCHIVE_JOB));
        $driveArchive = static::buildArchive($driveServiceResponse);
        $driveArchive->downloadUrl = $this->mintDownloadUrl($driveArchive, $driveSpaceId, true);
        return $driveArchive;
    }

    /**
     * The service's byte path of a download URL's archive (E6, 60 s): in the token account's context as it is now (the
     * service checks host and principal), or for a connected drive's archive after the account's reach of the drive
     *
     * @throws ForbiddenException
     * @throws InternalErrorException
     * @throws Exception
     */
    public function requestDelivery(DriveArchiveContentToken $driveArchiveContentToken): string
    {
        if ($driveArchiveContentToken->isExternal) {
            if ($driveArchiveContentToken->accountId === null) {
                throw new ForbiddenException('This download link names no account.');
            }
            $this->getExternalDriveAdminService()->requireArchiveReach($driveArchiveContentToken->driveSpaceId, $driveArchiveContentToken->accountId);
            $driveCallContext = DriveCallContext::forSystem(self::EXTERNAL_ARCHIVE_JOB);
        } else {
            $driveContentToken = new DriveContentToken();
            $driveContentToken->accountId = $driveArchiveContentToken->accountId;
            $driveContentToken->audience = $driveArchiveContentToken->audience;
            $driveContentToken->onBehalfOfAccountId = $driveArchiveContentToken->onBehalfOfAccountId;
            $driveContentToken->actingAccountId = $driveArchiveContentToken->actingAccountId;
            $driveCallContext = $this->getDriveContentStreamsService()->buildCallContextOfContentToken($driveContentToken);
        }
        $driveServiceResponse = $this->getDriveServiceClient()->requestJson('POST', '/archives/' . $driveArchiveContentToken->driveArchiveId . '/deliveries', [], null, null, $driveCallContext);
        $deliveryUrl = $driveServiceResponse->get('url');
        if (!is_string($deliveryUrl) || $deliveryUrl === '') {
            throw new InternalErrorException('The drive service answered no archive delivery.');
        }
        return $deliveryUrl;
    }

    /**
     * The host's download URL of a prepared archive for the signed-in account and the current audience, valid as long
     * as the archive
     */
    public function mintDownloadUrl(DriveArchive $driveArchive, int $driveSpaceId, bool $isExternal): string
    {
        $driveContentTokensService = $this->getDriveContentTokensService();
        $driveCallContextsService = $this->getDriveCallContextsService();
        $driveArchiveContentToken = new DriveArchiveContentToken();
        $driveArchiveContentToken->driveArchiveId = $driveArchive->driveArchiveId;
        $driveArchiveContentToken->driveSpaceId = $driveSpaceId;
        $driveArchiveContentToken->isExternal = $isExternal;
        $authAccount = AuthService::instance()->getAccount();
        $driveArchiveContentToken->accountId = $authAccount !== null && isset($authAccount->id) ? (int)$authAccount->id : null;
        $driveArchiveContentToken->audience = $driveCallContextsService->getCurrentAudience();
        $driveArchiveContentToken->onBehalfOfAccountId = DriveCallContext::accountIdOfPrincipalKey($driveCallContextsService->findOnBehalfOfPrincipalKey());
        $actingAccountId = DriveCallContext::accountIdOfPrincipalKey($driveCallContextsService->findActingPrincipalKey());
        $driveArchiveContentToken->actingAccountId = $actingAccountId !== null && $actingAccountId !== $driveArchiveContentToken->accountId ? $actingAccountId : null;
        $driveArchiveContentToken->expiresAt = $driveArchive->expiresAt?->getTimestamp() ?? (time() + $driveContentTokensService->getTokenLifetimeSeconds());
        return $driveContentTokensService->buildContentUrl($driveContentTokensService->createArchiveToken($driveArchiveContentToken));
    }

    /** The archive of E5 / K18's answer */
    public static function buildArchive(DriveServiceResponse $driveServiceResponse): DriveArchive
    {
        $driveArchive = new DriveArchive();
        $driveArchive->driveArchiveId = (int)$driveServiceResponse->get('driveArchiveId');
        $driveArchive->fileName = (string)$driveServiceResponse->get('fileName');
        $driveArchive->fileCount = (int)$driveServiceResponse->get('fileCount');
        $driveArchive->folderCount = (int)$driveServiceResponse->get('folderCount');
        $driveArchive->totalBytes = (int)$driveServiceResponse->get('totalBytes');
        $expiresAt = $driveServiceResponse->get('expiresAt');
        $driveArchive->expiresAt = is_string($expiresAt) && $expiresAt !== '' ? DateTime::fromString($expiresAt) : null;
        $skippedItems = $driveServiceResponse->hydrate('skippedItems', DriveArchiveSkippedItems::class);
        $driveArchive->skippedItems = $skippedItems instanceof DriveArchiveSkippedItems ? $skippedItems : new DriveArchiveSkippedItems();
        return $driveArchive;
    }

    protected function getDriveContentTokensService(): DriveContentTokensService
    {
        /** @var DriveContentTokensService $driveContentTokensService */
        $driveContentTokensService = DDDService::instance()->getService(DriveContentTokensService::class);
        return $driveContentTokensService;
    }

    protected function getDriveContentStreamsService(): DriveContentStreamsService
    {
        /** @var DriveContentStreamsService $driveContentStreamsService */
        $driveContentStreamsService = DDDService::instance()->getService(DriveContentStreamsService::class);
        return $driveContentStreamsService;
    }

    protected function getExternalDriveAdminService(): ExternalDriveAdminService
    {
        /** @var ExternalDriveAdminService $externalDriveAdminService */
        $externalDriveAdminService = DDDService::instance()->getService(ExternalDriveAdminService::class);
        return $externalDriveAdminService;
    }
}
