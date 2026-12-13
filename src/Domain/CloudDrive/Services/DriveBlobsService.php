<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services;

use DDD\Domain\Base\Services\EntitiesService;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\Content\DriveServiceDelivery;
use DDD\Domain\CloudDrive\Entities\Contexts\DriveCallContext;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Renditions\DriveOfficeRendition;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\Uploads\DriveUploadRequest;
use DDD\Domain\CloudDrive\Entities\Uploads\DriveUploadReservation;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileWriteFields;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileWriteResult;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceBadRequestException;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceNotFoundException;
use DDD\Domain\CloudDrive\Entities\Uploads\DriveUploadPartRange;
use DDD\Domain\CloudDrive\Entities\Uploads\DriveUploadPartRanges;
use DDD\Domain\CloudDrive\Repo\Remote\Blobs\RemoteDriveBlob;
use DDD\Domain\CloudDrive\Repo\Remote\Blobs\RemoteDriveBlobs;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceCallsTrait;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceClient;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceResponse;
use DDD\Infrastructure\Base\DateTime\DateTime;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\Exception;
use DDD\Infrastructure\ObjectStorage\ObjectStorageUploadedPart;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Untrusted\RasterImageDecoder;
use DDD\Infrastructure\Untrusted\UntrustedContentHeaders;
use finfo;
use Symfony\Contracts\HttpClient\ResponseInterface;
use DDD\Domain\Base\Repo\DB\Doctrine\Scopes\ScopeBoundServiceStateInterface;
use DDD\Symfony\Messenger\WorkerStateResetterInterface;

/**
 * The bytes of a space in the drive service, seen from the host: reserving an upload (F1, K9 for an EXTERNAL space),
 * resuming it (F2, K17), streaming its bytes to the service's byte routes with the upload token (F3, F4), cancelling
 * it (F8), completing a staged blob of a working copy (I18), a released blob by its hash (F6), a server copy Drive →
 * Drive (F7) and the SYSTEM blob routes of connected drives (K10–K17). No client touches the bucket: there is no object
 * store here (contract D1, E8). Scan, ingest, type policies and renditions run in the service.
 *
 * The upload token of a reservation is the host's: it is kept per process for the blob, so a host route that streams
 * a browser's PUT finds it; else a fresh one is asked for (F2 under the caller's context, which checks WRITE again).
 *
 * @method RemoteDriveBlob getEntityRepoClassInstance()
 * @method RemoteDriveBlobs getEntitySetRepoClassInstance()
 */
class DriveBlobsService extends EntitiesService implements ScopeBoundServiceStateInterface, WorkerStateResetterInterface
{
    use DriveServiceCallsTrait;

    public const DEFAULT_ENTITY_CLASS = DriveBlob::class;

    public const int MAX_PARTS = 10000;
    public const int MIN_PART_BYTES = 5 * 1024 * 1024;

    /** @var string The SYSTEM job of the routes of EXTERNAL spaces and blobs (K9–K17) */
    public const string SYSTEM_JOB = 'drive-blobs';

    /** @var string What libmagic answers for empty content */
    public const string EMPTY_CONTENT_TYPE = 'application/x-empty';

    /** @var string[] Text subtypes by extension, used only when the bytes are plain text */
    public const array TEXT_CONTENT_TYPES_BY_EXTENSION = [
        'md' => 'text/markdown',
        'markdown' => 'text/markdown',
        'txt' => 'text/plain',
        'log' => 'text/plain',
        'csv' => 'text/csv',
        'tsv' => 'text/tab-separated-values',
        'json' => 'application/json',
        'ndjson' => 'application/x-ndjson',
        'jsonl' => 'application/x-ndjson',
        'yaml' => 'application/yaml',
        'yml' => 'application/yaml',
    ];

    /** @var string[] What libmagic answers for a ZIP container whose office format it does not name */
    public const array ZIP_CONTENT_TYPES = ['application/zip', 'application/x-zip-compressed', 'application/octet-stream+zip'];

    /** @var string[] Office and ODF types by extension, used only when the bytes are a ZIP container */
    public const array CONTAINER_CONTENT_TYPES_BY_EXTENSION = [
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'odt' => 'application/vnd.oasis.opendocument.text',
        'ods' => 'application/vnd.oasis.opendocument.spreadsheet',
        'odp' => 'application/vnd.oasis.opendocument.presentation',
    ];

