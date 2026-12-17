<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents;

use DDD\Domain\AI\Entities\Browser\Files\BrowserFileSinkContext;
use DDD\Domain\AI\Entities\Browser\Files\BrowserFilesToStore;
use DDD\Domain\AI\Entities\Browser\Files\BrowserFileToStore;
use DDD\Domain\AI\Entities\Browser\Files\BrowserStoredFile;
use DDD\Domain\AI\Entities\Browser\Files\BrowserStoredFiles;
use DDD\Domain\CloudDrive\Entities\AI\Browser\DriveSinkWriteResult;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Settings\DriveServiceSettings;
use DDD\Domain\CloudDrive\Entities\Settings\DriveSystemFolderSettings;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceBadRequestException;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceUnavailableException;
use DDD\Domain\CloudDrive\Exceptions\DriveTenantUnavailableException;
use DDD\Domain\CloudDrive\Services\AI\Browser\CloudDriveBrowserFileSinkService;
use DDD\Domain\CloudDrive\Services\DriveServiceSettingsService;
use DDD\Domain\Common\Entities\Accounts\Account;
use DDD\Infrastructure\Base\DateTime\DateTime;
use DDD\Infrastructure\Exceptions\ForbiddenException;
use DDD\Infrastructure\Untrusted\UntrustedContentHeaders;
use DDD\Modules\CloudDrive\CloudDriveModule;
use DDD\Tests\CloudDrive\Unit\Agents\Support\FixedNodesCloudDriveBrowserFileSinkService;
use DDD\Tests\CloudDrive\Unit\Agents\Support\NoWaitCloudDriveBrowserFileSinkService;
use DDD\Tests\CloudDrive\Unit\Agents\Support\PendingWriteBrowserFileSinkService;
use DDD\Tests\CloudDrive\Unit\Agents\Support\RecordingDriveService;
use LogicException;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use stdClass;

/**
 * The drive's browser file sink, client side: stores everything (no type refusal, an SVG as it came), keeps the
 * browser's folders when they are safe paths of the own drive, sends a file from the disk part by part to the
 * service's byte routes (F3/F4) without holding it in memory, gives a failed upload up (F8), reads the states of its
 * files from the blob facts (D5)
 */
class CloudDriveBrowserFileSinkTest extends TestCase
{
    public const string PNG_BYTES_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    protected ?string $temporaryFilePath = null;

    protected ?RecordingDriveService $recordingDriveService = null;

    protected function tearDown(): void
    {
        if ($this->temporaryFilePath !== null) {
            @unlink($this->temporaryFilePath);
        }
        $this->recordingDriveService?->uninstall();
        parent::tearDown();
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
        foreach (['web/example.com', 'web/example.com/pages/about-us', 'web/example.com/files', 'research/Förderung 2027', 'web/.hidden', '.agent/web/example.com/pages/about-us', 'a/b', 'web/v1.2_final-'] as $safeFolder) {
            $browserFileToStore = $this->createFile('download', 'a.pdf', '%PDF-1.7');
            $browserFileToStore->targetFolder = $safeFolder;
            self::assertSame($safeFolder, $browserFileSinkService->buildTargetFolder($browserFileToStore));
        }
        foreach (['../etc', 'web/../../etc', '/etc', 'web//x', 'web/..', 'web/.', '.', '...', '.agent/../etc', 'web/ x', "web/a\nb", '', 'web/example.com.', 'web/example.com /x', 'research/Förderung 2027 /x', 'web/..hidden', 'web/. x'] as $unsafeFolder) {
            $browserFileToStore = $this->createFile('download', 'a.pdf', '%PDF-1.7');
            $browserFileToStore->targetFolder = $unsafeFolder;
            $browserFileToStore->pageUrl = 'https://www.Shop.example.org/about';
            self::assertSame('web/shop.example.org', $browserFileSinkService->buildTargetFolder($browserFileToStore), 'unsafe: ' . $unsafeFolder);
        }
    }

    public function testAFolderSegmentNeverEndsWithADotOrASpace(): void
    {
        foreach (['example.com.', 'example.com ', 'a.', 'a ', '.agent.', 'Förderung 2027 '] as $segment) {
            self::assertSame(0, preg_match(CloudDriveBrowserFileSinkService::FOLDER_SEGMENT_PATTERN, $segment), 'refused: "' . $segment . '"');
        }
        foreach (['example.com', 'a', '.agent', 'Förderung 2027', '_', str_repeat('a', 120), '.' . str_repeat('a', 119), str_repeat('ä', 120)] as $segment) {
            self::assertSame(1, preg_match(CloudDriveBrowserFileSinkService::FOLDER_SEGMENT_PATTERN, $segment), 'kept: "' . $segment . '"');
        }
        self::assertSame(0, preg_match(CloudDriveBrowserFileSinkService::FOLDER_SEGMENT_PATTERN, str_repeat('a', 121)), 'at most 120 characters');
        self::assertSame(0, preg_match(CloudDriveBrowserFileSinkService::FOLDER_SEGMENT_PATTERN, '.' . str_repeat('a', 120)), 'the leading dot counts');
    }

