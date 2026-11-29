<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\Fakes;

use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\TypePolicies\DriveTypePolicy;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\Uploads\DriveUploadRequest;
use DDD\Domain\CloudDrive\Entities\Uploads\DriveUploadReservation;
use DDD\Domain\CloudDrive\Services\DriveBlobsService;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\ObjectStorage\ObjectStorage;
use ReflectionClass;

/**
 * The drive's blobs in memory on the object store of the test: reserve, the bytes of a single-part upload, complete,
 * and an intake whose verdict the test scripts (bytes that contain {@see MALWARE_MARKER} are BLOCKED like a scan hit,
 * {@see $scanFailuresBeforeVerdict} lets the scan fail first). Equal released content of a space wins, as the real
 * intake does. A purge deletes the object and the row and gives the bytes back to the space.
 */
class InMemoryExternalDriveBlobsService extends DriveBlobsService
{
    public const string MALWARE_MARKER = 'EICAR-TEST';

    /** @var DriveBlob[] by id */
    public array $blobsById = [];

    /** @var int[] the ids of the purged blobs */
    public array $purgedBlobIds = [];

    /** @var array<int, int> the bytes reserved per space (what a quota would count) */
    public array $reservedBytesBySpaceId = [];

    public int $scanFailuresBeforeVerdict = 0;

    public int $ingestCount = 0;

    protected int $nextBlobId = 500;

    public function __construct(public ObjectStorage $testObjectStorage)
    {
    }

    public function find(int|string|null $entityId, bool $useEntityRegistrCache = true): ?DriveBlob
    {
        return $this->blobsById[(int)$entityId] ?? null;
    }

    public function reserveUpload(DriveSpace $driveSpace, DriveUploadRequest $driveUploadRequest, string $initialState = DriveBlob::STATE_UPLOADING, bool $withPresignedRequests = false): DriveUploadReservation
    {
        if ($driveUploadRequest->sizeBytes > $driveSpace->getEffectiveMaxFileSizeBytes()) {
            throw new BadRequestException(sprintf('The file is larger than the largest file this space takes (%d bytes).', $driveSpace->getEffectiveMaxFileSizeBytes()));
        }
        // as the real reserve: a known idempotency key answers its blob again while that blob is resumable
        if ($driveUploadRequest->idempotencyKey !== null) {
            $existingBlob = $this->findBlobByIdempotencyKey($driveSpace, $driveUploadRequest->idempotencyKey);
            if ($existingBlob !== null && $this->isBlobResumable($existingBlob, $driveUploadRequest->sizeBytes)) {
                return $this->buildReservation($existingBlob);
            }
        }
        $driveUploadReservation = new DriveUploadReservation();
        if ($driveUploadRequest->sha256 !== null) {
            foreach ($this->blobsById as $knownBlob) {
                if ((int)$knownBlob->driveSpaceId === (int)$driveSpace->id && $knownBlob->state === DriveBlob::STATE_RELEASED && $knownBlob->sha256 === $driveUploadRequest->sha256) {
                    $driveUploadReservation->driveBlobId = (int)$knownBlob->id;
                    $driveUploadReservation->sizeBytes = (int)$knownBlob->sizeBytes;
                    $driveUploadReservation->isContentKnown = true;
                    return $driveUploadReservation;
                }
            }
        }
        /** @var DriveBlob $driveBlob */
        $driveBlob = (new ReflectionClass(DriveBlob::class))->newInstanceWithoutConstructor();
        $driveBlob->id = $this->nextBlobId++;
        $driveBlob->driveSpaceId = (int)$driveSpace->id;
        $driveBlob->state = $initialState;
        $driveBlob->stateReason = null;
        $driveBlob->storageKey = (int)$driveSpace->id . '/test/' . $driveBlob->id;
        $driveBlob->sizeBytes = $driveUploadRequest->sizeBytes;
        $driveBlob->contentType = $driveUploadRequest->contentType;
        $driveBlob->sha256 = $driveUploadRequest->sha256;
        $driveBlob->idempotencyKey = $driveUploadRequest->idempotencyKey;
        $driveBlob->multipartUploadId = null;
        $this->blobsById[(int)$driveBlob->id] = $driveBlob;
        $this->reservedBytesBySpaceId[(int)$driveSpace->id] = ($this->reservedBytesBySpaceId[(int)$driveSpace->id] ?? 0) + $driveUploadRequest->sizeBytes;
        return $this->buildReservation($driveBlob);
    }