    /** @var DriveUploadReservation[] Reservations with an upload token, by blob id (this process only) */
    protected array $reservationsByBlobId = [];

    /**
     * K10 (SYSTEM only): one blob with its state; null when it does not exist. Read through its remote repository
     * ({@see RemoteDriveBlob}): Core's `find()` expects a database repository. Outside a SYSTEM context the call runs as
     * SYSTEM (job `drive-blobs`, {@see self::runSystemRoute()}): a caller that needs a blob already holds a reference
     * the service checked.
     */
    public function find(string|int|null $entityId, bool $useEntityRegistrCache = true): ?DriveBlob
    {
        if ($entityId === null || $entityId === '') {
            return null;
        }
        $driveBlob = $this->runSystemRoute((new RemoteDriveBlob())->find(...), $entityId, $useEntityRegistrCache);
        return $driveBlob instanceof DriveBlob ? $driveBlob : null;
    }

    /**
     * Reserves an upload into a space (F1; K9 as SYSTEM for an EXTERNAL space): the service checks the largest file,
     * the type rules and the quota and answers how the host sends the bytes. Known content (same SHA-256 released in
     * the space) needs no upload (`isContentKnown`).
     *
     * @throws Exception
     */
    public function reserveUpload(DriveSpace $driveSpace, DriveUploadRequest $driveUploadRequest): DriveUploadReservation
    {
        $body = DriveServiceClient::removeNullValues([
            'sizeBytes' => $driveUploadRequest->sizeBytes,
            'contentType' => $driveUploadRequest->contentType,
            'contentMd5' => $driveUploadRequest->contentMd5,
            'sha256' => $driveUploadRequest->sha256,
            'fileName' => $driveUploadRequest->fileName,
            'idempotencyKey' => $driveUploadRequest->idempotencyKey,
        ]);
        $driveServiceResponse = $driveSpace->isExternal()
            ? $this->runSystemRoute($this->writeToService(...), 'POST', '/system/spaces/' . (int)$driveSpace->id . '/blobs', $body)
            : $this->writeToService('POST', '/spaces/' . (int)$driveSpace->id . '/uploads', $body);
        return $this->rememberReservation($this->hydrateReservation($driveServiceResponse));
    }

    /**
     * The state of a running upload to resume it, with a fresh upload token (F2 under the caller's context, which
     * checks WRITE on the blob's space; a blob of an EXTERNAL space through K17 as SYSTEM)
     *
     * @param int[]|null $partNumbers the parts the caller wants to send; null = all
     * @throws Exception
     */
    public function findUploadParts(int $driveBlobId, ?array $partNumbers = null): DriveUploadReservation
    {
        $body = ['partNumbers' => array_values(array_map('intval', $partNumbers ?? []))];
        try {
            $driveServiceResponse = $this->getDriveServiceClient()->requestJson('POST', '/uploads/' . $driveBlobId . '/parts', [], $body);
        } catch (DriveServiceBadRequestException $driveServiceBadRequestException) {
            if ($driveServiceBadRequestException->reasonCode !== 'EXTERNAL_SPACE_BLOB') {
                throw $driveServiceBadRequestException;
            }
            $driveServiceResponse = $this->runSystemRoute($this->getDriveServiceClient()->requestJson(...), 'POST', '/system/blobs/' . $driveBlobId . '/parts', [], $body);
        }
        return $this->rememberReservation($this->hydrateReservation($driveServiceResponse));
    }

    /**
     * 0.9's name of {@see self::findUploadParts()}
     *
     * @param int[]|null $partNumbers
     * @throws Exception
     */
    public function buildReservation(DriveBlob|int $driveBlob, ?array $partNumbers = null): DriveUploadReservation
    {
        return $this->findUploadParts(static::idOfBlob($driveBlob), $partNumbers);
    }

    /**
     * Streams the whole content of a reservation to F3 with its upload token (a single PUT; on a blob reserved for
     * parts the service aborts the multipart upload first). Answers the ETag the service reports.
     *
     * @param string|resource|iterable<string> $content
     * @throws Exception
     */
    public function sendUploadBytes(DriveUploadReservation $driveUploadReservation, mixed $content, ?int $contentLength = null, ?string $contentMd5 = null): ?string
    {
        $path = $driveUploadReservation->uploadUrl ?? (DriveServiceClient::CONTENT_PREFIX . '/uploads/content');
        $driveServiceResponse = $this->getDriveServiceClient()->sendBytes('PUT', $path, $content, static::requireUploadToken($driveUploadReservation), $contentLength, static::buildMd5Headers($contentMd5));
        $etag = $driveServiceResponse->get('etag');
        return is_string($etag) ? $etag : null;
    }

