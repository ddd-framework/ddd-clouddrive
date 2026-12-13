<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services;

use DDD\Domain\CloudDrive\Entities\Content\DriveContentGrant;
use DDD\Domain\CloudDrive\Entities\Content\DriveFileCards;
use DDD\Domain\CloudDrive\Entities\Content\DriveRestoreGrant;
use DDD\Domain\CloudDrive\Entities\Content\DriveRestoreGrants;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceNotFoundException;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceProtocolException;
use DDD\Domain\CloudDrive\Entities\Content\DriveServiceDelivery;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Renditions\DriveOfficeRendition;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileVersion;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveWorkingCopy;
use DDD\Domain\CloudDrive\Services\Content\DriveHostUrlsService;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceCallsTrait;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\Exception;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceClient;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;
use DDD\Infrastructure\Untrusted\UntrustedContentHeaders;

/**
 * Content of the drive service for readers, seen from the host: the service checks a read (rights, scan state,
 * variant) and answers the facts of a grant with `url` empty (E1, E2, C16); the host mints its own content URL
 * ({@see DriveHostUrlsService}: a signed token of the host, checked again on
 * every fetch). The bytes of a fetch come through a delivery of the service (E3, 60 s, bound to this host), which the
 * host streams or hands to its nginx. A working copy's restore grant (I14) carries the service's byte path and a
 * working-copy token for the runner, never a browser's URL.
 */
class DriveContentGrantsService extends Service
{
    use DriveServiceCallsTrait;

    /** I14B: the most blobs one call grants (the service's maximum) */
    public const int MAX_RESTORE_GRANTS_PER_CALL = 1000;

    /** True once the service answered I14B as an unknown route (a release before it): I14 per blob from then on */
    protected bool $isRestoreGrantsBatchMissing = false;

    public const string SVG_CONTENT_TYPE = 'image/svg+xml';

    public const string PDF_CONTENT_TYPE = 'application/pdf';

    /** The type a text is served inline as: never its own (a `text/markdown` or `text/csv` some browsers would download or render) */
    public const string TEXT_INLINE_CONTENT_TYPE = 'text/plain; charset=utf-8';

    /** @var string[] Plain texts a reader may open inline, served as {@see TEXT_INLINE_CONTENT_TYPE} */
    public const array TEXT_INLINE_SOURCE_CONTENT_TYPES = [
        'text/plain',
        'text/markdown',
        'text/x-markdown',
        'text/csv',
        'text/tab-separated-values',
        'text/x-log',
        'text/yaml',
        'text/x-yaml',
        'application/yaml',
        'application/x-yaml',
        'application/json',
        'application/x-ndjson',
    ];

    /** @var int At most this many references per C16 call */
    public const int MAX_FILE_CARDS = 100;

    /**
     * A grant of a file's released version (E1; the current one when no version is given), with the host's content
     * URL. The service refuses (403/404) what the caller may not read or what is not released.
     *
     * @throws Exception
     */
    public function createContentGrant(DriveNode|int $driveNode, string $purpose = DriveContentGrant::PURPOSE_DOWNLOAD, DriveFileVersion|int|null $driveFileVersion = null): DriveContentGrant
    {
        $driveContentGrant = $this->findContentGrant($driveNode, $purpose, $driveFileVersion);
        $this->getDriveHostUrlsService()->applyToGrant($driveContentGrant);
        return $driveContentGrant;
    }

    /**
     * The facts of a grant as the service answers them (E1): `url` empty, `driveNodeId` and `driveFileVersionId` set
     *
     * @throws Exception
     */
    public function findContentGrant(DriveNode|int $driveNode, string $purpose = DriveContentGrant::PURPOSE_DOWNLOAD, DriveFileVersion|int|null $driveFileVersion = null): DriveContentGrant
    {
        $query = ['purpose' => $purpose];
        $driveFileVersionId = static::idOfVersion($driveFileVersion);
        if ($driveFileVersionId !== null) {
            $query['versionId'] = $driveFileVersionId;
        }
        $driveContentGrant = $this->readFromService('GET', '/nodes/' . static::idOfNode($driveNode) . '/content', $query)->hydrate('grant', DriveContentGrant::class);
        if (!$driveContentGrant instanceof DriveContentGrant) {
            throw new BadRequestException('The drive service answered no grant.');
        }
        $driveContentGrant->driveNodeId ??= static::idOfNode($driveNode);
        $driveContentGrant->driveFileVersionId ??= $driveFileVersionId;
        return $driveContentGrant;
    }

    /**
     * 0.9's host content URL of a version the service checked just now (0 = the current released one): minted by
     * {@see DriveHostUrlsService::mintContentUrl()}, the one place a content URL is made
     */
    public function createContentUrlOfCheckedVersion(int $driveNodeId, int $driveFileVersionId, string $purpose): string
    {
        return $this->getDriveHostUrlsService()->mintContentUrl($driveNodeId, $driveFileVersionId, $purpose);
    }