    public function testATargetInAnUnscannedSystemFolderIsRefusedBeforeAnyWrite(): void
    {
        $driveServiceSettings = new DriveServiceSettings();
        foreach ([['work', false], ['.agent', true], ['tmp', false]] as [$folderName, $isScanned]) {
            $driveSystemFolderSettings = new DriveSystemFolderSettings();
            $driveSystemFolderSettings->name = $folderName;
            $driveSystemFolderSettings->scan = $isScanned;
            $driveServiceSettings->systemFolders->add($driveSystemFolderSettings);
        }
        $browserFileSinkService = $this->buildSinkWithSettings(static fn(): DriveServiceSettings => $driveServiceSettings);

        foreach (['work/conversation-1/downloads', 'work', 'tmp/x'] as $unscannedFolder) {
            $browserFileToStore = $this->createFile('download', 'a.pdf', '%PDF-1.7');
            $browserFileToStore->targetFolder = $unscannedFolder;
            $browserStoredFile = $this->storeInSpace($browserFileSinkService, $browserFileToStore);
            self::assertSame(BrowserStoredFile::STATE_REFUSED, $browserStoredFile->getState(), $unscannedFolder);
            self::assertStringContainsString('without a malware scan', (string)$browserStoredFile->refusalReason);
            self::assertSame($unscannedFolder . '/a.pdf', $browserStoredFile->path);
        }
        foreach (['.agent/web/example.com', 'web/example.com', 'Work/x', 'research/work', 'workshop'] as $scannedFolder) {
            self::assertNull($browserFileSinkService->findUnscannedSystemFolderReason($scannedFolder . '/a.pdf'), $scannedFolder . ': scanned (names are exact, only the first segment counts)');
        }
    }

    public function testWithoutScanSettingsOnlyDotAgentCountsAsScanned(): void
    {
        $olderServiceSettings = new DriveServiceSettings();
        foreach (['work', '.agent', 'tmp'] as $folderName) {
            $driveSystemFolderSettings = new DriveSystemFolderSettings();
            $driveSystemFolderSettings->name = $folderName;
            $olderServiceSettings->systemFolders->add($driveSystemFolderSettings);
        }
        $olderServiceSink = $this->buildSinkWithSettings(static fn(): DriveServiceSettings => $olderServiceSettings);
        self::assertNotNull($olderServiceSink->findUnscannedSystemFolderReason('work/x/a.pdf'));
        self::assertNotNull($olderServiceSink->findUnscannedSystemFolderReason('tmp/a.pdf'), 'a configured folder without scan: not scanned');
        self::assertNull($olderServiceSink->findUnscannedSystemFolderReason('.agent/web/example.com/a.pdf'));

        $noSystemFoldersSink = $this->buildSinkWithSettings(static fn(): DriveServiceSettings => new DriveServiceSettings());
        self::assertNotNull($noSystemFoldersSink->findUnscannedSystemFolderReason('work/x/a.pdf'), 'work is refused unless the service names it scanned');

        $askedCount = 0;
        $unavailableSink = $this->buildSinkWithSettings(static function () use (&$askedCount): DriveServiceSettings {
            $askedCount++;
            throw new DriveServiceUnavailableException('the drive service does not answer');
        });
        self::assertNotNull($unavailableSink->findUnscannedSystemFolderReason('work/x/a.pdf'), 'settings unavailable: work is refused');
        self::assertNull($unavailableSink->findUnscannedSystemFolderReason('.agent/web/example.com/a.pdf'));
        self::assertNull($unavailableSink->findUnscannedSystemFolderReason('web/example.com/a.pdf'));
        self::assertSame(1, $askedCount, 'a failed read is not repeated at once');

        $workScannedSettings = new DriveServiceSettings();
        $scannedWorkSettings = new DriveSystemFolderSettings();
        $scannedWorkSettings->name = 'work';
        $scannedWorkSettings->scan = true;
        $workScannedSettings->systemFolders->add($scannedWorkSettings);
        self::assertNull($this->buildSinkWithSettings(static fn(): DriveServiceSettings => $workScannedSettings)->findUnscannedSystemFolderReason('work/x/a.pdf'), 'a service that scans work/ takes it');
    }