    /**
     * Streams one part of a multipart reservation to F4 with its upload token; answers the part's ETag
     *
     * @param string|resource|iterable<string> $content
     * @throws Exception
     */
    public function sendUploadPart(DriveUploadReservation $driveUploadReservation, int $partNumber, mixed $content, ?int $contentLength = null, ?string $contentMd5 = null): ?string
    {
        if ($partNumber < 1 || ($driveUploadReservation->partCount > 0 && $partNumber > $driveUploadReservation->partCount)) {
            throw new BadRequestException(sprintf('Part %d is outside the upload\'s %d parts.', $partNumber, $driveUploadReservation->partCount));
        }
        $prefix = $driveUploadReservation->partUploadUrlPrefix ?? (DriveServiceClient::CONTENT_PREFIX . '/uploads/parts');
        $driveServiceResponse = $this->getDriveServiceClient()->sendBytes('PUT', rtrim($prefix, '/') . '/' . $partNumber, $content, static::requireUploadToken($driveUploadReservation), $contentLength, static::buildMd5Headers($contentMd5));
        $etag = $driveServiceResponse->get('etag');
        return is_string($etag) ? $etag : null;
    }

    /**
     * Sends bytes the host holds in memory for a reservation: in one PUT, or in its parts (those the service does not
     * hold yet). Nothing to send when the content is known.
     *
     * @throws Exception
     */
    public function sendContent(DriveUploadReservation $driveUploadReservation, string $content): void
    {
        if ($driveUploadReservation->isContentKnown) {
            return;
        }
        if (!$driveUploadReservation->isMultipart) {
            $this->sendUploadBytes($driveUploadReservation, $content, strlen($content), base64_encode(md5($content, true)));
            return;
        }
        $partSizeBytes = max(1, $driveUploadReservation->partSizeBytes);
        foreach (static::buildPartRanges(strlen($content), $partSizeBytes)->getElements() as $driveUploadPartRange) {
            if (in_array($driveUploadPartRange->partNumber, $driveUploadReservation->uploadedPartNumbers, true)) {
                continue;
            }
            $partContent = substr($content, $driveUploadPartRange->offset, $driveUploadPartRange->length);
            $this->sendUploadPart($driveUploadReservation, $driveUploadPartRange->partNumber, $partContent, $driveUploadPartRange->length, base64_encode(md5($partContent, true)));
        }
    }

    /**
     * The parts of `$sizeBytes` in parts of `$partSizeBytes`, in part number order (from 1), each with its byte range
     */
    public static function buildPartRanges(int $sizeBytes, int $partSizeBytes): DriveUploadPartRanges
    {
        $partSizeBytes = max(1, $partSizeBytes);
        $driveUploadPartRanges = new DriveUploadPartRanges();
        $partCount = max(1, (int)ceil($sizeBytes / $partSizeBytes));
        for ($partNumber = 1; $partNumber <= $partCount; $partNumber++) {
            $offset = ($partNumber - 1) * $partSizeBytes;
            $driveUploadPartRange = DriveUploadPartRange::create($partNumber, $offset, max(0, min($partSizeBytes, $sizeBytes - $offset)));
            $driveUploadPartRanges->add($driveUploadPartRange);
        }
        return $driveUploadPartRanges;
    }

    /**
     * A host route streams a browser's whole upload: the reservation of the blob (kept from F1, else a
     * fresh one from F2 under the caller's context), then F3
     *
     * @param resource|string|iterable<string> $stream
     * @throws Exception
     */
    public function writeUploadContent(DriveBlob|int $driveBlob, mixed $stream, int $contentLength): void
    {
        $this->sendUploadBytes($this->findReservationOfBlob(static::idOfBlob($driveBlob)), $stream, $contentLength);
    }