    /**
     * The PDF rendition of an Office file (E2): READY (with the host's URL of purpose RENDITION), PENDING (the first
     * call starts it) or FAILED with its reason
     *
     * @throws Exception
     */
    public function findRendition(DriveNode|int $driveNode, DriveFileVersion|int|null $driveFileVersion = null): DriveOfficeRendition
    {
        $query = [];
        $driveFileVersionId = static::idOfVersion($driveFileVersion);
        if ($driveFileVersionId !== null) {
            $query['versionId'] = $driveFileVersionId;
        }
        $driveOfficeRendition = $this->readFromService('GET', '/nodes/' . static::idOfNode($driveNode) . '/rendition', $query)->hydrateBody(DriveOfficeRendition::class);
        $driveContentGrant = $driveOfficeRendition->grant ?? null;
        if ($driveOfficeRendition->state === DriveOfficeRendition::STATE_READY && $driveContentGrant instanceof DriveContentGrant) {
            $driveContentGrant->purpose = DriveContentGrant::PURPOSE_RENDITION;
            $driveContentGrant->driveNodeId ??= static::idOfNode($driveNode);
            $driveContentGrant->driveFileVersionId ??= $driveFileVersionId;
            $this->getDriveHostUrlsService()->applyToGrant($driveContentGrant);
        }
        return $driveOfficeRendition;
    }

    /**
     * E3: the service's delivery of a version for one fetch of the host (the checks of E1 under the current
     * context, 60 s, bound to this host): its internal byte path, streamed with the credential or handed to nginx
     *
     * @throws Exception
     */
    public function requestDelivery(DriveNode|int $driveNode, string $purpose = DriveContentGrant::PURPOSE_DOWNLOAD, DriveFileVersion|int|null $driveFileVersion = null): DriveServiceDelivery
    {
        $body = ['driveNodeId' => static::idOfNode($driveNode), 'purpose' => $purpose];
        $driveFileVersionId = static::idOfVersion($driveFileVersion);
        if ($driveFileVersionId !== null) {
            $body['versionId'] = $driveFileVersionId;
        }
        return $this->readFromService('POST', '/deliveries', [], $body)->hydrateBody(DriveServiceDelivery::class);
    }

    /**
     * File cards for references (`drive/<id>`, C16): the service's facts under the viewer's rights (a reference the
     * viewer may not read is left out), with the host's URLs (download, inline, thumbnail for an inline picture) and
     * the host's admin link
     *
     * @param string[] $references
     * @throws Exception
     */
    public function findFileCards(array $references): DriveFileCards
    {
        $references = array_slice(array_values(array_unique(array_map('strval', $references))), 0, self::MAX_FILE_CARDS);
        if ($references === []) {
            return new DriveFileCards();
        }
        $driveFileCards = $this->readFromService('POST', '/cards', [], ['references' => $references])->hydrate('cards', DriveFileCards::class)
            ?? new DriveFileCards();
        $this->getDriveHostUrlsService()->applyToFileCards($driveFileCards);
        return $driveFileCards;
    }

    /**
     * I14: the grant a working copy's runner restores a blob of its space with (write right): the service's byte path
     * (I17) and a working-copy token, never a browser's URL. A blob the scan blocked is never restored (404).
     *
     * @throws Exception
     */
    public function createWorkspaceRestoreGrant(DriveWorkingCopy|int $driveWorkingCopy, int $driveBlobId, string $fileName): DriveRestoreGrant
    {
        $driveWorkingCopyId = $driveWorkingCopy instanceof DriveWorkingCopy ? (int)$driveWorkingCopy->id : $driveWorkingCopy;
        $driveRestoreGrant = $this->readFromService('POST', '/workingCopies/' . $driveWorkingCopyId . '/restoreGrants', [], ['driveBlobId' => $driveBlobId, 'fileName' => $fileName])
            ->hydrate('grant', DriveRestoreGrant::class);
        if (!$driveRestoreGrant instanceof DriveRestoreGrant) {
            throw new BadRequestException('The drive service answered no restore grant.');
        }
        // the service answers the I19 path; the runner gets the absolute URL of the service
        /** @var DriveServiceClient $driveServiceClient */
        $driveServiceClient = DDDService::instance()->getService(DriveServiceClient::class);
        $driveRestoreGrant->url = (string)$driveServiceClient->buildRunnerUrl($driveRestoreGrant->url);
        return $driveRestoreGrant;
    }