    public function testAFailedRefreshKeepsTheLastKnownUnscannedSystemFolders(): void
    {
        $unscannedTmpSettings = new DriveServiceSettings();
        $tmpFolderSettings = new DriveSystemFolderSettings();
        $tmpFolderSettings->name = 'tmp';
        $tmpFolderSettings->scan = false;
        $unscannedTmpSettings->systemFolders->add($tmpFolderSettings);
        $askedCount = 0;
        $refreshFailingSink = $this->buildSinkWithSettings(static function () use (&$askedCount, $unscannedTmpSettings): DriveServiceSettings {
            $askedCount++;
            if ($askedCount > 1) {
                throw new DriveServiceUnavailableException('the drive service does not answer');
            }
            return $unscannedTmpSettings;
        });

        self::assertNotNull($refreshFailingSink->findUnscannedSystemFolderReason('tmp/a.pdf'), 'read: tmp is not scanned');
        self::assertNotNull($refreshFailingSink->findUnscannedSystemFolderReason('tmp/a.pdf'), 'the refresh fails: the last known list still refuses tmp');
        self::assertNotNull($refreshFailingSink->findUnscannedSystemFolderReason('work/x/a.pdf'));
        self::assertNull($refreshFailingSink->findUnscannedSystemFolderReason('web/example.com/a.pdf'));
        self::assertSame(2, $askedCount, 'after the failure the service is not asked again within the retry window');
    }

    public function testAFolderBelowADotFolderKeepsItsPageSubfolders(): void
    {
        $browserFileSinkService = new CloudDriveBrowserFileSinkService();
        $browserFileToStore = $this->createFile('download', 'a.pdf', '%PDF-1.7');
        $browserFileToStore->targetFolder = '.agent/web/example.com/pages/about-us/';
        $browserFileToStore->pageUrl = 'https://example.com/about-us';
        self::assertSame('.agent/web/example.com/pages/about-us', $browserFileSinkService->buildTargetFolder($browserFileToStore), 'the downloads root of the browser (`AI.Browser.downloads.rootFolder`) with its page folder, not flattened');
        self::assertSame('.agent/web/example.com/pages/about-us/a.pdf', $browserFileSinkService->buildDrivePath($browserFileToStore, 'application/pdf'));
    }

    public function testANameIsMadeSafeAndGetsTheExtensionOfItsType(): void
    {
        $browserFileSinkService = new CloudDriveBrowserFileSinkService();
        self::assertSame('web/example.com/assets/passwd', $browserFileSinkService->buildDrivePath($this->createFile('download', '../../passwd', 'x'), 'text/plain'));
        self::assertSame('web/example.com/assets/logo-original.png', $browserFileSinkService->buildDrivePath($this->createFile('logo', 'logo-original', 'x'), 'image/png'));
        self::assertSame('web/example.com/assets/download', $browserFileSinkService->buildDrivePath($this->createFile('download', 'download', 'x'), 'application/x-unknown'), 'an unknown type keeps the bare name');
        self::assertStringStartsWith('Browser (download) from https://example.com/assets/a.pdf; written by a third-party web page', $browserFileSinkService->buildVersionComment($this->createFile('download', 'a.pdf', 'x')));
    }

    public function testALogoTheAgentUsesAtOnceIsNotWaitedForItIsScanPendingUntilReleased(): void
    {
        $writtenNode = new DriveNode();
        $writtenNode->id = 31;
        $browserFileSinkService = new PendingWriteBrowserFileSinkService($writtenNode);
        $browserFileSinkService->fixedDriveSpace = (new ReflectionClass(DriveSpace::class))->newInstanceWithoutConstructor();
        $browserFileSinkContext = new BrowserFileSinkContext();
        $browserFileSinkContext->agentSpaceId = 13;
        $startedAt = microtime(true);

        $browserStoredFile = $browserFileSinkService->storeFile($this->createFile('logo', 'logo.png', "\x89PNG\r\n\x1a\n"), $browserFileSinkContext);

        self::assertSame(BrowserStoredFile::STATE_SCAN_PENDING, $browserStoredFile->getState(), 'released later; until then it has no content');
        self::assertSame(1, $browserFileSinkService->versionStateReads, 'the state right after the write, read once: no wait for the scan');
        self::assertLessThan(1.0, microtime(true) - $startedAt);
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
            $driveBlob = $this->createBlob(5);
            $driveBlob->state = $blobState;
            $browserStoredFile = $browserFileSinkService->buildStateOfBlob('web/example.com/files/a.pdf', $driveBlob);
            self::assertSame($expectedState, $browserStoredFile->getState(), $blobState);
            self::assertSame('web/example.com/files/a.pdf', $browserStoredFile->path, $blobState . ' keeps the path');
        }
        self::assertSame(BrowserStoredFile::STATE_STORED, $browserFileSinkService->buildStateOfBlob('a.pdf', null)->getState(), 'unchanged content');