    /**
     * A host route streams one part of a browser's upload (F4); answers the part as 0.9 did
     *
     * @param resource|string|iterable<string> $stream
     * @throws Exception
     */
    public function writeUploadPart(DriveBlob|int $driveBlob, int $partNumber, mixed $stream, int $contentLength, ?string $contentMd5 = null): ObjectStorageUploadedPart
    {
        $etag = $this->sendUploadPart($this->findReservationOfBlob(static::idOfBlob($driveBlob)), $partNumber, $stream, $contentLength, $contentMd5);
        $objectStorageUploadedPart = new ObjectStorageUploadedPart();
        $objectStorageUploadedPart->partNumber = $partNumber;
        $objectStorageUploadedPart->etag = (string)$etag;
        $objectStorageUploadedPart->size = $contentLength;
        return $objectStorageUploadedPart;
    }

    /**
     * The reservation of a blob with a valid upload token: the one this process holds, else a fresh one (F2)
     *
     * @throws Exception
     */
    public function findReservationOfBlob(int $driveBlobId): DriveUploadReservation
    {
        $driveUploadReservation = $this->reservationsByBlobId[$driveBlobId] ?? null;
        $expiresAt = $driveUploadReservation?->uploadUrlExpiresAt;
        if ($driveUploadReservation !== null && ($expiresAt === null || $expiresAt->getTimestamp() > time() + 60)) {
            return $driveUploadReservation;
        }
        return $this->findUploadParts($driveBlobId);
    }

    /**
     * Completes a blob. STAGED (a working copy's blob): I18 with the working-copy token of its staged upload; the
     * answer is the blob. Any other state: the completion of a drive upload is part of its write (F5,
     * {@see DriveVersionsService::writeFile()}) and of the ingest of an EXTERNAL blob (K11, {@see self::ingestBlob()}),
     * so the blob is answered as given.
     *
     * @param array<int, string>|null $partEtags partNumber → ETag of a multipart staged upload (optional: the service lists the parts)
     * @throws Exception
     */
    public function completeUpload(DriveBlob|int $driveBlob, string $nextState = DriveBlob::STATE_PENDING, ?string $workingCopyToken = null, ?array $partEtags = null): DriveBlob
    {
        if ($nextState !== DriveBlob::STATE_STAGED) {
            return $driveBlob instanceof DriveBlob ? $driveBlob : ($this->find($driveBlob) ?? throw new BadRequestException(sprintf('Blob %d not found.', $driveBlob)));
        }
        if ($workingCopyToken === null || $workingCopyToken === '') {
            throw new BadRequestException('A staged blob is completed with the working-copy token of its staged upload.');
        }
        return $this->completeStagedBlob(static::idOfBlob($driveBlob), $workingCopyToken, $partEtags);
    }

    /**
     * I18: completes a staged blob of a working copy with the working-copy token (repeatable)
     *
     * @param array<int, string>|null $partEtags
     * @throws Exception
     */
    public function completeStagedBlob(int $driveBlobId, string $workingCopyToken, ?array $partEtags = null): DriveBlob
    {
        $parts = null;
        foreach ($partEtags ?? [] as $partNumber => $etag) {
            $parts[] = ['partNumber' => (int)$partNumber, 'etag' => (string)$etag];
        }
        $driveServiceResponse = $this->getDriveServiceClient()->sendBytes(
            'POST',
            DriveServiceClient::CONTENT_PREFIX . '/workingCopies/blobs/' . $driveBlobId . '/complete',
            (string)json_encode($parts !== null ? ['parts' => $parts] : new \stdClass()),
            $workingCopyToken,
            null,
            ['Content-Type' => 'application/json']
        );
        return static::requireBlobOfAnswer($driveServiceResponse);
    }

    /**
     * K11 (SYSTEM): completes an upload of an EXTERNAL space's blob and runs its scan and the type rules of the space
     * inside the call (at most `$scanWaitSeconds`); answers the blob in its new state
     *
     * @throws Exception
     */
    public function ingestBlob(DriveBlob|int $driveBlob, ?string $fileName = null, ?int $scanWaitSeconds = null): DriveBlob
    {
        $body = DriveServiceClient::removeNullValues(['fileName' => $fileName, 'scanWaitSeconds' => $scanWaitSeconds]);
        $driveServiceResponse = $this->runSystemRoute($this->writeToService(...), 'POST', '/system/blobs/' . static::idOfBlob($driveBlob) . '/ingest', $body);
        return static::requireBlobOfAnswer($driveServiceResponse);
    }

    /**
     * F8: gives up an UPLOADING blob (FAILED, its reserved bytes back at once); answers the bytes given back
     *
     * @throws Exception
     */
    public function cancelUpload(DriveBlob|int $driveBlob): int
    {
        $driveBlobId = static::idOfBlob($driveBlob);
        unset($this->reservationsByBlobId[$driveBlobId]);
        return (int)$this->writeToService('DELETE', '/uploads/' . $driveBlobId)->get('releasedBytes');
    }

