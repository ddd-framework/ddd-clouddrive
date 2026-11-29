<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\AI;

use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Services\DriveBlobsService;
use DDD\Infrastructure\Exceptions\InternalErrorException;
use DDD\Infrastructure\ObjectStorage\ObjectStorageUploadedPart;
use RuntimeException;

/** The blob store of the sink's send tests: records the content and the parts, a small part size, a failing part on demand */
class RecordingUploadDriveBlobsService extends DriveBlobsService
{
    public int $partSizeBytes = 1048576;

    public string $wholeContent = '';

    /** @var array<int, int> Length by part number */
    public array $partLengths = [];

    public string $partContent = '';

    public ?int $failingPartNumber = null;

    /** @var int How often the failing part fails before it goes through (PHP_INT_MAX: always) */
    public int $failuresOfFailingPart = PHP_INT_MAX;

    /** @var array<int, int> Attempts by part number */
    public array $partAttempts = [];

    public ?string $failedReason = null;

    public int $peakMemoryGrowth = 0;

    protected int $memoryAtStart = 0;

    public function __construct()
    {
        $this->memoryAtStart = memory_get_usage();
    }

    public function writeUploadContent(DriveBlob $driveBlob, mixed $stream, int $contentLength): void
    {
        $this->wholeContent = (string)stream_get_contents($stream);
    }

    public function writeUploadPart(DriveBlob $driveBlob, int $partNumber, mixed $stream, int $contentLength, ?string $contentMd5 = null): ObjectStorageUploadedPart
    {
        $this->partAttempts[$partNumber] = ($this->partAttempts[$partNumber] ?? 0) + 1;
        if ($partNumber === $this->failingPartNumber && $this->partAttempts[$partNumber] <= $this->failuresOfFailingPart) {
            $noExceptionDetails = null;
            throw new InternalErrorException('the store dropped the part', $noExceptionDetails, new RuntimeException('Interrupted system call'));
        }
        $this->peakMemoryGrowth = max($this->peakMemoryGrowth, memory_get_usage() - $this->memoryAtStart);
        $this->partLengths[$partNumber] = $contentLength;
        // only the first and last bytes are kept: the test checks the order of the parts, not memory of its own
        $partBytes = (string)stream_get_contents($stream);
        $this->partContent .= substr($partBytes, 0, 1) . substr($partBytes, -1);
        return new ObjectStorageUploadedPart();
    }

    public function findPartSizeBytes(int $sizeBytes): int
    {
        return $this->partSizeBytes;
    }

    public function markFailed(DriveBlob $driveBlob, string $reason): void
    {
        $this->failedReason = $reason;
    }
}
