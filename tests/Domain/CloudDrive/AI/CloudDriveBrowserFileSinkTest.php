<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\AI;

use DDD\Domain\AI\Entities\Browser\Files\BrowserFileSinkContext;
use DDD\Domain\AI\Entities\Browser\Files\BrowserFilesToStore;
use DDD\Domain\AI\Entities\Browser\Files\BrowserFileToStore;
use DDD\Domain\AI\Entities\Browser\Files\BrowserStoredFile;
use DDD\Domain\AI\Entities\Browser\Files\BrowserStoredFiles;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\AI\Browser\CloudDriveBrowserFileSinkService;
use DDD\Infrastructure\Base\DateTime\DateTime;
use DDD\Infrastructure\Exceptions\InternalErrorException;
use DDD\Infrastructure\Untrusted\UntrustedContentHeaders;
use DDD\Modules\CloudDrive\CloudDriveModule;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * The drive's browser file sink: stores everything (no type refusal, an SVG as it came), keeps the browser's folders
 * when they are safe paths of the own drive, sends a file from the disk in parts without holding it in memory
 */
class CloudDriveBrowserFileSinkTest extends TestCase
{
    public const string PNG_BYTES_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    protected ?string $temporaryFilePath = null;

    protected function tearDown(): void
    {
        if ($this->temporaryFilePath !== null) {
            @unlink($this->temporaryFilePath);
        }
    }

    public function testTheSinkRegistersOnlyBesideTheBrowserAndTheAgent(): void
    {
        $namespacesRequiringClasses = CloudDriveModule::getNamespacesRequiringClasses();
        $sinkClassName = CloudDriveBrowserFileSinkService::class;
        $requiredClassNames = [];
        foreach ($namespacesRequiringClasses as $namespacePrefix => $requiredClassName) {
            if (str_starts_with($sinkClassName, $namespacePrefix)) {
                $requiredClassNames[] = $requiredClassName;
            }
        }
        self::assertContains(CloudDriveModule::BROWSER_FILE_SINK_CLASS, $requiredClassNames);
        self::assertContains(CloudDriveModule::AGENTS_PACKAGE_CLASS, $requiredClassNames);
        self::assertSame('DDD\\Domain\\AI\\Services\\Browser\\BrowserFileSink', CloudDriveModule::BROWSER_FILE_SINK_CLASS);
    }

    public function testATokenFileThatIsJsonIsTakenUnderItsFixedName(): void
    {
        $browserFileSinkService = new CloudDriveBrowserFileSinkService();
        $browserFileToStore = $this->createFile('design-tokens', 'tokens.txt', '{"colors":{"primary":"#123456"}}');
        $contentType = $browserFileSinkService->detectContentType($browserFileToStore);
        self::assertSame('application/json', $contentType);
        self::assertSame('web/example.com/design-tokens.json', $browserFileSinkService->buildDrivePath($browserFileToStore, $contentType));
    }

    public function testNoFileTypeIsRefusedAndEveryNameIsKept(): void
    {
        $browserFileSinkService = new CloudDriveBrowserFileSinkService();
        self::assertFalse(method_exists($browserFileSinkService, 'findRefusalReason'), 'the sink has no type gate');
        $files = [
            'page.html' => '<!doctype html><html><body><script>alert(1)</script></body></html>',
            'logo.svg' => '<svg xmlns="http://www.w3.org/2000/svg" onload="x()"><script>alert(1)</script></svg>',
            'report.pdf' => '%PDF-1.7 fake',
            'setup.exe' => "MZ\x90\x00\x03\x00\x00\x00",
            'logo.png' => (string)base64_decode(self::PNG_BYTES_BASE64),
        ];
        foreach ($files as $fileName => $bytes) {
            $browserFileToStore = $this->createFile('download', $fileName, $bytes);
            $contentType = $browserFileSinkService->detectContentType($browserFileToStore);
            self::assertSame('web/example.com/assets/' . $fileName, $browserFileSinkService->buildDrivePath($browserFileToStore, $contentType), $fileName . ' keeps its folder and name');
        }
        self::assertSame('image/png', $browserFileSinkService->detectContentType($this->createFile('download', 'logo.svg', (string)base64_decode(self::PNG_BYTES_BASE64))), 'the type comes from the bytes, never from the name');
        self::assertSame('application/pdf', $browserFileSinkService->detectContentType($this->createFile('download', 'x.png', '%PDF-1.7 fake')));
        foreach (['text/html', 'image/svg+xml', 'application/pdf', 'application/x-dosexec', 'application/javascript'] as $activeContentType) {
            self::assertFalse(UntrustedContentHeaders::isInlineContentType($activeContentType), $activeContentType . ' is delivered only as a download');
        }
    }

