<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\External\Fakes;

use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\Content\DriveContentGrant;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalUpload;
use DDD\Domain\CloudDrive\Entities\Renditions\DriveOfficeRendition;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpaces;
use DDD\Domain\CloudDrive\Entities\Uploads\DriveUploadRequest;
use DDD\Domain\CloudDrive\Entities\Uploads\DriveUploadReservation;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceNotFoundException;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveBlobsService;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveSpacesService;
use DDD\Infrastructure\Base\DateTime\DateTime;
use DDD\Infrastructure\Exceptions\BadRequestException;
use ReflectionClass;

/**
 * The drive service's SYSTEM routes for EXTERNAL spaces in memory (K1, K4, K5, K9-K17, F3/F4): spaces by key, blobs
 * and their bytes, an intake whose verdict the test scripts (bytes with {@see MALWARE_MARKER} are BLOCKED,
 * {@see $scanFailuresBeforeVerdict} lets the scan fail first, equal released content of a space wins), deliveries and
 * renditions. Every host rule above this seam is the real one.
 */
class InMemoryDriveService extends ExternalDriveBlobsService
{
    public const int VERDICT_POLL_MICROSECONDS = 1000;

    public const int SCAN_RETRY_MICROSECONDS = 1000;

    /** @var int|null Set: the queued scans decide at that read (K10) of a PENDING blob, as the ingest worker would meanwhile */
    public ?int $queuedScansDecideAtRead = null;

    public int $pendingBlobReadCount = 0;

    public const string MALWARE_MARKER = 'EICAR-TEST';

    /** @var DriveSpace[] by id */
    public array $spacesById = [];

    /** @var DriveBlob[] by id */
    public array $blobsById = [];

    /** @var array<int, string> the bytes of a blob, by id */
    public array $contentByBlobId = [];

    /** @var array<int, int> the bytes reserved per space (what the service's quota counts) */
    public array $reservedBytesBySpaceId = [];

    /** @var int[] the ids of the purged blobs */
    public array $purgedBlobIds = [];

    /** @var int[] blobs a version still uses (K16 answers 409 BLOB_IN_USE) */
    public array $blobIdsInUse = [];

    /** @var string[] `<blob id> <file name>` of the rendition requests */
    public array $renditionRequests = [];

    /** @var string[] `<blob id> <purpose>` of the deliveries */
    public array $deliveryRequests = [];

    public bool $isRenditionReady = true;

    public int $scanFailuresBeforeVerdict = 0;

    public int $ingestCount = 0;

    /** @var bool True: the intake queues the scan like a multi-tenant service, a fresh blob stays PENDING until {@see finishQueuedScans()} */
    public bool $isScanQueued = false;

    /**
     * @var int[] the blobs released by K11 with `isScanned` false (no scan record): as the service, never answered as
     * known content of a scanned intake
     */
    public array $unscannedBlobIds = [];

    /** @var int the K11 calls with `isScanned` false */
    public int $unscannedIngestCount = 0;

    protected int $nextBlobId = 500;

    public int $nextSpaceId = 800;

    public function addSpace(int $driveSpaceId, string $title, string $spaceKind = DriveSpace::EXTERNAL_SPACE_KIND, ?string $spaceKey = null): DriveSpace
    {
        /** @var DriveSpace $driveSpace */
        $driveSpace = (new ReflectionClass(DriveSpace::class))->newInstanceWithoutConstructor();
        $driveSpace->id = $driveSpaceId;
        $driveSpace->title = $title;
        $driveSpace->spaceKey = $spaceKey;
        $driveSpace->audience = DriveSpace::AUDIENCE_INTERNAL;
        $driveSpace->spaceKind = $spaceKind;
        $driveSpace->quotaBytes = ExternalDriveSpacesService::EXTERNAL_QUOTA_BYTES;
        $driveSpace->maxFileSizeBytes = ExternalDriveSpacesService::EXTERNAL_MAXIMUM_FILE_BYTES;
        return $this->spacesById[$driveSpaceId] = $driveSpace;
    }