    public function buildReservation(DriveBlob $driveBlob, ?array $partNumbers = null, bool $withPresignedRequests = false): DriveUploadReservation
    {
        $driveUploadReservation = new DriveUploadReservation();
        $driveUploadReservation->driveBlobId = (int)$driveBlob->id;
        $driveUploadReservation->sizeBytes = (int)$driveBlob->sizeBytes;
        // as the real reservation: bytes that arrived already are not sent again
        $driveUploadReservation->isContentKnown = $driveBlob->state !== DriveBlob::STATE_UPLOADING;
        return $driveUploadReservation;
    }

    public function findBlobByIdempotencyKey(DriveSpace $driveSpace, string $idempotencyKey): ?DriveBlob
    {
        $newestBlob = null;
        foreach ($this->blobsById as $knownBlob) {
            if ((int)$knownBlob->driveSpaceId === (int)$driveSpace->id && ($knownBlob->idempotencyKey ?? null) === $idempotencyKey) {
                $newestBlob = $knownBlob;
            }
        }
        return $newestBlob;
    }

    /** As the real intake marks a duplicate: the sweep ({@see purgeBlob()}) removes it later */
    public function markForPurge(DriveBlob $driveBlob): void
    {
        $driveBlob->state = DriveBlob::STATE_PURGING;
    }

    public function writeUploadContent(DriveBlob $driveBlob, mixed $stream, int $contentLength): void
    {
        if ($driveBlob->state !== DriveBlob::STATE_UPLOADING) {
            throw new BadRequestException('This upload is not open any more.');
        }
        $this->testObjectStorage->putObject((string)$driveBlob->storageKey, (string)stream_get_contents($stream), $driveBlob->contentType);
    }

    public function completeUpload(DriveBlob $driveBlob, string $nextState = DriveBlob::STATE_PENDING): DriveBlob
    {
        if ($driveBlob->state !== DriveBlob::STATE_UPLOADING) {
            return $driveBlob;
        }
        if ($this->testObjectStorage->headObject((string)$driveBlob->storageKey) === null) {
            throw new BadRequestException('The bytes of this upload did not arrive.');
        }
        $driveBlob->state = $nextState;
        return $driveBlob;
    }

    public function ingestBlob(DriveBlob $driveBlob, bool $isScanned = true, ?DriveTypePolicy $driveTypePolicy = null, ?string $fileName = null): DriveBlob
    {
        if (!in_array($driveBlob->state, [DriveBlob::STATE_PENDING, DriveBlob::STATE_STAGED, DriveBlob::STATE_SCAN_FAILED], true)) {
            return $driveBlob;
        }
        $this->ingestCount++;
        $content = (string)$this->testObjectStorage->getObjectContent((string)$driveBlob->storageKey);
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
            if ((int)$knownBlob->id !== (int)$driveBlob->id && (int)$knownBlob->driveSpaceId === (int)$driveBlob->driveSpaceId
                && $knownBlob->state === DriveBlob::STATE_RELEASED && $knownBlob->sha256 === $driveBlob->sha256
            ) {
                // the real intake persists only the state of the duplicate, not the hash it computed
                $driveBlob->sha256 = null;
                $this->markForPurge($driveBlob);
                return $knownBlob;
            }
        }
        $driveBlob->state = DriveBlob::STATE_RELEASED;
        $driveBlob->stateReason = null;
        return $driveBlob;
    }

    public function purgeBlob(DriveBlob $driveBlob): void
    {
        $this->testObjectStorage->deleteObject((string)$driveBlob->storageKey);
        $this->purgedBlobIds[] = (int)$driveBlob->id;
        $this->reservedBytesBySpaceId[(int)$driveBlob->driveSpaceId] = ($this->reservedBytesBySpaceId[(int)$driveBlob->driveSpaceId] ?? 0) - (int)$driveBlob->sizeBytes;
        unset($this->blobsById[(int)$driveBlob->id]);
    }

    public function getObjectStorage(): ObjectStorage
    {
        return $this->testObjectStorage;
    }
}