    public function testTheBrowsersFoldersAreKeptWhenTheyAreSafePaths(): void
    {
        $browserFileSinkService = new CloudDriveBrowserFileSinkService();
        foreach (['web/example.com', 'web/example.com/pages/about-us', 'web/example.com/files', 'research/Förderung 2027'] as $safeFolder) {
            $browserFileToStore = $this->createFile('download', 'a.pdf', '%PDF-1.7');
            $browserFileToStore->targetFolder = $safeFolder;
            self::assertSame($safeFolder, $browserFileSinkService->buildTargetFolder($browserFileToStore));
        }
        foreach (['../etc', 'web/../../etc', '/etc', 'web//x', 'web/.hidden', 'web/..', ''] as $unsafeFolder) {
            $browserFileToStore = $this->createFile('download', 'a.pdf', '%PDF-1.7');
            $browserFileToStore->targetFolder = $unsafeFolder;
            $browserFileToStore->pageUrl = 'https://www.Shop.example.org/about';
            self::assertSame('web/shop.example.org', $browserFileSinkService->buildTargetFolder($browserFileToStore), 'unsafe: ' . $unsafeFolder);
        }
    }

    public function testANameIsMadeSafeAndGetsTheExtensionOfItsType(): void
    {
        $browserFileSinkService = new CloudDriveBrowserFileSinkService();
        self::assertSame('web/example.com/assets/passwd', $browserFileSinkService->buildDrivePath($this->createFile('download', '../../passwd', 'x'), 'text/plain'));
        self::assertSame('web/example.com/assets/logo-original.png', $browserFileSinkService->buildDrivePath($this->createFile('logo', 'logo-original', 'x'), 'image/png'));
        self::assertSame('web/example.com/assets/download', $browserFileSinkService->buildDrivePath($this->createFile('download', 'download', 'x'), 'application/x-unknown'), 'an unknown type keeps the bare name');
        self::assertStringStartsWith('Browser (download) from https://example.com/assets/a.pdf; written by a third-party web page', $browserFileSinkService->buildVersionComment($this->createFile('download', 'a.pdf', 'x')));
    }

    public function testAFileOnTheDiskIsSentInPartsWithFlatMemory(): void
    {
        $this->temporaryFilePath = $this->writeTemporaryFile(5 * 1048576 + 123);
        $browserFileToStore = new BrowserFileToStore();
        $browserFileToStore->setSourceFilePath($this->temporaryFilePath);
        $recordingUploadDriveBlobsService = new RecordingUploadDriveBlobsService();

        (new CloudDriveBrowserFileSinkService())->sendContent($recordingUploadDriveBlobsService, $this->createBlob(5 * 1048576 + 123, 'upload-1'), $browserFileToStore);

        self::assertSame([1 => 1048576, 2 => 1048576, 3 => 1048576, 4 => 1048576, 5 => 1048576, 6 => 123], $recordingUploadDriveBlobsService->partLengths);
        self::assertSame('AABBCCDDEEFF', $recordingUploadDriveBlobsService->partContent, 'the parts in order, each with its own bytes');
        self::assertLessThan(4 * 1048576, $recordingUploadDriveBlobsService->peakMemoryGrowth, 'a part waits on the disk, the file never sits in memory');
        self::assertNull($recordingUploadDriveBlobsService->failedReason);
    }

    public function testSmallContentGoesInOneStream(): void
    {
        $recordingUploadDriveBlobsService = new RecordingUploadDriveBlobsService();

        (new CloudDriveBrowserFileSinkService())->sendContent($recordingUploadDriveBlobsService, $this->createBlob(5, null), $this->createFile('download', 'a.txt', 'hello'));

        self::assertSame('hello', $recordingUploadDriveBlobsService->wholeContent);
        self::assertSame([], $recordingUploadDriveBlobsService->partLengths);
    }