    public function ensureSpace(string $spaceKey, string $title, int $quotaBytes, int $maxFileSizeBytes): DriveSpace
    {
        foreach ($this->spacesById as $driveSpace) {
            if (($driveSpace->spaceKey ?? null) === $spaceKey) {
                return $driveSpace;
            }
        }
        return $this->addSpace($this->nextSpaceId++, $title, DriveSpace::EXTERNAL_SPACE_KIND, $spaceKey);
    }

    public function findSpacesByIds(array $driveSpaceIds): DriveSpaces
    {
        $driveSpaces = DriveSpaces::newInstance();
        foreach ($driveSpaceIds as $driveSpaceId) {
            if (isset($this->spacesById[(int)$driveSpaceId])) {
                $driveSpace = $this->spacesById[(int)$driveSpaceId];
                $driveSpaces->add($driveSpace);
            }
        }
        return $driveSpaces;
    }

    public function findSpace(int $driveSpaceId): ?DriveSpace
    {
        return $this->spacesById[$driveSpaceId] ?? null;
    }

    public function updateSpaceTitle(int $driveSpaceId, string $title): DriveSpace
    {
        $driveSpace = $this->spacesById[$driveSpaceId] ?? throw new DriveServiceNotFoundException('no such space');
        $driveSpace->title = $title;
        return $driveSpace;
    }

    public function reserveUpload(int $driveSpaceId, DriveUploadRequest $driveUploadRequest): DriveExternalUpload
    {
        $driveSpace = $this->spacesById[$driveSpaceId] ?? throw new DriveServiceNotFoundException('no such space');
        if ($driveUploadRequest->sizeBytes > $driveSpace->getEffectiveMaxFileSizeBytes()) {
            throw new BadRequestException(sprintf('The file is larger than the largest file this space takes (%d bytes).', $driveSpace->getEffectiveMaxFileSizeBytes()));
        }
        if (($driveUploadRequest->idempotencyKey ?? null) !== null) {
            // as K9: the newest blob of the key answers again while it is resumable (not failed, not marked for the sweep)
            $newestBlob = null;
            foreach ($this->blobsById as $knownBlob) {
                if ((int)$knownBlob->driveSpaceId === $driveSpaceId && ($knownBlob->idempotencyKey ?? null) === $driveUploadRequest->idempotencyKey) {
                    $newestBlob = $knownBlob;
                }
            }
            if ($newestBlob !== null && (int)$newestBlob->sizeBytes === $driveUploadRequest->sizeBytes
                && !in_array($newestBlob->state, [DriveBlob::STATE_FAILED, DriveBlob::STATE_SCAN_FAILED, DriveBlob::STATE_PURGING], true)
            ) {
                return $this->buildUpload($newestBlob);
            }
        }
        if (($driveUploadRequest->sha256 ?? null) !== null) {
            foreach ($this->blobsById as $knownBlob) {
                if ((int)$knownBlob->driveSpaceId === $driveSpaceId && $knownBlob->state === DriveBlob::STATE_RELEASED && $knownBlob->sha256 === $driveUploadRequest->sha256
                    && !in_array((int)$knownBlob->id, $this->unscannedBlobIds, true)
                ) {
                    return $this->buildUpload($knownBlob);
                }
            }
        }
        $driveBlob = $this->newBlob($driveSpaceId, DriveBlob::STATE_UPLOADING, $driveUploadRequest->sizeBytes, $driveUploadRequest->contentType ?? null);
        $driveBlob->sha256 = $driveUploadRequest->sha256 ?? null;
        $driveBlob->idempotencyKey = $driveUploadRequest->idempotencyKey ?? null;
        return $this->buildUpload($driveBlob);
    }

    public function reserveParts(int $driveBlobId, ?array $partNumbers = null): DriveExternalUpload
    {
        return $this->buildUpload($this->blobsById[$driveBlobId] ?? throw new DriveServiceNotFoundException('no such blob'));
    }