        $infectedBlob = $this->createBlob(5);
        $infectedBlob->state = DriveBlob::STATE_BLOCKED;
        $infectedBlob->stateReason = 'Eicar-Test-Signature';
        $quarantinedFile = $browserFileSinkService->buildStateOfBlob('a.pdf', $infectedBlob);
        self::assertSame(BrowserStoredFile::STATE_QUARANTINED, $quarantinedFile->getState());
        self::assertStringContainsString('Eicar-Test-Signature', (string)$quarantinedFile->refusalReason);

        // a new row carries the limit; an old row (code set by the data update) does not
        foreach ([[268435456, 'limit 256 MB, file 1 GB'], [null, '(file 1 GB)']] as [$scanLimitBytes, $expectedSizes]) {
            $tooLargeBlob = $this->createBlob(1073741824);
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

        $policyBlob = $this->createBlob(5);
        $policyBlob->state = DriveBlob::STATE_BLOCKED;
        $policyBlob->stateReason = DriveBlob::STATE_REASON_TYPE_POLICY_PREFIX . 'programs are not taken here';
        self::assertSame(BrowserStoredFile::STATE_FAILED, $browserFileSinkService->buildStateOfBlob('a.exe', $policyBlob)->getState(), 'the drive\'s policy is a reason, not a quarantine');
    }

    public function testAFileOnTheDiskIsSentInPartsToTheByteRoutes(): void
    {
        $this->temporaryFilePath = $this->writeTemporaryFile(5 * 1048576 + 123);
        $browserFileToStore = new BrowserFileToStore();
        $browserFileToStore->setSourceFilePath($this->temporaryFilePath);
        $this->installService(static fn(): array => [200, ['etag' => 'x']]);
        $memoryBefore = memory_get_usage();

        (new CloudDriveBrowserFileSinkService())->sendContent($this->createReservation(5 * 1048576 + 123, 1048576, 6), $browserFileToStore);

        $partRequests = $this->recordingDriveService->requests;
        self::assertSame(
            ['PUT /drive-content/uploads/parts/1', 'PUT /drive-content/uploads/parts/2', 'PUT /drive-content/uploads/parts/3', 'PUT /drive-content/uploads/parts/4', 'PUT /drive-content/uploads/parts/5', 'PUT /drive-content/uploads/parts/6'],
            $this->recordingDriveService->listCalls()
        );
        self::assertSame([1048576, 1048576, 1048576, 1048576, 1048576, 123], array_map(static fn(array $request): int => strlen($request['body']), $partRequests));
        self::assertSame('ABCDEF', implode('', array_map(static fn(array $request): string => $request['body'][0], $partRequests)), 'the parts in order, each with its own bytes');
        foreach ($partRequests as $partRequest) {
            self::assertSame('upload-token', $partRequest['headers']['x-drive-token'] ?? null, 'the upload token of the reservation');
            self::assertSame('Bearer test-credential', $partRequest['headers']['authorization'] ?? null, 'the host credential on every byte call');
            self::assertArrayNotHasKey('x-drive-context', $partRequest['headers'], 'byte routes take no call context');
        }
        self::assertLessThan(20 * 1048576, memory_get_usage() - $memoryBefore, 'a part waits in a temporary stream, the file is never read whole');
    }

    public function testSmallContentGoesInOneRequest(): void
    {
        $this->installService(static fn(): array => [200, ['etag' => 'x']]);
        $reservation = $this->createReservation(5, null, 0);

        (new CloudDriveBrowserFileSinkService())->sendContent($reservation, $this->createFile('download', 'a.txt', 'hello'));

        self::assertSame(['PUT /drive-content/uploads/content'], $this->recordingDriveService->listCalls());
        self::assertSame('hello', $this->recordingDriveService->requests[0]['body']);
    }

