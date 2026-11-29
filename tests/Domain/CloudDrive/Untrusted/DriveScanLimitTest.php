<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\Untrusted;

use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlobs;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveScanResult;
use DDD\Domain\CloudDrive\Services\ClamscanDriveMalwareScannerService;
use DDD\Domain\CloudDrive\Services\DriveBlobsService;
use DDD\Domain\CloudDrive\Services\DriveMaintenanceService;
use DDD\Domain\CloudDrive\Services\DriveMalwareScannersService;
use DDD\Infrastructure\ObjectStorage\FilesystemObjectStorage;
use DDD\Infrastructure\ObjectStorage\ObjectStorage;
use DDD\Infrastructure\Untrusted\IsolatedProcess;
use PHPUnit\Framework\TestCase;

/**
 * A file above the malware scanner's limit is not a malware finding: it is stored, locked with its own reason, never
 * fetched to the worker's disk, and scanned again once the limit allows it. A file that needs more local room than the
 * worker has is refused before the download instead of filling the disk.
 */
class DriveScanLimitTest extends TestCase
{
    protected string $workingDirectory;

    protected string $objectStoreDirectory;

    protected function setUp(): void
    {
        $this->workingDirectory = IsolatedProcess::createWorkingDirectory('drive-scan-limit-test');
        $this->objectStoreDirectory = $this->workingDirectory . '/store';
        mkdir($this->objectStoreDirectory, 0777, true);
    }

    protected function tearDown(): void
    {
        IsolatedProcess::removeWorkingDirectory($this->workingDirectory);
    }

    protected function createScanner(array $clamscanSettings): ClamscanDriveMalwareScannerService
    {
        return new class ($clamscanSettings) extends ClamscanDriveMalwareScannerService {
            public function __construct(protected array $testClamscanSettings)
            {
            }

            protected function getClamscanSettings(): array
            {
                return $this->testClamscanSettings;
            }

            protected function findLegacyCommandSetting(): string
            {
                return '';
            }
        };
    }

    /** A stand-in for clamscan: a limit finding for a file marked BIG, a malware finding for EICAR, clean otherwise */
    protected function writeFakeScanner(): string
    {
        $fakeScannerPath = $this->workingDirectory . '/fake-clamscan';
        file_put_contents($fakeScannerPath, "#!/bin/sh\nfor last; do :; done\ngrep -q BIG \"\$last\" && { echo \"\$last: Heuristics.Limits.Exceeded.MaxFileSize FOUND\"; exit 1; }\ngrep -q EICAR \"\$last\" && { echo \"\$last: Eicar FOUND\"; exit 1; }\nexit 0\n");
        chmod($fakeScannerPath, 0755);
        return $fakeScannerPath;
    }

    protected function createBlob(string $state, ?string $stateReason, int $sizeBytes = 100, ?string $stateReasonCode = null, ?int $scanLimitBytes = null): DriveBlob
    {
        $driveBlob = new class () extends DriveBlob {
            /** @var string[] */
            public array $savedProperties = [];

            public function updatePartialIgnoringRights(string ...$propertyNames): static
            {
                $this->savedProperties = $propertyNames;
                return $this;
            }
        };
        $driveBlob->id = random_int(1, 1000000);
        $driveBlob->driveSpaceId = 7;
        $driveBlob->state = $state;
        $driveBlob->stateReason = $stateReason;
        $driveBlob->stateReasonCode = $stateReasonCode;
        $driveBlob->scanLimitBytes = $scanLimitBytes;
        $driveBlob->sizeBytes = $sizeBytes;
        $driveBlob->sha256 = null;
        $driveBlob->contentType = 'application/octet-stream';
        return $driveBlob;
    }

    protected function createScannersService(?int $maxScannableBytes, int $scanScratchBytes): DriveMalwareScannersService
    {
        return new class ($maxScannableBytes, $scanScratchBytes) extends DriveMalwareScannersService {
            public function __construct(protected ?int $testMaxScannableBytes, protected int $testScanScratchBytes)
            {
            }

            public function findMaxScannableFileBytes(): ?int
            {
                return $this->testMaxScannableBytes;
            }

            public function findScanScratchBytes(): int
            {
                return $this->testScanScratchBytes;
            }
        };
    }