    /**
     * 0.9's way to give up an upload after a failed send: {@see self::cancelUpload()} (the service records no reason)
     *
     * @throws Exception
     */
    public function markFailed(DriveBlob|int $driveBlob, string $reason): void
    {
        $this->cancelUpload($driveBlob);
    }

    /**
     * F6: a released blob of the space with this SHA-256; null when there is none
     *
     * @throws Exception
     */
    public function findReleasedBlobBySha256(int $driveSpaceId, string $sha256): ?DriveBlob
    {
        if (preg_match('/^[0-9a-f]{64}$/', strtolower($sha256)) !== 1) {
            return null;
        }
        try {
            $driveServiceResponse = $this->readFromService('GET', '/spaces/' . $driveSpaceId . '/releasedBlobs/' . strtolower($sha256));
        } catch (DriveServiceNotFoundException) {
            return null;
        }
        $driveBlob = $driveServiceResponse->hydrate('driveBlob', DriveBlob::class);
        return $driveBlob instanceof DriveBlob ? $driveBlob : null;
    }

    /**
     * F7: a copy Drive → Drive in one call (READ on the source, WRITE on the target space): the source's released
     * version (default the current one) into a folder of the target (by id, by path created when missing, or the
     * root), written and ingested there. A lost compare and swap answers `isConflict`.
     *
     * @throws Exception
     */
    public function copyFileIntoSpace(
        DriveSpace|int $targetSpace,
        DriveNode|int $sourceNode,
        ?int $sourceVersionId = null,
        ?int $targetFolderNodeId = null,
        ?string $targetFolderPath = null,
        ?string $name = null,
        ?string $comment = null,
        ?int $expectedLatestVersionId = null,
        ?DriveFileWriteFields $driveFileWriteFields = null,
        ?int $scanWaitSeconds = null
    ): DriveFileWriteResult {
        $targetSpaceId = $targetSpace instanceof DriveSpace ? (int)$targetSpace->id : $targetSpace;
        $body = DriveServiceClient::removeNullValues([
            'sourceDriveNodeId' => $sourceNode instanceof DriveNode ? (int)$sourceNode->id : $sourceNode,
            'sourceDriveFileVersionId' => $sourceVersionId,
            'targetFolderNodeId' => $targetFolderNodeId,
            'targetFolderPath' => $targetFolderPath,
            'name' => $name,
            'comment' => $comment,
            'expectedLatestVersionId' => $expectedLatestVersionId,
            'fileWrite' => $driveFileWriteFields?->toRequestArray(),
            'scanWaitSeconds' => $scanWaitSeconds,
        ]);
        $driveServiceResponse = $this->writeToService('POST', '/spaces/' . $targetSpaceId . '/copies', $body);
        return $this->getDriveVersionsService()->buildWriteResult($driveServiceResponse, $expectedLatestVersionId);
    }

    /**
     * K15 (SYSTEM): a released blob of an EXTERNAL space copied into another space (quota reserved there); the copy
     * is finished by a write (F5, {@see DriveVersionsService::writeFile()}) under the caller's context
     *
     * @throws Exception
     */
    public function copyBlobIntoSpace(DriveBlob|int $sourceBlob, DriveSpace|int $targetSpace): DriveBlob
    {
        $targetSpaceId = $targetSpace instanceof DriveSpace ? (int)$targetSpace->id : $targetSpace;
        return $this->runSystemRoute($this->copyBlobIntoSpaceAsSystem(...), static::idOfBlob($sourceBlob), $targetSpaceId);
    }

    /**
     * K15 inside the SYSTEM route of {@see self::copyBlobIntoSpace()}
     *
     * @throws Exception
     */
    protected function copyBlobIntoSpaceAsSystem(int $sourceBlobId, int $targetSpaceId): DriveBlob
    {
        $driveUploadReservation = $this->hydrateReservation(
            $this->writeToService('POST', '/system/blobs/' . $sourceBlobId . '/copies', ['targetDriveSpaceId' => $targetSpaceId])
        );
        return $this->find($driveUploadReservation->driveBlobId, false)
            ?? throw new BadRequestException(sprintf('The copied blob %d is not readable.', $driveUploadReservation->driveBlobId));
    }