    public function testAPartTheServiceRefusesGivesTheUploadUpAtOnce(): void
    {
        $this->temporaryFilePath = $this->writeTemporaryFile(3 * 1048576);
        $browserFileToStore = new BrowserFileToStore();
        $browserFileToStore->setSourceFilePath($this->temporaryFilePath);
        $this->installService(static fn(string $method, string $path): array => match (true) {
            $path === '/drive-content/uploads/parts/2' => [400, ['error' => 'Content-MD5 does not match.', 'reasonCode' => 'CONTENT_MD5_MISMATCH']],
            $method === 'DELETE' => [200, ['driveBlobId' => 41, 'state' => 'FAILED', 'releasedBytes' => 3145728]],
            default => [200, ['etag' => 'x']],
        });
        $noWaitSinkService = new NoWaitCloudDriveBrowserFileSinkService();
        try {
            $noWaitSinkService->sendContent($this->createReservation(3 * 1048576, 1048576, 3), $browserFileToStore);
            self::fail('A refused part fails the send.');
        } catch (DriveServiceBadRequestException $refusal) {
            self::assertSame('CONTENT_MD5_MISMATCH', $refusal->reasonCode);
        }
        self::assertSame(['PUT /drive-content/uploads/parts/1', 'PUT /drive-content/uploads/parts/2', 'DELETE /api/drive/uploads/41'], $this->recordingDriveService->listCalls(), 'no repeat of a refused part; F8 gives the bytes back');
        self::assertSame([], $noWaitSinkService->waitedSeconds);
        self::assertNotEmpty($this->recordingDriveService->requests[2]['headers']['x-drive-operation-key'] ?? '', 'F8 carries an operation key');
        self::assertNotEmpty($this->recordingDriveService->requests[2]['headers']['x-drive-context'] ?? '', 'F8 carries the call context');
    }

    public function testAPartThatFailsOnceIsSentAgainAndTheFileGoesThrough(): void
    {
        $this->temporaryFilePath = $this->writeTemporaryFile(2 * 1048576);
        $browserFileToStore = new BrowserFileToStore();
        $browserFileToStore->setSourceFilePath($this->temporaryFilePath);
        $failuresLeft = 1;
        $this->installService(static function (string $method, string $path) use (&$failuresLeft): array {
            if ($path === '/drive-content/uploads/parts/2' && $failuresLeft > 0) {
                $failuresLeft--;
                return [503, ['error' => 'busy']];
            }
            return [200, ['etag' => 'x']];
        });
        $noWaitSinkService = new NoWaitCloudDriveBrowserFileSinkService();

        $noWaitSinkService->sendContent($this->createReservation(2 * 1048576, 1048576, 2), $browserFileToStore);

        self::assertSame(['PUT /drive-content/uploads/parts/1', 'PUT /drive-content/uploads/parts/2', 'PUT /drive-content/uploads/parts/2'], $this->recordingDriveService->listCalls());
        self::assertSame(1048576, strlen($this->recordingDriveService->requests[2]['body']), 'the repeat sends the whole part again');
        self::assertSame([CloudDriveBrowserFileSinkService::PART_RETRY_DELAYS_SECONDS[0]], $noWaitSinkService->waitedSeconds);
    }

    public function testPartsTheServiceHoldsAlreadyAreNotSentAgain(): void
    {
        $this->temporaryFilePath = $this->writeTemporaryFile(3 * 1048576);
        $browserFileToStore = new BrowserFileToStore();
        $browserFileToStore->setSourceFilePath($this->temporaryFilePath);
        $this->installService(static fn(): array => [200, ['etag' => 'x']]);
        $reservation = $this->createReservation(3 * 1048576, 1048576, 3);
        $reservation->uploadedPartNumbers = [1, 2];

        (new CloudDriveBrowserFileSinkService())->sendContent($reservation, $browserFileToStore);

        self::assertSame(['PUT /drive-content/uploads/parts/3'], $this->recordingDriveService->listCalls());
        self::assertSame('C', $this->recordingDriveService->requests[0]['body'][0]);
    }

    public function testTheSinkNeverWritesAsNobody(): void
    {
        $cloudDriveBrowserFileSinkService = new class extends CloudDriveBrowserFileSinkService {
            protected function findOperatorAccount(int $accountId): ?Account
            {
                return null;
            }
        };
        $browserFileSinkContext = new BrowserFileSinkContext();
        $browserFileSinkContext->accountId = 77;

        $this->expectException(ForbiddenException::class);
        $cloudDriveBrowserFileSinkService->buildOperatorContext($browserFileSinkContext);
    }