    /** The blob service on a filesystem store that counts whole-file downloads and scans */
    protected function createBlobsService(DriveMalwareScannersService $driveMalwareScannersService, ?int $localScratchBytes): DriveBlobsService
    {
        $objectStorage = new class ($this->objectStoreDirectory) extends FilesystemObjectStorage {
            public int $savedToFileCount = 0;

            public function saveObjectToFile(string $key, string $filePath): bool
            {
                $this->savedToFileCount++;
                return parent::saveObjectToFile($key, $filePath);
            }
        };
        return new class ($objectStorage, $driveMalwareScannersService, $localScratchBytes) extends DriveBlobsService {
            public int $scanCount = 0;

            public function __construct(
                public ObjectStorage $testObjectStorage,
                protected DriveMalwareScannersService $testDriveMalwareScannersService,
                protected ?int $testLocalScratchBytes
            ) {
            }

            public function getObjectStorage(): ObjectStorage
            {
                return $this->testObjectStorage;
            }

            public function getDriveMalwareScannersService(): DriveMalwareScannersService
            {
                return $this->testDriveMalwareScannersService;
            }

            public function findLocalScratchBytes(): ?int
            {
                return $this->testLocalScratchBytes;
            }

            public function findReleasedBlobBySha256(int $driveSpaceId, string $sha256): ?DriveBlob
            {
                return null;
            }

            public function scanFile(string $filePath): DriveScanResult
            {
                $this->scanCount++;
                return DriveScanResult::create(DriveScanResult::OUTCOME_CLEAN);
            }
        };
    }

    protected function storeObject(string $key, string $content): void
    {
        file_put_contents($this->objectStoreDirectory . '/' . $key, $content);
    }

    public function testALimitFindingIsTooLargeWithTheLimitNotMalware(): void
    {
        $clamscanDriveMalwareScannerService = $this->createScanner(['binary' => $this->writeFakeScanner(), 'maxFileSize' => '1M', 'maxScanSize' => '2M', 'timeoutSeconds' => 20]);
        $bigFilePath = $this->workingDirectory . '/big.bin';
        file_put_contents($bigFilePath, 'BIG');

        $tooLarge = $clamscanDriveMalwareScannerService->scanFile($bigFilePath);
        self::assertSame(DriveScanResult::OUTCOME_TOO_LARGE, $tooLarge->outcome);
        self::assertStringStartsWith(DriveBlob::STATE_REASON_SCAN_LIMIT_PREFIX, (string)$tooLarge->detail);
        self::assertStringContainsString('limit 1048576 bytes', (string)$tooLarge->detail);
        self::assertSame(1048576, $tooLarge->scanLimitBytes);
        self::assertSame(DriveBlob::STATE_REASON_CODE_SCAN_TOO_LARGE, $tooLarge->findStateReasonCode());

        $eicarFilePath = $this->workingDirectory . '/eicar.bin';
        file_put_contents($eicarFilePath, 'EICAR');
        $infected = $clamscanDriveMalwareScannerService->scanFile($eicarFilePath);
        self::assertSame(DriveScanResult::OUTCOME_INFECTED, $infected->outcome);
        self::assertSame(DriveBlob::STATE_REASON_CODE_SCAN_INFECTED, $infected->findStateReasonCode());
    }

    public function testTheScanLimitIsTheSmallerOfTheTwoClamscanLimits(): void
    {
        self::assertSame(256 * 1024 ** 2, $this->createScanner(['maxFileSize' => '256M', 'maxScanSize' => '4000M'])->findMaxScannableFileBytes());
        self::assertSame(1024 ** 3, $this->createScanner(['maxFileSize' => '2G', 'maxScanSize' => '1024M'])->findMaxScannableFileBytes());
        // unset: clamscan's own defaults (100M / 400M)
        self::assertSame(100 * 1024 ** 2, $this->createScanner([])->findMaxScannableFileBytes());
        self::assertSame(400 * 1024 ** 2, $this->createScanner([])->findScanScratchBytes());
        self::assertSame(1536, ClamscanDriveMalwareScannerService::parseSizeBytes('1536'));
        self::assertSame(3 * 1024, ClamscanDriveMalwareScannerService::parseSizeBytes('3k'));
        self::assertNull(ClamscanDriveMalwareScannerService::parseSizeBytes('a lot'));
    }