    public function sendUploadContent(int $driveBlobId, mixed $content, int $contentLength, ?DriveExternalUpload $driveExternalUpload = null): void
    {
        $driveBlob = $this->blobsById[$driveBlobId] ?? throw new DriveServiceNotFoundException('no such blob');
        if ($driveBlob->state !== DriveBlob::STATE_UPLOADING) {
            throw new BadRequestException('This upload is not open any more.');
        }
        $this->contentByBlobId[$driveBlobId] = is_resource($content) ? (string)stream_get_contents($content) : (is_string($content) ? $content : implode('', iterator_to_array($content, false)));
    }

    public function sendUploadPart(int $driveBlobId, int $partNumber, mixed $content, int $contentLength, ?string $contentMd5 = null, ?DriveExternalUpload $driveExternalUpload = null): ?string
    {
        $bytes = is_resource($content) ? (string)stream_get_contents($content) : (string)$content;
        $this->contentByBlobId[$driveBlobId] = ($this->contentByBlobId[$driveBlobId] ?? '') . $bytes;
        return '"' . md5($bytes) . '"';
    }

    public function findBlob(int $driveBlobId): ?DriveBlob
    {
        if (($this->blobsById[$driveBlobId] ?? null)?->state === DriveBlob::STATE_PENDING && $this->queuedScansDecideAtRead !== null) {
            $this->pendingBlobReadCount++;
            if ($this->pendingBlobReadCount >= $this->queuedScansDecideAtRead) {
                $this->finishQueuedScans();
            }
        }
        return $this->blobsById[$driveBlobId] ?? null;
    }

    public function ingestBlob(int $driveBlobId, ?string $fileName, ?int $scanWaitSeconds = null): DriveBlob
    {
        $driveBlob = $this->blobsById[$driveBlobId] ?? throw new DriveServiceNotFoundException('no such blob');
        if ($driveBlob->state === DriveBlob::STATE_UPLOADING) {
            if (!isset($this->contentByBlobId[$driveBlobId])) {
                throw new BadRequestException('The bytes of this upload did not arrive.');
            }
            $driveBlob->state = DriveBlob::STATE_PENDING;
        }
        if (!in_array($driveBlob->state, [DriveBlob::STATE_PENDING, DriveBlob::STATE_SCAN_FAILED], true)) {
            return $driveBlob;
        }
        if ($this->isScanQueued) {
            $content = $this->contentByBlobId[$driveBlobId] ?? '';
            $driveBlob->sha256 = hash('sha256', $content);
            $driveBlob->sizeBytes = strlen($content);
            $driveBlob->state = DriveBlob::STATE_PENDING;
            return $driveBlob;
        }
        $this->ingestCount++;
        $content = $this->contentByBlobId[$driveBlobId] ?? '';
        $driveBlob->sha256 = hash('sha256', $content);
        $driveBlob->sizeBytes = strlen($content);
        if ($this->scanFailuresBeforeVerdict > 0) {
            $this->scanFailuresBeforeVerdict--;
            $driveBlob->state = DriveBlob::STATE_SCAN_FAILED;
            $driveBlob->stateReason = DriveBlob::STATE_REASON_SCAN_FAILED_PREFIX . ': the scanner is not ready';
            return $driveBlob;
        }
        if (str_contains($content, static::MALWARE_MARKER)) {
            $driveBlob->state = DriveBlob::STATE_BLOCKED;
            $driveBlob->stateReason = 'malware: Eicar-Test-Signature';
            return $driveBlob;
        }
        foreach ($this->blobsById as $knownBlob) {
            if ((int)$knownBlob->id !== $driveBlobId && (int)$knownBlob->driveSpaceId === (int)$driveBlob->driveSpaceId
                && $knownBlob->state === DriveBlob::STATE_RELEASED && $knownBlob->sha256 === $driveBlob->sha256
                && !in_array((int)$knownBlob->id, $this->unscannedBlobIds, true)
            ) {
                // as the service: the duplicate waits for the sweep and keeps the hash the intake computed
                $driveBlob->state = DriveBlob::STATE_PURGING;
                return $knownBlob;
            }
        }
        $driveBlob->state = DriveBlob::STATE_RELEASED;
        $driveBlob->stateReason = null;
        return $driveBlob;
    }