    public function testAFailedPartMarksTheBlobFailedAndGoesOn(): void
    {
        $this->temporaryFilePath = $this->writeTemporaryFile(3 * 1048576);
        $browserFileToStore = new BrowserFileToStore();
        $browserFileToStore->setSourceFilePath($this->temporaryFilePath);
        $recordingUploadDriveBlobsService = new RecordingUploadDriveBlobsService();
        $recordingUploadDriveBlobsService->failingPartNumber = 2;

        $noWaitBrowserFileSinkService = new NoWaitCloudDriveBrowserFileSinkService();

        try {
            $noWaitBrowserFileSinkService->sendContent($recordingUploadDriveBlobsService, $this->createBlob(3 * 1048576, 'upload-1'), $browserFileToStore);
            self::fail('the failure reaches the caller');
        } catch (InternalErrorException $internalErrorException) {
            self::assertSame('the store dropped the part', $internalErrorException->getMessage());
        }
        self::assertStringContainsString('the store dropped the part', (string)$recordingUploadDriveBlobsService->failedReason);
        self::assertStringContainsString('<- RuntimeException: Interrupted system call', (string)$recordingUploadDriveBlobsService->failedReason, 'the cause behind the client message is kept');
        self::assertSame(count(CloudDriveBrowserFileSinkService::PART_RETRY_DELAYS_SECONDS) + 1, $recordingUploadDriveBlobsService->partAttempts[2], 'sent again after every pause, then given up');
        self::assertSame(CloudDriveBrowserFileSinkService::PART_RETRY_DELAYS_SECONDS, $noWaitBrowserFileSinkService->waitedSeconds);
        self::assertArrayNotHasKey(3, $recordingUploadDriveBlobsService->partAttempts, 'no part after the failed one');
    }

    public function testAPartThatFailsOnceIsSentAgainAndTheFileGoesThrough(): void
    {
        $this->temporaryFilePath = $this->writeTemporaryFile(3 * 1048576);
        $browserFileToStore = new BrowserFileToStore();
        $browserFileToStore->setSourceFilePath($this->temporaryFilePath);
        $recordingUploadDriveBlobsService = new RecordingUploadDriveBlobsService();
        $recordingUploadDriveBlobsService->failingPartNumber = 2;
        $recordingUploadDriveBlobsService->failuresOfFailingPart = 1;
        $noWaitBrowserFileSinkService = new NoWaitCloudDriveBrowserFileSinkService();

        $noWaitBrowserFileSinkService->sendContent($recordingUploadDriveBlobsService, $this->createBlob(3 * 1048576, 'upload-1'), $browserFileToStore);

        self::assertSame([1 => 1048576, 2 => 1048576, 3 => 1048576], $recordingUploadDriveBlobsService->partLengths);
        self::assertSame('AABBCC', $recordingUploadDriveBlobsService->partContent, 'the repeated part carries its own bytes from the start');
        self::assertSame([1 => 1, 2 => 2, 3 => 1], $recordingUploadDriveBlobsService->partAttempts);
        self::assertSame([CloudDriveBrowserFileSinkService::PART_RETRY_DELAYS_SECONDS[0]], $noWaitBrowserFileSinkService->waitedSeconds);
        self::assertNull($recordingUploadDriveBlobsService->failedReason);
    }

    public function testWithoutAnAgentSpaceNothingIsStoredOrFound(): void
    {
        $browserFileSinkService = new CloudDriveBrowserFileSinkService();
        $browserStoredFile = $browserFileSinkService->storeFile($this->createFile('download', 'a.pdf', '%PDF'), new BrowserFileSinkContext());
        self::assertSame(BrowserStoredFile::STATE_REFUSED, $browserStoredFile->getState());
        self::assertStringContainsString('no agent space', (string)$browserStoredFile->refusalReason);
        $browserFilesToStore = new BrowserFilesToStore();
        $browserFileToStore = $this->createFile('download', 'a.pdf', '%PDF');
        $browserFileToStore->sha256 = str_repeat('a', 64);
        $browserFilesToStore->add($browserFileToStore);
        self::assertSame(0, $browserFileSinkService->findStoredFiles($browserFilesToStore, new BrowserFileSinkContext())->count());
    }