    /** The code decides, never the readable text: a too-large block is BLOCKED, a finding stays INFECTED */
    public function testAScanLimitBlockIsReadFromTheCodeNotFromTheText(): void
    {
        $scanLimitBlob = $this->createBlob(DriveBlob::STATE_BLOCKED, 'any wording', 1073741824, DriveBlob::STATE_REASON_CODE_SCAN_TOO_LARGE, 268435456);
        self::assertTrue($scanLimitBlob->isBlockedByScanLimit());
        self::assertSame(DriveBlob::SCAN_STATUS_BLOCKED, $scanLimitBlob->findScanStatus());

        // a limit finding stored before the code (blob 5290 on dev) is classified by the data update, not by its text
        $uncodedBlob = $this->createBlob(DriveBlob::STATE_BLOCKED, 'malware: x: Heuristics.Limits.Exceeded.MaxFileSize FOUND');
        self::assertFalse($uncodedBlob->isBlockedByScanLimit());

        $infectedBlob = $this->createBlob(DriveBlob::STATE_BLOCKED, 'malware: y: Eicar-Signature FOUND', 100, DriveBlob::STATE_REASON_CODE_SCAN_INFECTED);
        self::assertFalse($infectedBlob->isBlockedByScanLimit());
        self::assertSame(DriveBlob::SCAN_STATUS_INFECTED, $infectedBlob->findScanStatus());

        $typePolicyBlob = $this->createBlob(DriveBlob::STATE_BLOCKED, 'refused', 100, DriveBlob::STATE_REASON_CODE_TYPE_POLICY);
        self::assertSame(DriveBlob::SCAN_STATUS_BLOCKED, $typePolicyBlob->findScanStatus());
    }

    /** @return string[] the validation messages on one property of a blob (none = valid) */
    protected function findViolationMessagesOf(DriveBlob $driveBlob, string $propertyName): array
    {
        $validationErrors = null;
        $validation = $driveBlob->validate($validationErrors, depth: 1);
        if ($validation === true || $validation === false) {
            return [];
        }
        $messages = [];
        foreach ($validation->getElements() as $validationError) {
            foreach ($validationError->getElements() as $validationResult) {
                if ($validationResult->propertyName === $propertyName) {
                    $messages[] = (string)$validationResult->errorMessage;
                }
            }
        }
        return $messages;
    }

    /** `stateReasonCode` takes only the listed codes (Choice), never a free string */
    public function testTheStateReasonCodeTakesOnlyTheListedCodes(): void
    {
        self::assertCount(8, DriveBlob::STATE_REASON_CODES);
        foreach (DriveBlob::STATE_REASON_CODES as $stateReasonCode) {
            $validBlob = $this->createBlob(DriveBlob::STATE_BLOCKED, 'reason', 100, $stateReasonCode);
            $validBlob->storageKey = 'blob-valid';
            self::assertSame([], $this->findViolationMessagesOf($validBlob, 'stateReasonCode'), $stateReasonCode);
        }
        $uncodedBlob = $this->createBlob(DriveBlob::STATE_RELEASED, null);
        $uncodedBlob->storageKey = 'blob-uncoded';
        self::assertSame([], $this->findViolationMessagesOf($uncodedBlob, 'stateReasonCode'), 'null stays allowed');

        $freeTextBlob = $this->createBlob(DriveBlob::STATE_BLOCKED, 'reason', 100, 'too large for the scan');
        $freeTextBlob->storageKey = 'blob-free-text';
        self::assertNotSame([], $this->findViolationMessagesOf($freeTextBlob, 'stateReasonCode'));
    }