    /**
     * K12 (SYSTEM): the whole bytes of a RELEASED blob, at most `$maxBytes`
     *
     * @throws Exception
     */
    public function readBlobContent(DriveBlob|int $driveBlob, ?int $maxBytes = null): string
    {
        /** @var DriveServiceResponse $driveServiceResponse */
        $driveServiceResponse = $this->runSystemRoute(
            $this->getDriveServiceClient()->requestBytes(...),
            'GET',
            '/system/blobs/' . static::idOfBlob($driveBlob) . '/content',
            [],
            null,
            [],
            $maxBytes
        );
        return (string)$driveServiceResponse->bytes;
    }

    /**
     * K12 (SYSTEM) streamed: the caller iterates `DriveServiceClient::getHttpClient()->stream()` over the answer;
     * `Range` and the conditional headers pass through (200, 206, 304, 416 come back as they are)
     *
     * @param array<string, string> $headers
     * @throws Exception
     */
    public function openBlobContentStream(DriveBlob|int $driveBlob, array $headers = []): ResponseInterface
    {
        return $this->runSystemRoute(
            $this->getDriveServiceClient()->openByteStream(...),
            'GET',
            '/system/blobs/' . static::idOfBlob($driveBlob) . '/content',
            [],
            $headers,
            null,
            true
        );
    }

    /**
     * K13 (SYSTEM): the internal delivery path of a released blob of an EXTERNAL space the host checked at the
     * provider (E9), bound to this host, 60 s
     *
     * @throws Exception
     */
    public function createBlobDelivery(DriveBlob|int $driveBlob, string $fileName, ?string $contentType = null, bool $isOfficeRendition = false, ?string $purpose = null): DriveServiceDelivery
    {
        $body = DriveServiceClient::removeNullValues(['fileName' => $fileName, 'contentType' => $contentType, 'isOfficeRendition' => $isOfficeRendition, 'purpose' => $purpose]);
        $driveServiceResponse = $this->runSystemRoute($this->readFromService(...), 'POST', '/system/blobs/' . static::idOfBlob($driveBlob) . '/deliveries', [], $body);
        return $driveServiceResponse->hydrateBody(DriveServiceDelivery::class);
    }

    /**
     * K14 (SYSTEM): the PDF rendition of a blob (READY, PENDING — the first call starts it — or FAILED). READY carries
     * `grant.url`: the service's internal delivery path (as K13), never a browser's URL.
     *
     * @throws Exception
     */
    public function requestRenditionOfBlob(DriveBlob|int $driveBlob, string $fileName): DriveOfficeRendition
    {
        $driveServiceResponse = $this->runSystemRoute($this->readFromService(...), 'POST', '/system/blobs/' . static::idOfBlob($driveBlob) . '/rendition', [], ['fileName' => $fileName]);
        return $driveServiceResponse->hydrateBody(DriveOfficeRendition::class);
    }

    /**
     * K16 (SYSTEM): deletes a blob no version references any more, with its object (409 while a version uses it)
     *
     * @throws Exception
     */
    public function purgeBlob(DriveBlob|int $driveBlob): void
    {
        $driveBlobId = static::idOfBlob($driveBlob);
        unset($this->reservationsByBlobId[$driveBlobId]);
        $this->runSystemRoute($this->writeToService(...), 'DELETE', '/system/blobs/' . $driveBlobId);
    }

    /** The part size of an upload: the service's (L2 `partBytes`), raised so that no upload needs more than 10,000 parts */
    public function findPartSizeBytes(int $sizeBytes): int
    {
        /** @var DriveServiceSettingsService $driveServiceSettingsService */
        $driveServiceSettingsService = DDDService::instance()->getService(DriveServiceSettingsService::class);
        $partBytes = max(self::MIN_PART_BYTES, $driveServiceSettingsService->getSettings()->partBytes);
        return max($partBytes, (int)ceil($sizeBytes / self::MAX_PARTS));
    }