    public function testOnlyAFailureOfTheTransportOrTheServiceIsSentAgain(): void
    {
        self::assertTrue(CloudDriveBrowserFileSinkService::isRetryableSendFailure(new \RuntimeException('connection reset')));
        self::assertTrue(CloudDriveBrowserFileSinkService::isRetryableSendFailure(DriveServiceUnavailableException::fromServiceAnswer(503, 'busy', null)));
        self::assertFalse(CloudDriveBrowserFileSinkService::isRetryableSendFailure(DriveServiceBadRequestException::fromServiceAnswer(400, 'bad', 'CONTENT_MD5_MISMATCH')));
        self::assertTrue(CloudDriveBrowserFileSinkService::isRetryableSendFailure(DriveServiceUnavailableException::fromServiceAnswer(429, 'no free slot', 'TOO_MANY_REQUESTS')));
        self::assertTrue(CloudDriveBrowserFileSinkService::isRetryableSendFailure(DriveServiceUnavailableException::fromServiceAnswer(408, 'body too slow', 'BODY_TOO_SLOW')));
        foreach ([401, 411, 413, 415] as $statusCode) {
            self::assertFalse(CloudDriveBrowserFileSinkService::isRetryableSendFailure(DriveServiceUnavailableException::fromServiceAnswer($statusCode, 'refused', null)), $statusCode . ' is not sent again');
        }
        self::assertFalse(CloudDriveBrowserFileSinkService::isRetryableSendFailure(DriveTenantUnavailableException::fromServiceAnswer(503, 'tenant out', DriveTenantUnavailableException::REASON_TENANT_UNAVAILABLE)), 'a tenant kept out is not sent again within the part retries');
    }

    public function testTheBlobFactsOfAVersionStateBecomeTheFilesState(): void
    {
        $versionState = new stdClass();
        $versionState->driveFileVersion = (object)['id' => 9, 'driveBlobId' => 41, 'sizeBytes' => 1073741824];
        $versionState->blobState = DriveBlob::STATE_BLOCKED;
        $versionState->blobStateReasonCode = DriveBlob::STATE_REASON_CODE_SCAN_INFECTED;
        $infectedBlob = CloudDriveBrowserFileSinkService::buildBlobOfVersionState($versionState);
        self::assertSame(41, $infectedBlob->id);
        $quarantinedFile = (new CloudDriveBrowserFileSinkService())->buildStateOfBlob('a.pdf', $infectedBlob);
        self::assertSame(BrowserStoredFile::STATE_QUARANTINED, $quarantinedFile->getState());
        self::assertSame('quarantined: the malware scan found malware; nobody can read the file', (string)$quarantinedFile->refusalReason, 'the outcome stands in for the finding D5 (and a multi-tenant service) does not carry');

        $versionState->blobStateReasonCode = DriveBlob::STATE_REASON_CODE_SCAN_TOO_LARGE;
        $lockedFile = (new CloudDriveBrowserFileSinkService())->buildStateOfBlob('large.dat', CloudDriveBrowserFileSinkService::buildBlobOfVersionState($versionState));
        self::assertSame(BrowserStoredFile::STATE_LOCKED, $lockedFile->getState());
        self::assertStringContainsString('file 1 GB', (string)$lockedFile->refusalReason);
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
            $driveBlob = $this->createBlob(5);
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
        self::assertSame(BrowserStoredFile::STATE_QUARANTINED, $currentStates->findByPath('web/example.com/files/infected.pdf')?->getState());
        foreach (['trashed.pdf', 'gone.pdf'] as $fileName) {
            self::assertSame(BrowserStoredFile::STATE_FAILED, $currentStates->findByPath('web/example.com/files/' . $fileName)?->getState(), $fileName);
        }
    }