    public function testTheStateOfAFileFollowsItsBlob(): void
    {
        $browserFileSinkService = new CloudDriveBrowserFileSinkService();
        $expectedStates = [
            DriveBlob::STATE_RELEASED => BrowserStoredFile::STATE_STORED,
            DriveBlob::STATE_PENDING => BrowserStoredFile::STATE_SCAN_PENDING,
            DriveBlob::STATE_STAGED => BrowserStoredFile::STATE_SCAN_PENDING,
            DriveBlob::STATE_SCAN_FAILED => BrowserStoredFile::STATE_SCAN_PENDING,
            DriveBlob::STATE_FAILED => BrowserStoredFile::STATE_FAILED,
        ];
        foreach ($expectedStates as $blobState => $expectedState) {
            $driveBlob = $this->createBlob(5, null);
            $driveBlob->state = $blobState;
            $browserStoredFile = $browserFileSinkService->buildStateOfBlob('web/example.com/files/a.pdf', $driveBlob);
            self::assertSame($expectedState, $browserStoredFile->getState(), $blobState);
            self::assertSame('web/example.com/files/a.pdf', $browserStoredFile->path, $blobState . ' keeps the path');
        }
        self::assertSame(BrowserStoredFile::STATE_STORED, $browserFileSinkService->buildStateOfBlob('a.pdf', null)->getState(), 'unchanged content');

        $infectedBlob = $this->createBlob(5, null);
        $infectedBlob->state = DriveBlob::STATE_BLOCKED;
        $infectedBlob->stateReason = 'Eicar-Test-Signature';
        $quarantinedFile = $browserFileSinkService->buildStateOfBlob('a.pdf', $infectedBlob);
        self::assertSame(BrowserStoredFile::STATE_QUARANTINED, $quarantinedFile->getState());
        self::assertStringContainsString('Eicar-Test-Signature', (string)$quarantinedFile->refusalReason);

        // a new row carries the limit; an old row (code set by the data update) does not
        foreach ([[268435456, 'limit 256 MB, file 1 GB'], [null, '(file 1 GB)']] as [$scanLimitBytes, $expectedSizes]) {
            $tooLargeBlob = $this->createBlob(1073741824, null);
            $tooLargeBlob->state = DriveBlob::STATE_BLOCKED;
            $tooLargeBlob->stateReasonCode = DriveBlob::STATE_REASON_CODE_SCAN_TOO_LARGE;
            $tooLargeBlob->scanLimitBytes = $scanLimitBytes;
            $tooLargeBlob->stateReason = DriveBlob::buildScanLimitReason($scanLimitBytes, 1073741824);
            $lockedFile = $browserFileSinkService->buildStateOfBlob('web/example.com/files/large.dat', $tooLargeBlob);
            self::assertSame(BrowserStoredFile::STATE_LOCKED, $lockedFile->getState(), 'stored and locked, not failed and not a find');
            self::assertStringStartsWith('stored but locked: too large for the malware scan', (string)$lockedFile->refusalReason);
            self::assertStringContainsString($expectedSizes, (string)$lockedFile->refusalReason);
            self::assertStringNotContainsString('found', (string)$lockedFile->refusalReason, 'no finding is claimed');
        }

        $policyBlob = $this->createBlob(5, null);
        $policyBlob->state = DriveBlob::STATE_BLOCKED;
        $policyBlob->stateReason = DriveBlob::STATE_REASON_TYPE_POLICY_PREFIX . 'programs are not taken here';
        self::assertSame(BrowserStoredFile::STATE_FAILED, $browserFileSinkService->buildStateOfBlob('a.exe', $policyBlob)->getState(), 'the drive\'s policy is a reason, not a quarantine');
    }