    /**
     * K11 with `isScanned` false: the type policy only (none here), released at once without a scan record, whatever
     * the bytes hold; {@see $isScanQueued} does not hold it (the type check of a queued service is waited for)
     */
    public function ingestBlobWithoutMalwareScan(int $driveBlobId, ?string $fileName, ?int $scanWaitSeconds = null): DriveBlob
    {
        $driveBlob = $this->blobsById[$driveBlobId] ?? throw new DriveServiceNotFoundException('no such blob');
        $this->unscannedIngestCount++;
        if ($driveBlob->state === DriveBlob::STATE_UPLOADING) {
            if (!isset($this->contentByBlobId[$driveBlobId])) {
                throw new BadRequestException('The bytes of this upload did not arrive.');
            }
            $driveBlob->state = DriveBlob::STATE_PENDING;
        }
        if (!in_array($driveBlob->state, [DriveBlob::STATE_PENDING, DriveBlob::STATE_SCAN_FAILED], true)) {
            return $driveBlob;
        }
        $content = $this->contentByBlobId[$driveBlobId] ?? '';
        $driveBlob->sha256 = hash('sha256', $content);
        $driveBlob->sizeBytes = strlen($content);
        $driveBlob->state = DriveBlob::STATE_RELEASED;
        $driveBlob->stateReason = null;
        $driveBlob->scanLimitBytes = null;
        $this->unscannedBlobIds[] = $driveBlobId;
        return $driveBlob;
    }

    /** The queued scans decide now (as the service's ingest worker): every PENDING blob is released, blocked or failed */
    public function finishQueuedScans(): void
    {
        $this->isScanQueued = false;
        foreach ($this->blobsById as $driveBlobId => $driveBlob) {
            if ($driveBlob->state === DriveBlob::STATE_PENDING) {
                $this->ingestBlob((int)$driveBlobId, null);
            }
        }
    }

    public function readBlobContent(int $driveBlobId, ?int $maxBytes = null): string
    {
        $driveBlob = $this->blobsById[$driveBlobId] ?? null;
        if ($driveBlob === null || $driveBlob->state !== DriveBlob::STATE_RELEASED || !isset($this->contentByBlobId[$driveBlobId])) {
            throw new DriveServiceNotFoundException('no released content');
        }
        return $maxBytes !== null ? substr($this->contentByBlobId[$driveBlobId], 0, $maxBytes) : $this->contentByBlobId[$driveBlobId];
    }

    public function streamBlobContent(int $driveBlobId): iterable
    {
        foreach (str_split($this->readBlobContent($driveBlobId), static::CHUNK_BYTES) as $chunk) {
            yield $chunk;
        }
    }

    public function createDelivery(int $driveBlobId, string $fileName, ?string $contentType, string $purpose, bool $isOfficeRendition = false): DriveContentGrant
    {
        $this->readBlobContent($driveBlobId);
        $this->deliveryRequests[] = $driveBlobId . ' ' . $purpose;
        $driveContentGrant = new DriveContentGrant();
        $driveContentGrant->purpose = $purpose;
        $driveContentGrant->url = '/drive-content/deliveries/test-' . $driveBlobId . '-' . count($this->deliveryRequests);
        $driveContentGrant->expiresAt = DateTime::fromTimestamp(time() + 60);
        $driveContentGrant->fileName = $fileName;
        $driveContentGrant->contentType = $contentType;
        return $driveContentGrant;
    }