    /**
     * A finding (SCAN_INFECTED, e.g. the Eicar blob 5225 on dev) never goes back to the scan, however large the limit:
     * the rescan mark refuses it before any write, and the code that marks the blob is the code, not the text
     * (`findBlobsBlockedByScanLimit()` asks for `stateReasonCode = SCAN_TOO_LARGE` in SQL).
     */
    public function testAFindingNeverGoesBackToTheScan(): void
    {
        $driveBlobsService = $this->createBlobsService($this->createScannersService(PHP_INT_MAX, 0), null);
        $infectedBlob = $this->createBlob(DriveBlob::STATE_BLOCKED, 'malware: /tmp/drive-ingest-x: Eicar-Test-Signature FOUND', 68, DriveBlob::STATE_REASON_CODE_SCAN_INFECTED);
        // even a readable text that mentions the limit finding does not make it a limit block
        $mixedTextBlob = $this->createBlob(DriveBlob::STATE_BLOCKED, 'malware: Heuristics.Limits.Exceeded and Eicar FOUND', 68, DriveBlob::STATE_REASON_CODE_SCAN_INFECTED);

        self::assertFalse($infectedBlob->isBlockedByScanLimit());
        self::assertFalse($mixedTextBlob->isBlockedByScanLimit());
        self::assertFalse($driveBlobsService->markScanLimitBlockForRescan($infectedBlob));
        self::assertFalse($driveBlobsService->markScanLimitBlockForRescan($mixedTextBlob));
        self::assertSame(DriveBlob::STATE_BLOCKED, $infectedBlob->state);
        self::assertSame([], $infectedBlob->savedProperties);
    }

    public function testAFileAboveTheLimitIsHashedFromTheStoreAndLockedWithoutADownload(): void
    {
        $content = random_bytes(3000);
        $this->storeObject('blob-big', $content);
        $driveBlobsService = $this->createBlobsService($this->createScannersService(1000, 1000), 1000000);
        $driveBlob = $this->createBlob(DriveBlob::STATE_PENDING, null, 3000);
        $driveBlob->storageKey = 'blob-big';

        $ingestedBlob = $driveBlobsService->ingestBlob($driveBlob);

        self::assertSame(DriveBlob::STATE_BLOCKED, $ingestedBlob->state);
        self::assertTrue($ingestedBlob->isBlockedByScanLimit());
        self::assertSame(DriveBlob::STATE_REASON_CODE_SCAN_TOO_LARGE, $ingestedBlob->stateReasonCode);
        self::assertSame(1000, $ingestedBlob->scanLimitBytes);
        self::assertContains('stateReasonCode', $ingestedBlob->savedProperties);
        self::assertContains('scanLimitBytes', $ingestedBlob->savedProperties);
        self::assertStringContainsString('file 3000 bytes', (string)$ingestedBlob->stateReason);
        self::assertSame(hash('sha256', $content), $ingestedBlob->sha256);
        self::assertSame(0, $driveBlobsService->getObjectStorage()->savedToFileCount, 'never fetched to the local disk');
        self::assertSame(0, $driveBlobsService->scanCount);
    }

    public function testAFileThatNeedsMoreRoomThanTheWorkerHasIsRefusedBeforeTheDownload(): void
    {
        $this->storeObject('blob-room', str_repeat('x', 800));
        $driveBlobsService = $this->createBlobsService($this->createScannersService(10000, 500), 1000);
        $driveBlob = $this->createBlob(DriveBlob::STATE_PENDING, null, 800);
        $driveBlob->storageKey = 'blob-room';

        $ingestedBlob = $driveBlobsService->ingestBlob($driveBlob);

        self::assertSame(DriveBlob::STATE_SCAN_FAILED, $ingestedBlob->state);
        self::assertStringStartsWith(DriveBlob::STATE_REASON_SCAN_FAILED_PREFIX . ': not enough local room', (string)$ingestedBlob->stateReason);
        self::assertStringContainsString('needs 1300 bytes, the worker has 1000', (string)$ingestedBlob->stateReason);
        self::assertSame(DriveBlob::STATE_REASON_CODE_SCAN_NO_LOCAL_ROOM, $ingestedBlob->stateReasonCode);
        self::assertSame(0, $driveBlobsService->getObjectStorage()->savedToFileCount);
    }