    public function testEveryReadableStoredFileNamesItsDriveReference(): void
    {
        $browserFileSinkService = $this->buildSinkOnFixedNodes(true);
        $sha256 = str_repeat('a', 64);
        $browserFileSinkService->releasedNodesBySha256[$sha256] = $browserFileSinkService->nodesByPath['web/example.com/files/clean.pdf'];

        $currentStates = $browserFileSinkService->findFileStates($this->createStoredFilesOfPaths(['clean.pdf', 'waiting.pdf', 'infected.pdf', 'gone.pdf']), new BrowserFileSinkContext());
        self::assertSame('drive/1', $currentStates->findByPath('web/example.com/files/clean.pdf')?->reference, 'stored: the form of the Agent.Files tools');
        self::assertSame('drive/2', $currentStates->findByPath('web/example.com/files/waiting.pdf')?->reference, 'scan pending: readable once released');
        self::assertNull($currentStates->findByPath('web/example.com/files/infected.pdf')?->reference, 'a quarantined file names no reference');
        self::assertNull($currentStates->findByPath('web/example.com/files/gone.pdf')?->reference ?? null, 'a gone file names none');

        $browserFilesToStore = new BrowserFilesToStore();
        $browserFileToStore = $this->createFile('download', 'clean.pdf', '%PDF-1.7');
        $browserFileToStore->sha256 = $sha256;
        $browserFilesToStore->add($browserFileToStore);
        $knownFile = $browserFileSinkService->findStoredFiles($browserFilesToStore, new BrowserFileSinkContext())->findBySha256($sha256);
        self::assertSame('web/example.com/files/clean.pdf', $knownFile?->path);
        self::assertSame(BrowserStoredFile::STATE_STORED, $knownFile?->getState());
        self::assertSame('drive/1', $knownFile?->reference, 'content the drive holds already names its file');

        $writtenNode = $this->createNode();
        $writtenNode->id = 12;
        $writtenFile = $this->storeInSpace($this->buildWritingSink($browserFileSinkService, $writtenNode), $this->createFile('logo', 'logo.png', (string)base64_decode(self::PNG_BYTES_BASE64)));
        self::assertSame(BrowserStoredFile::STATE_STORED, $writtenFile->getState());
        self::assertSame('drive/12', $writtenFile->reference, 'a written file names the node of the write');
    }

    public function testABrowserWithoutTheReferencePropertyGetsNone(): void
    {
        $browserFileSinkService = $this->buildSinkOnFixedNodes(false);
        $currentStates = $browserFileSinkService->findFileStates($this->createStoredFilesOfPaths(['clean.pdf']), new BrowserFileSinkContext());
        $cleanFile = $currentStates->findByPath('web/example.com/files/clean.pdf');
        self::assertSame(BrowserStoredFile::STATE_STORED, $cleanFile?->getState());
        self::assertFalse(property_exists($cleanFile, 'reference'), 'browser 0.9.x: no property is added to its stored file');

        $writtenNode = $this->createNode();
        $writtenNode->id = 12;
        $writtenFile = $this->storeInSpace($this->buildWritingSink($browserFileSinkService, $writtenNode), $this->createFile('download', 'a.pdf', '%PDF-1.7'));
        self::assertSame(BrowserStoredFile::STATE_STORED, $writtenFile->getState());
        self::assertFalse(property_exists($writtenFile, 'reference'));
    }

    /** A sink on three files (1 released, 2 pending, 3 infected) whose stored files carry `reference` or not */
    protected function buildSinkOnFixedNodes(bool $withReferenceProperty): FixedNodesCloudDriveBrowserFileSinkService
    {
        $browserFileSinkService = new FixedNodesCloudDriveBrowserFileSinkService();
        $browserFileSinkService->withReferenceProperty = $withReferenceProperty;
        $browserFileSinkService->fixedDriveSpace = (new ReflectionClass(DriveSpace::class))->newInstanceWithoutConstructor();
        $nodeId = 1;
        foreach (['clean.pdf' => [DriveBlob::STATE_RELEASED, null], 'waiting.pdf' => [DriveBlob::STATE_PENDING, null], 'infected.pdf' => [DriveBlob::STATE_BLOCKED, 'malware: Eicar-Test-Signature FOUND']] as $fileName => [$blobState, $stateReason]) {
            $driveNode = $this->createNode();
            $driveNode->id = $nodeId;
            $driveNode->latestVersionId = $nodeId;
            $driveBlob = $this->createBlob(5);
            $driveBlob->state = $blobState;
            $driveBlob->stateReason = $stateReason;
            $browserFileSinkService->nodesByPath['web/example.com/files/' . $fileName] = $driveNode;
            $browserFileSinkService->blobsByNodeId[$nodeId] = $driveBlob;
            $nodeId++;
        }
        return $browserFileSinkService;
    }

    /** @param string[] $fileNames */
    protected function createStoredFilesOfPaths(array $fileNames): BrowserStoredFiles
    {
        $browserStoredFiles = new BrowserStoredFiles();
        foreach ($fileNames as $fileName) {
            $browserStoredFile = new BrowserStoredFile();
            $browserStoredFile->path = 'web/example.com/files/' . $fileName;
            $browserStoredFiles->add($browserStoredFile);
        }
        return $browserStoredFiles;
    }