    /**
     * I14B: the restore grants of several blobs of a working copy in one call (at most
     * {@see MAX_RESTORE_GRANTS_PER_CALL} per call; more are sent in several calls). A blob the service refuses gets no
     * grant ({@see DriveRestoreGrants::findByDriveBlobId()} answers null). Against a service without I14B (before
     * ddd-clouddrive-server 3.4) each blob is granted by I14, one call per blob, and the process remembers that.
     *
     * @param int[] $driveBlobIds
     * @throws Exception
     */
    public function createWorkspaceRestoreGrants(DriveWorkingCopy|int $driveWorkingCopy, array $driveBlobIds): DriveRestoreGrants
    {
        $driveWorkingCopyId = $driveWorkingCopy instanceof DriveWorkingCopy ? (int)$driveWorkingCopy->id : $driveWorkingCopy;
        $driveBlobIds = array_values(array_unique(array_filter(array_map('intval', $driveBlobIds), static fn(int $driveBlobId): bool => $driveBlobId > 0)));
        $driveRestoreGrants = new DriveRestoreGrants();
        /** @var DriveServiceClient $driveServiceClient */
        $driveServiceClient = DDDService::instance()->getService(DriveServiceClient::class);
        foreach (array_chunk($driveBlobIds, static::MAX_RESTORE_GRANTS_PER_CALL) as $driveBlobIdChunk) {
            $chunkGrants = null;
            if (!$this->isRestoreGrantsBatchMissing) {
                try {
                    $chunkGrants = $this->readFromService('POST', '/workingCopies/' . $driveWorkingCopyId . '/restoreGrants/batch', [], ['driveBlobIds' => $driveBlobIdChunk])
                        ->hydrate('grants', DriveRestoreGrants::class);
                } catch (DriveServiceProtocolException $driveServiceProtocolException) {
                    if (!in_array($driveServiceProtocolException->reasonCode, [DriveServiceProtocolException::REASON_ROUTE_NOT_FOUND, DriveServiceProtocolException::REASON_METHOD_NOT_ALLOWED], true)) {
                        throw $driveServiceProtocolException;
                    }
                    $this->isRestoreGrantsBatchMissing = true;
                }
            }
            if ($chunkGrants === null && $this->isRestoreGrantsBatchMissing) {
                $chunkGrants = new DriveRestoreGrants();
                foreach ($driveBlobIdChunk as $driveBlobId) {
                    try {
                        $driveRestoreGrant = $this->createWorkspaceRestoreGrant($driveWorkingCopyId, $driveBlobId, '');
                        $chunkGrants->add($driveRestoreGrant);
                    } catch (DriveServiceNotFoundException) {
                        // not restorable: no grant
                    }
                }
                foreach ($chunkGrants->getElements() as $driveRestoreGrant) {
                    $driveRestoreGrants->add($driveRestoreGrant);
                }
                continue;
            }
            foreach (($chunkGrants?->getElements() ?? []) as $driveRestoreGrant) {
                // the service answers the I19 path; the runner gets the absolute URL of the service
                $driveRestoreGrant->url = (string)$driveServiceClient->buildRunnerUrl($driveRestoreGrant->url);
                $driveRestoreGrants->add($driveRestoreGrant);
            }
        }
        return $driveRestoreGrants;
    }

    /**
     * The type a stored type is served inline as: an inline-safe picture, a PDF, or plain text (as
     * `text/plain; charset=utf-8`); null for every other type. For a host's own route that serves bytes it read.
     */
    public function resolveInlineContentType(?string $contentType): ?string
    {
        $normalizedContentType = UntrustedContentHeaders::normalizeContentType($contentType);
        if (UntrustedContentHeaders::isInlineContentType($normalizedContentType)) {
            return $normalizedContentType;
        }
        if ($normalizedContentType === self::PDF_CONTENT_TYPE) {
            return self::PDF_CONTENT_TYPE;
        }
        if (in_array($normalizedContentType, self::TEXT_INLINE_SOURCE_CONTENT_TYPES, true)) {
            return self::TEXT_INLINE_CONTENT_TYPE;
        }
        return null;
    }

    /** The node id of a reference `drive/<id>`; null for any other */
    public static function findNodeIdOfReference(?string $reference): ?int
    {
        return preg_match('#^drive/(\d+)$#', (string)$reference, $referenceMatches) === 1 ? (int)$referenceMatches[1] : null;
    }

    public static function idOfNode(DriveNode|int $driveNode): int
    {
        return $driveNode instanceof DriveNode ? (int)$driveNode->id : $driveNode;
    }

    public static function idOfVersion(DriveFileVersion|int|null $driveFileVersion): ?int
    {
        return $driveFileVersion instanceof DriveFileVersion ? (int)$driveFileVersion->id : $driveFileVersion;
    }

    protected function getDriveHostUrlsService(): DriveHostUrlsService
    {
        /** @var DriveHostUrlsService $driveHostUrlsService */
        $driveHostUrlsService = DDDService::instance()->getService(DriveHostUrlsService::class);
        return $driveHostUrlsService;
    }
}