    public function testTheCurrentStatesOfStoredFilesAreReadFromTheDrive(): void
    {
        $browserFileSinkService = new FixedNodesCloudDriveBrowserFileSinkService();
        $browserFileSinkService->fixedDriveSpace = (new ReflectionClass(DriveSpace::class))->newInstanceWithoutConstructor();
        $statesByPath = [
            'web/example.com/files/clean.pdf' => [DriveBlob::STATE_RELEASED, null],
            'web/example.com/files/waiting.pdf' => [DriveBlob::STATE_PENDING, null],
            'web/example.com/files/infected.pdf' => [DriveBlob::STATE_BLOCKED, 'malware: Eicar-Test-Signature FOUND'],
        ];
        $nodeId = 1;
        foreach ($statesByPath as $drivePath => [$blobState, $stateReason]) {
            $driveNode = $this->createNode();
            $driveNode->id = $nodeId;
            $driveNode->latestVersionId = $nodeId;
            $driveBlob = $this->createBlob(5, null);
            $driveBlob->state = $blobState;
            $driveBlob->stateReason = $stateReason;
            $browserFileSinkService->nodesByPath[$drivePath] = $driveNode;
            $browserFileSinkService->blobsByNodeId[$nodeId] = $driveBlob;
            $nodeId++;
        }
        $trashedNode = $this->createNode();
        $trashedNode->id = $nodeId;
        $trashedNode->trashedAt = new DateTime();
        $browserFileSinkService->nodesByPath['web/example.com/files/trashed.pdf'] = $trashedNode;

        $browserStoredFiles = new BrowserStoredFiles();
        foreach (['clean.pdf', 'waiting.pdf', 'infected.pdf', 'trashed.pdf', 'gone.pdf', 'clean.pdf'] as $fileName) {
            $browserStoredFile = new BrowserStoredFile();
            $browserStoredFile->path = 'web/example.com/files/' . $fileName;
            $browserStoredFile->state = BrowserStoredFile::STATE_SCAN_PENDING;
            $browserStoredFiles->add($browserStoredFile);
        }
        $withoutPath = new BrowserStoredFile();
        $browserStoredFiles->add($withoutPath);

        $currentStates = $browserFileSinkService->findFileStates($browserStoredFiles, new BrowserFileSinkContext());

        self::assertSame(5, $currentStates->count(), 'one state per path: the repeated path and the file without a path are left out');
        self::assertSame(5, count($browserFileSinkService->lookedUpPaths), 'every path is looked up once');
        self::assertSame(BrowserStoredFile::STATE_STORED, $currentStates->findByPath('web/example.com/files/clean.pdf')?->getState());
        self::assertSame(BrowserStoredFile::STATE_SCAN_PENDING, $currentStates->findByPath('web/example.com/files/waiting.pdf')?->getState());
        $infectedFile = $currentStates->findByPath('web/example.com/files/infected.pdf');
        self::assertSame(BrowserStoredFile::STATE_QUARANTINED, $infectedFile?->getState());
        self::assertStringContainsString('Eicar-Test-Signature', (string)$infectedFile?->refusalReason);
        foreach (['trashed.pdf', 'gone.pdf'] as $fileName) {
            $goneFile = $currentStates->findByPath('web/example.com/files/' . $fileName);
            self::assertSame(BrowserStoredFile::STATE_FAILED, $goneFile?->getState(), $fileName);
            self::assertStringContainsString('no longer holds the file', (string)$goneFile?->refusalReason, $fileName);
        }
    }

    public function testWithoutAnOwnDriveNoStateIsRead(): void
    {
        $browserFileSinkService = new FixedNodesCloudDriveBrowserFileSinkService();
        $browserStoredFiles = new BrowserStoredFiles();
        $browserStoredFile = new BrowserStoredFile();
        $browserStoredFile->path = 'web/example.com/files/a.pdf';
        $browserStoredFiles->add($browserStoredFile);
        self::assertSame(0, $browserFileSinkService->findFileStates($browserStoredFiles, new BrowserFileSinkContext())->count());
        self::assertSame([], $browserFileSinkService->lookedUpPaths);
    }

    /** A node without the lazy-load set-up (it needs no repository here) */
    protected function createNode(): DriveNode
    {
        $driveNode = (new ReflectionClass(DriveNode::class))->newInstanceWithoutConstructor();
        $driveNode->latestVersionId = null;
        $driveNode->trashedAt = null;
        return $driveNode;
    }

    protected function createBlob(int $sizeBytes, ?string $multipartUploadId): DriveBlob
    {
        $driveBlob = new DriveBlob();
        $driveBlob->sizeBytes = $sizeBytes;
        $driveBlob->multipartUploadId = $multipartUploadId;
        return $driveBlob;
    }

    /** A file of 1 MB blocks of `A`, `B`, `C` …, the rest of the next letter */
    protected function writeTemporaryFile(int $sizeBytes): string
    {
        $temporaryFilePath = rtrim(sys_get_temp_dir(), '/') . '/clouddrive-sink-test-' . getmypid() . '.part';
        $fileHandle = fopen($temporaryFilePath, 'wb');
        for ($blockNumber = 0; $blockNumber * 1048576 < $sizeBytes; $blockNumber++) {
            fwrite($fileHandle, str_repeat(chr(65 + $blockNumber), min(1048576, $sizeBytes - $blockNumber * 1048576)));
        }
        fclose($fileHandle);
        return $temporaryFilePath;
    }

    protected function createFile(string $kind, string $fileName, string $bytes): BrowserFileToStore
    {
        $browserFileToStore = new BrowserFileToStore();
        $browserFileToStore->kind = $kind;
        $browserFileToStore->fileName = $fileName;
        $browserFileToStore->targetFolder = $kind === 'design-tokens' ? 'web/example.com' : 'web/example.com/assets';
        $browserFileToStore->sourceUrl = 'https://example.com/assets/' . $fileName;
        $browserFileToStore->setBytes($bytes);
        return $browserFileToStore;
    }
}