    public function testAFileWithinTheLimitAndTheRoomIsFetchedOnceAndScanned(): void
    {
        $this->storeObject('blob-small', 'hello');
        $driveBlobsService = $this->createBlobsService($this->createScannersService(10000, 500), 100000);
        $driveBlob = $this->createBlob(DriveBlob::STATE_PENDING, null, 5);
        $driveBlob->storageKey = 'blob-small';

        $ingestedBlob = $driveBlobsService->ingestBlob($driveBlob);

        self::assertSame(DriveBlob::STATE_RELEASED, $ingestedBlob->state);
        self::assertNull($ingestedBlob->stateReasonCode);
        self::assertSame(10000, $ingestedBlob->scanLimitBytes);
        self::assertSame(1, $driveBlobsService->getObjectStorage()->savedToFileCount);
        self::assertSame(1, $driveBlobsService->scanCount);
    }

    public function testTheMaintenanceRescansOnlyBlobsTheRaisedLimitAllows(): void
    {
        // what the query hands back (it keeps only SCAN_TOO_LARGE blobs the current limit allows, limit lower or unknown)
        $blockedBlobs = new DriveBlobs();
        $unknownLimitBlob = $this->createBlob(DriveBlob::STATE_BLOCKED, 'too large', 1500, DriveBlob::STATE_REASON_CODE_SCAN_TOO_LARGE);
        $raisedBlob = $this->createBlob(DriveBlob::STATE_BLOCKED, 'too large', 1500, DriveBlob::STATE_REASON_CODE_SCAN_TOO_LARGE, 1000);
        $blockedBlobs->add($unknownLimitBlob);
        $blockedBlobs->add($raisedBlob);
        $driveBlobsService = new class ($blockedBlobs, $this->createScannersService(2000, 0)) extends DriveBlobsService {
            /** @var int[] */
            public array $movedBlobIds = [];

            public ?int $askedMaxScannableBytes = null;

            public function __construct(protected DriveBlobs $testBlockedBlobs, protected DriveMalwareScannersService $testDriveMalwareScannersService)
            {
            }

            public function getDriveMalwareScannersService(): DriveMalwareScannersService
            {
                return $this->testDriveMalwareScannersService;
            }

            public function findBlobsBlockedByScanLimit(int $maxScannableBytes, int $limit = 100): DriveBlobs
            {
                $this->askedMaxScannableBytes = $maxScannableBytes;
                return $this->testBlockedBlobs;
            }

            public function markScanLimitBlockForRescan(DriveBlob $driveBlob): bool
            {
                $this->movedBlobIds[] = (int)$driveBlob->id;
                return true;
            }
        };
        $driveMaintenanceService = new class ($driveBlobsService) extends DriveMaintenanceService {
            public function __construct(protected DriveBlobsService $testDriveBlobsService)
            {
            }

            protected function getDriveBlobsService(): DriveBlobsService
            {
                return $this->testDriveBlobsService;
            }
        };

        $dryRunLines = $driveMaintenanceService->rescanBlobsBlockedByScanLimit(true);
        self::assertSame([], $driveBlobsService->movedBlobIds);
        self::assertStringContainsString('would put 2 blob(s)', (string)end($dryRunLines));

        $resultLines = $driveMaintenanceService->rescanBlobsBlockedByScanLimit(false);
        self::assertSame(2000, $driveBlobsService->askedMaxScannableBytes);
        self::assertSame([(int)$unknownLimitBlob->id, (int)$raisedBlob->id], $driveBlobsService->movedBlobIds);
        self::assertStringContainsString('scan limit unknown, the limit is now 2000', $resultLines[0]);
        self::assertStringContainsString('scan limit 1000, the limit is now 2000', $resultLines[1]);
        self::assertStringContainsString('put 2 blob(s)', (string)end($resultLines));
    }
}