    public function requestRendition(int $driveBlobId, string $fileName): DriveOfficeRendition
    {
        $this->readBlobContent($driveBlobId);
        $this->renditionRequests[] = $driveBlobId . ' ' . $fileName;
        if (!$this->isRenditionReady) {
            return DriveOfficeRendition::create(DriveOfficeRendition::STATE_PENDING);
        }
        $driveContentGrant = new DriveContentGrant();
        $driveContentGrant->purpose = DriveContentGrant::PURPOSE_RENDITION;
        $driveContentGrant->url = '/drive-content/deliveries/rendition-' . $driveBlobId;
        $driveContentGrant->expiresAt = DateTime::fromTimestamp(time() + 60);
        return DriveOfficeRendition::create(DriveOfficeRendition::STATE_READY, null, $driveContentGrant);
    }

    public function copyBlobIntoSpace(int $sourceDriveBlobId, int $targetDriveSpaceId): DriveExternalUpload
    {
        $content = $this->readBlobContent($sourceDriveBlobId);
        $sourceBlob = $this->blobsById[$sourceDriveBlobId];
        $copiedBlob = $this->newBlob($targetDriveSpaceId, DriveBlob::STATE_PENDING, strlen($content), $sourceBlob->contentType ?? null);
        $this->contentByBlobId[(int)$copiedBlob->id] = $content;
        return $this->buildUpload($copiedBlob);
    }

    public function purgeBlob(int $driveBlobId): bool
    {
        if (!isset($this->blobsById[$driveBlobId]) || in_array($driveBlobId, $this->blobIdsInUse, true)) {
            return false;
        }
        $this->purgedBlobIds[] = $driveBlobId;
        $purgedBlob = $this->blobsById[$driveBlobId];
        $this->reservedBytesBySpaceId[(int)$purgedBlob->driveSpaceId] = ($this->reservedBytesBySpaceId[(int)$purgedBlob->driveSpaceId] ?? 0) - (int)$purgedBlob->sizeBytes;
        unset($this->blobsById[$driveBlobId], $this->contentByBlobId[$driveBlobId]);
        return true;
    }

    protected function newBlob(int $driveSpaceId, string $state, int $sizeBytes, ?string $contentType): DriveBlob
    {
        /** @var DriveBlob $driveBlob */
        $driveBlob = (new ReflectionClass(DriveBlob::class))->newInstanceWithoutConstructor();
        $driveBlob->id = $this->nextBlobId++;
        $driveBlob->driveSpaceId = $driveSpaceId;
        $driveBlob->state = $state;
        $driveBlob->stateReason = null;
        $driveBlob->sizeBytes = $sizeBytes;
        $driveBlob->contentType = $contentType;
        $driveBlob->sha256 = null;
        $driveBlob->idempotencyKey = null;
        $this->reservedBytesBySpaceId[$driveSpaceId] = ($this->reservedBytesBySpaceId[$driveSpaceId] ?? 0) + $sizeBytes;
        return $this->blobsById[(int)$driveBlob->id] = $driveBlob;
    }

    protected function buildUpload(DriveBlob $driveBlob): DriveExternalUpload
    {
        $driveUploadReservation = new DriveUploadReservation();
        $driveUploadReservation->driveBlobId = (int)$driveBlob->id;
        $driveUploadReservation->sizeBytes = (int)$driveBlob->sizeBytes;
        $driveUploadReservation->isContentKnown = $driveBlob->state !== DriveBlob::STATE_UPLOADING;
        $driveExternalUpload = new DriveExternalUpload();
        $driveExternalUpload->reservation = $driveUploadReservation;
        $driveExternalUpload->uploadUrl = '/drive-content/uploads/content';
        $driveExternalUpload->partUploadUrlPrefix = '/drive-content/uploads/parts';
        $driveExternalUpload->uploadToken = 'test-upload-token-' . (int)$driveBlob->id;
        $driveUploadReservation->uploadUrl = $driveExternalUpload->uploadUrl;
        $driveUploadReservation->partUploadUrlPrefix = $driveExternalUpload->partUploadUrlPrefix;
        $driveUploadReservation->uploadToken = $driveExternalUpload->uploadToken;
        return $driveExternalUpload;
    }
}