    /**
     * The content type of bytes in memory, by the drive's rule (the service stores the type it reads from the bytes;
     * this is the same rule for a host's own write path that holds the content or its first bytes)
     *
     * @param string $bytes the content, or at least its first bytes (a few KB)
     * @param string|null $fileName the file's name (only to tell text subtypes and office formats apart)
     * @param string|null $declaredContentType what the writer said (never trusted alone)
     */
    public static function detectContentTypeOfBytes(string $bytes, ?string $fileName = null, ?string $declaredContentType = null): string
    {
        $rasterMimeType = RasterImageDecoder::detectMimeType($bytes);
        if ($rasterMimeType !== null) {
            return $rasterMimeType;
        }
        $sniffedContentType = UntrustedContentHeaders::OPAQUE_CONTENT_TYPE;
        if ($bytes === '') {
            $sniffedContentType = self::EMPTY_CONTENT_TYPE;
        } elseif (class_exists(finfo::class)) {
            $bufferType = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
            $sniffedContentType = is_string($bufferType) && $bufferType !== '' ? strtolower($bufferType) : UntrustedContentHeaders::OPAQUE_CONTENT_TYPE;
        }
        return static::chooseContentTypeFromSniffedType($sniffedContentType, $declaredContentType, $fileName);
    }

    /**
     * The type kept for bytes: a specific type libmagic reads is kept; plain text is refined by the extension (`.md`,
     * `.csv`, `.json` …) or a declared text type; a ZIP container takes the office type its extension names; bytes
     * libmagic cannot name keep a declared `application/*` type (never an image, PDF or text claim). The name never
     * makes bytes a PDF, an image or active content.
     */
    public static function chooseContentTypeFromSniffedType(string $sniffedContentType, ?string $declaredContentType, ?string $fileName): string
    {
        $sniffedContentType = UntrustedContentHeaders::normalizeContentType($sniffedContentType);
        if ($sniffedContentType === 'inode/x-empty') {
            $sniffedContentType = self::EMPTY_CONTENT_TYPE;
        }
        $declaredContentType = UntrustedContentHeaders::normalizeContentType($declaredContentType);
        $extension = strtolower(pathinfo((string)$fileName, PATHINFO_EXTENSION));
        if (static::isPassiveTextContentType($sniffedContentType) || $sniffedContentType === self::EMPTY_CONTENT_TYPE) {
            if (isset(self::TEXT_CONTENT_TYPES_BY_EXTENSION[$extension])) {
                return self::TEXT_CONTENT_TYPES_BY_EXTENSION[$extension];
            }
            if ($sniffedContentType === self::EMPTY_CONTENT_TYPE) {
                return UntrustedContentHeaders::OPAQUE_CONTENT_TYPE;
            }
            if ($sniffedContentType !== 'text/plain' && static::isServedAsTextContentType($sniffedContentType)) {
                return $sniffedContentType;
            }
            return static::isPassiveTextContentType($declaredContentType) && static::isServedAsTextContentType($declaredContentType)
                ? $declaredContentType
                : 'text/plain';
        }
        if (in_array($sniffedContentType, self::ZIP_CONTENT_TYPES, true)) {
            if (isset(self::CONTAINER_CONTENT_TYPES_BY_EXTENSION[$extension])) {
                return self::CONTAINER_CONTENT_TYPES_BY_EXTENSION[$extension];
            }
            return str_starts_with($declaredContentType, 'application/vnd.') ? $declaredContentType : 'application/zip';
        }
        if ($sniffedContentType === '' || $sniffedContentType === UntrustedContentHeaders::OPAQUE_CONTENT_TYPE) {
            $isTrustworthyClaim = str_starts_with($declaredContentType, 'application/')
                && $declaredContentType !== 'application/pdf'
                && !in_array($declaredContentType, DriveContentGrantsService::TEXT_INLINE_SOURCE_CONTENT_TYPES, true);
            return $isTrustworthyClaim ? $declaredContentType : UntrustedContentHeaders::OPAQUE_CONTENT_TYPE;
        }
        return $sniffedContentType;
    }

    /** Whether a stored type says nothing about the bytes (missing, `application/octet-stream`, an unrefined text guess) */
    public static function isContentTypeUnknown(?string $contentType): bool
    {
        $normalizedContentType = UntrustedContentHeaders::normalizeContentType($contentType);
        return $normalizedContentType === '' || $normalizedContentType === UntrustedContentHeaders::OPAQUE_CONTENT_TYPE
            || (static::isPassiveTextContentType($normalizedContentType) && !static::isServedAsTextContentType($normalizedContentType));
    }

    /** A `text/*` type that is not active content (HTML, XML, JavaScript … stay active) */
    public static function isPassiveTextContentType(?string $contentType): bool
    {
        $normalizedContentType = UntrustedContentHeaders::normalizeContentType($contentType);
        return str_starts_with($normalizedContentType, 'text/')
            && !in_array($normalizedContentType, UntrustedContentHeaders::ACTIVE_CONTENT_TYPES, true);
    }