    /** The fixed-nodes sink whose write answers `$writtenNode` with unchanged content (no version to wait for) */
    protected function buildWritingSink(FixedNodesCloudDriveBrowserFileSinkService $fixedNodesSinkService, DriveNode $writtenNode): FixedNodesCloudDriveBrowserFileSinkService
    {
        $writingSinkService = new class ($writtenNode) extends FixedNodesCloudDriveBrowserFileSinkService {
            public function __construct(public DriveNode $writtenNode)
            {
            }

            public function findUnscannedSystemFolderReason(string $drivePath): ?string
            {
                return null;
            }

            public function writeUntrustedFile(DriveSpace $driveSpace, string $drivePath, BrowserFileToStore $browserFileToStore, string $contentType, string $comment): DriveSinkWriteResult
            {
                $driveSinkWriteResult = new DriveSinkWriteResult();
                $driveSinkWriteResult->driveNode = $this->writtenNode;
                return $driveSinkWriteResult;
            }

            protected function requestPullOfWorkingCopy(DriveSpace $driveSpace, BrowserFileSinkContext $browserFileSinkContext): void
            {
            }
        };
        $writingSinkService->withReferenceProperty = $fixedNodesSinkService->withReferenceProperty;
        return $writingSinkService;
    }

    /** @param \Closure(string, string, string): array{0: int, 1: mixed} $responder */
    protected function installService(\Closure $responder): void
    {
        $this->recordingDriveService = new RecordingDriveService($responder);
        $this->recordingDriveService->install();
    }

    /** A reservation as F1 answers it: parts above `$partCount` 0, else one PUT */
    protected function createReservation(int $sizeBytes, ?int $partSizeBytes, int $partCount): stdClass
    {
        $reservation = new stdClass();
        $reservation->driveBlobId = 41;
        $reservation->sizeBytes = $sizeBytes;
        $reservation->uploadToken = 'upload-token';
        if ($partCount > 0) {
            $reservation->isMultipart = true;
            $reservation->partSizeBytes = $partSizeBytes;
            $reservation->partCount = $partCount;
            $reservation->uploadedPartNumbers = [];
            $reservation->partUploadUrlPrefix = '/drive-content/uploads/parts';
        } else {
            $reservation->uploadUrl = '/drive-content/uploads/content';
        }
        return $reservation;
    }

    /** A node without the lazy-load set-up (it needs no repository here) */
    protected function createNode(): DriveNode
    {
        $driveNode = (new ReflectionClass(DriveNode::class))->newInstanceWithoutConstructor();
        $driveNode->latestVersionId = null;
        $driveNode->trashedAt = null;
        return $driveNode;
    }

    protected function createBlob(int $sizeBytes): DriveBlob
    {
        $driveBlob = new DriveBlob();
        $driveBlob->sizeBytes = $sizeBytes;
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

    /** A sink whose drive service settings come from `$settingsReader` (a throwing reader: the service is unavailable) */
    protected function buildSinkWithSettings(callable $settingsReader): CloudDriveBrowserFileSinkService
    {
        $driveServiceSettingsService = new class ($settingsReader) extends DriveServiceSettingsService {
            /** @var callable */
            public $settingsReader;

            public function __construct(callable $settingsReader)
            {
                $this->settingsReader = $settingsReader;
            }

            public function getSettings(): DriveServiceSettings
            {
                return ($this->settingsReader)();
            }
        };
        return new class ($driveServiceSettingsService) extends CloudDriveBrowserFileSinkService {
            public function __construct(public DriveServiceSettingsService $fixedSettingsService)
            {
            }

            public function writeUntrustedFile(DriveSpace $driveSpace, string $drivePath, BrowserFileToStore $browserFileToStore, string $contentType, string $comment): DriveSinkWriteResult
            {
                throw new LogicException('a refused target is never written: ' . $drivePath);
            }

            protected function getDriveServiceSettingsService(): DriveServiceSettingsService
            {
                return $this->fixedSettingsService;
            }
        };
    }

    /** The sink's store step in the space (the context and the drive space are the caller's), for the folder rules */
    protected function storeInSpace(CloudDriveBrowserFileSinkService $browserFileSinkService, BrowserFileToStore $browserFileToStore): BrowserStoredFile
    {
        $contentType = $browserFileSinkService->detectContentType($browserFileToStore);
        $drivePath = $browserFileSinkService->buildDrivePath($browserFileToStore, $contentType);
        $storeFileInSpace = (new ReflectionClass(CloudDriveBrowserFileSinkService::class))->getMethod('storeFileInSpace');
        $driveSpace = new DriveSpace();
        $driveSpace->id = 7;
        return $storeFileInSpace->invoke($browserFileSinkService, $driveSpace, $drivePath, $contentType, $browserFileToStore, new BrowserFileSinkContext());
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