    /** A text type the drive serves inline as text ({@see DriveContentGrantsService::TEXT_INLINE_SOURCE_CONTENT_TYPES}) */
    public static function isServedAsTextContentType(?string $contentType): bool
    {
        return in_array(UntrustedContentHeaders::normalizeContentType($contentType), DriveContentGrantsService::TEXT_INLINE_SOURCE_CONTENT_TYPES, true);
    }

    /**
     * Runs a call of a SYSTEM-only route (K9–K17): as SYSTEM (`system:drive-blobs`, the current audience), also inside
     * an operator's or a test's explicit context, which would otherwise win over {@see self::runAsSystem()} and be
     * refused by the route
     *
     * @template T
     * @param callable(mixed ...): T $callback
     * @return T
     */
    public function runSystemRoute(callable $callback, mixed ...$arguments): mixed
    {
        $driveCallContextsService = $this->getDriveCallContextsService();
        return $driveCallContextsService->runWithContext(DriveCallContext::forSystem(self::SYSTEM_JOB, $driveCallContextsService->getCurrentAudience()), $callback, ...$arguments);
    }

    /** Forgets the reservations of this process (a new worker job) */
    public function reset(): void
    {
        $this->reservationsByBlobId = [];
    }

    protected function rememberReservation(DriveUploadReservation $driveUploadReservation): DriveUploadReservation
    {
        if (($driveUploadReservation->uploadToken ?? null) !== null && $driveUploadReservation->driveBlobId > 0) {
            $this->reservationsByBlobId[$driveUploadReservation->driveBlobId] = $driveUploadReservation;
        }
        return $driveUploadReservation;
    }

    /**
     * @throws BadRequestException
     */
    protected function hydrateReservation(DriveServiceResponse $driveServiceResponse): DriveUploadReservation
    {
        $driveUploadReservation = $driveServiceResponse->hydrate('reservation', DriveUploadReservation::class);
        if (!$driveUploadReservation instanceof DriveUploadReservation) {
            throw new BadRequestException('The drive service answered no reservation.');
        }
        return $driveUploadReservation;
    }

    /**
     * @throws BadRequestException
     */
    public static function requireBlobOfAnswer(DriveServiceResponse $driveServiceResponse): DriveBlob
    {
        $driveBlob = $driveServiceResponse->hydrate('driveBlob', DriveBlob::class);
        if (!$driveBlob instanceof DriveBlob) {
            throw new BadRequestException('The drive service answered no blob.');
        }
        return $driveBlob;
    }

    /**
     * @throws BadRequestException
     */
    public static function requireUploadToken(DriveUploadReservation $driveUploadReservation): string
    {
        $uploadToken = $driveUploadReservation->uploadToken ?? null;
        if ($uploadToken === null || $uploadToken === '') {
            throw new BadRequestException(sprintf('The upload of blob %d takes no bytes (its content is known or it is no longer open).', $driveUploadReservation->driveBlobId));
        }
        return $uploadToken;
    }

    /** @return array<string, string> */
    public static function buildMd5Headers(?string $contentMd5): array
    {
        return $contentMd5 !== null && $contentMd5 !== '' ? ['Content-MD5' => $contentMd5] : [];
    }

    public static function idOfBlob(DriveBlob|int $driveBlob): int
    {
        return $driveBlob instanceof DriveBlob ? (int)$driveBlob->id : $driveBlob;
    }

    /** When a reservation's upload token expires; null when unknown */
    public static function findTokenExpiry(DriveUploadReservation $driveUploadReservation): ?DateTime
    {
        return $driveUploadReservation->uploadUrlExpiresAt ?? null;
    }

    protected function getDriveVersionsService(): DriveVersionsService
    {
        /** @var DriveVersionsService $driveVersionsService */
        $driveVersionsService = DDDService::instance()->getService(DriveVersionsService::class);
        return $driveVersionsService;
    }

    /** The upload reservations are blobs of the previous scope's drive: forgotten on a scope switch */
    public function resetStateForScopeChange(): void
    {
        $this->reset();
    }

    /** The upload reservations of the previous job: forgotten before a new worker job */
    public function resetWorkerStateForNewJob(): void
    {
        $this->reset();
    }
}
